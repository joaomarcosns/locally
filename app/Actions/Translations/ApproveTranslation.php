<?php

namespace App\Actions\Translations;

use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Exceptions\VersionConflict;
use App\Jobs\SyncGitHub;
use App\Models\Project;
use App\Models\TranslationKey;
use App\Support\IcuMessage;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use MongoDB\BSON\UTCDateTime;

class ApproveTranslation
{
    /** States that wait in the review queue. */
    public const PENDING = ['draft', 'reviewed', 'outdated'];

    public function __construct(private AuditRecorder $audit) {}

    /**
     * Approve a draft, reviewed, or outdated translation, optionally correcting its text in the same step
     * (data-model.md#translation-states).
     *
     * @throws InvalidArgumentException when the locale is not a target language or the text is not valid ICU
     * @throws VersionConflict when the translation changed since $expectedVersion or is no longer pending
     */
    public function handle(
        Project $project,
        TranslationKey $key,
        string $locale,
        int $expectedVersion,
        ?string $correctedValue,
        Actor $actor,
    ): TranslationKey {
        $this->ensureTarget($project, $locale);

        if ($correctedValue !== null && $error = IcuMessage::error($correctedValue)) {
            throw new InvalidArgumentException($error);
        }

        $key = DB::transaction(function () use ($project, $key, $locale, $expectedVersion, $correctedValue, $actor) {
            $before = $key->translation($locale);
            $now = new UTCDateTime(now());
            $set = [
                "translations.$locale.state" => 'approved',
                "translations.$locale.version" => $expectedVersion + 1,
                "translations.$locale.reviewed_by" => $actor->id,
                "translations.$locale.reviewed_at" => $now,
                'updated_at' => $now,
                // An approval closes an earlier send-back.
                '$unset' => ["translations.$locale.returned_by" => '', "translations.$locale.returned_at" => ''],
            ];
            $changed = $correctedValue !== null && $correctedValue !== ($before['value'] ?? null);

            if ($changed) {
                $set["translations.$locale.value"] = $correctedValue;
                $set["translations.$locale.updated_by"] = $actor->id;
                $set["translations.$locale.updated_at"] = $now;
            }

            $matched = TranslationKey::onBranch($key->branch)->where('_id', $key->id)
                ->where("translations.$locale.version", $expectedVersion)
                ->whereIn("translations.$locale.state", self::PENDING)
                ->update($set);

            if ($matched === 0 || $before === null) {
                throw new VersionConflict($key->fresh() ?? $key);
            }

            if ($changed) {
                TranslationKey::reindexSearch($project, $key->id);
            }

            $key = $key->fresh() ?? $key;

            $this->audit->record(
                action: $changed ? 'translation.updated' : 'translation.state_changed',
                actor: $actor,
                subject: ['type' => 'translation_key', 'id' => $key->id, 'label' => $key->label(), 'locale' => $locale, ...$key->branchSubject()],
                changes: AuditRecorder::diff(
                    ['value' => $before['value'], 'state' => $before['state']],
                    ['value' => $changed ? $correctedValue : $before['value'], 'state' => 'approved'],
                ),
                teamId: $project->team_id,
                projectId: $project->id,
                subjectVersion: $expectedVersion + 1,
            );

            return $key;
        });

        // Queued once the approval is committed, so a failed approval holds back no later sync. Branch work is
        // unpublished until it is merged.
        if ($key->branch === null) {
            SyncGitHub::queueFor($project);
        }

        return $key;
    }

    /**
     * Send a pending translation back to its translator: it becomes a draft, keeps its text for correction, and
     * leaves the review queue until someone saves it again (the save replaces the marker).
     *
     * @throws InvalidArgumentException when the locale is not a target language
     * @throws VersionConflict when the translation changed since $expectedVersion or is no longer pending
     */
    public function returnForCorrection(Project $project, TranslationKey $key, string $locale, int $expectedVersion, Actor $actor): TranslationKey
    {
        $this->ensureTarget($project, $locale);

        return DB::transaction(function () use ($project, $key, $locale, $expectedVersion, $actor) {
            $before = $key->translation($locale);
            $now = new UTCDateTime(now());

            $matched = TranslationKey::onBranch($key->branch)->where('_id', $key->id)
                ->where("translations.$locale.version", $expectedVersion)
                ->whereIn("translations.$locale.state", self::PENDING)
                ->whereNull("translations.$locale.returned_at")
                ->update([
                    "translations.$locale.state" => 'draft',
                    "translations.$locale.version" => $expectedVersion + 1,
                    "translations.$locale.returned_by" => $actor->id,
                    "translations.$locale.returned_at" => $now,
                    'updated_at' => $now,
                ]);

            if ($matched === 0 || $before === null) {
                throw new VersionConflict($key->fresh() ?? $key);
            }

            $key = $key->fresh() ?? $key;

            $this->audit->record(
                action: 'translation.state_changed',
                actor: $actor,
                subject: ['type' => 'translation_key', 'id' => $key->id, 'label' => $key->label(), 'locale' => $locale, ...$key->branchSubject()],
                changes: AuditRecorder::diff(
                    ['state' => $before['state'], 'returned' => false],
                    ['state' => 'draft', 'returned' => true],
                ),
                teamId: $project->team_id,
                projectId: $project->id,
                subjectVersion: $expectedVersion + 1,
            );

            return $key;
        });
    }

    /**
     * Approve or return several selected translations. Each row is checked and written on its own, with its own
     * version predicate and transaction, so one stale row never blocks the others (data-model.md#translation-states).
     *
     * @param  list<array{key: string, locale: string, version: int}>  $rows
     * @return list<array{key: string, locale: string, status: string, message: string|null}>
     */
    public function handleMany(Project $project, array $rows, bool $approve, Actor $actor): array
    {
        $keys = TranslationKey::where('project_id', $project->id)
            ->whereIn('_id', array_values(array_unique(array_column($rows, 'key'))))
            ->get()->keyBy('id');
        $seen = [];
        $results = [];

        foreach ($rows as $row) {
            $result = ['key' => $row['key'], 'locale' => $row['locale'], 'status' => $approve ? 'approved' : 'returned', 'message' => null];
            $id = $row['key'].'|'.$row['locale'];

            if (isset($seen[$id])) {
                $results[] = ['status' => 'duplicate'] + $result;

                continue;
            }

            $seen[$id] = true;
            // Keys of other projects are reported the same as missing ones, without saying they exist.
            $key = $keys[$row['key']] ?? null;

            try {
                if ($key === null) {
                    $results[] = ['status' => 'not_found'] + $result;

                    continue;
                }

                $keys[$key->id] = $approve
                    ? $this->handle($project, $key, $row['locale'], $row['version'], null, $actor)
                    : $this->returnForCorrection($project, $key, $row['locale'], $row['version'], $actor);
                $results[] = $result;
            } catch (VersionConflict) {
                $results[] = ['status' => 'conflict'] + $result;
            } catch (InvalidArgumentException $exception) {
                $results[] = ['status' => 'invalid', 'message' => $exception->getMessage()] + $result;
            }
        }

        return $results;
    }

    private function ensureTarget(Project $project, string $locale): void
    {
        if ($locale === $project->base_locale || ! in_array($locale, $project->locales, true)) {
            throw new InvalidArgumentException('Only translations into the project languages are reviewed.');
        }
    }
}
