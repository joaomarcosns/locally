<?php

namespace App\Actions\Translations;

use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Exceptions\VersionConflict;
use App\Models\Project;
use App\Models\TranslationKey;
use App\Support\IcuMessage;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use MongoDB\BSON\UTCDateTime;

class SaveTranslation
{
    public function __construct(private AuditRecorder $audit) {}

    /**
     * Save one locale's text, only if nobody saved that locale since $expectedVersion (null: it was missing).
     *
     * A target-language save becomes a draft for review. A base-language save is the source text: it is
     * approved, and every approved translation of the key becomes outdated in the same write
     * (data-model.md#translation-states).
     *
     * @throws InvalidArgumentException when the locale is not in the project or the text is not valid ICU
     * @throws VersionConflict when someone saved first
     */
    public function handle(
        Project $project,
        TranslationKey $key,
        string $locale,
        string $value,
        ?int $expectedVersion,
        Actor $actor,
    ): TranslationKey {
        if (! in_array($locale, $project->locales, true)) {
            throw new InvalidArgumentException('The locale is not one of the project languages.');
        }

        if ($error = IcuMessage::error($value)) {
            throw new InvalidArgumentException($error);
        }

        return DB::transaction(function () use ($project, $key, $locale, $value, $expectedVersion, $actor) {
            $isBase = $locale === $project->base_locale;
            $before = $key->translation($locale);
            $now = new UTCDateTime(now());
            $state = $isBase ? 'approved' : 'draft';
            $version = ($expectedVersion ?? 0) + 1;

            $query = TranslationKey::onBranch($key->branch)->where('_id', $key->id);
            $query = $expectedVersion === null
                ? $query->whereNull("translations.$locale")
                : $query->where("translations.$locale.version", $expectedVersion);

            $set = [
                "translations.$locale" => [
                    'value' => $value,
                    'state' => $state,
                    'version' => $version,
                    'updated_by' => $actor->id,
                    'updated_at' => $now,
                ],
                'updated_at' => $now,
            ];

            // Reviewed and approved translations no longer match the new source text. Each is also version-checked, so a
            // reviewer approving it at the same moment gets a conflict instead of a silently outdated approval.
            $outdated = [];

            if ($isBase && $before !== null && $before['value'] !== $value) {
                foreach ($key->translations as $other => $translation) {
                    if ($other !== $locale && in_array($translation['state'], ['reviewed', 'approved'], true)) {
                        $query->where("translations.$other.version", $translation['version']);
                        $set["translations.$other.state"] = 'outdated';
                        $set["translations.$other.version"] = $translation['version'] + 1;
                        $outdated[$other] = $translation['version'] + 1;
                    }
                }
            }

            if ($query->update($set) === 0) {
                throw new VersionConflict($key->fresh() ?? $key);
            }

            TranslationKey::reindexSearch($project, $key->id);
            $key = $key->fresh() ?? $key;
            $record = fn (string $action, string $forLocale, array $changes, int $subjectVersion) => $this->audit->record(
                action: $action,
                actor: $actor,
                subject: ['type' => 'translation_key', 'id' => $key->id, 'label' => $key->label(), 'locale' => $forLocale, ...$key->branchSubject()],
                changes: $changes,
                teamId: $project->team_id,
                projectId: $project->id,
                subjectVersion: $subjectVersion,
            );

            $record('translation.updated', $locale, AuditRecorder::diff(
                ['value' => $before['value'] ?? null, 'state' => $before['state'] ?? null],
                ['value' => $value, 'state' => $state],
            ), $version);

            foreach ($outdated as $other => $otherVersion) {
                $record('translation.state_changed', $other, ['state' => ['before' => 'approved', 'after' => 'outdated']], $otherVersion);
            }

            return $key;
        });
    }
}
