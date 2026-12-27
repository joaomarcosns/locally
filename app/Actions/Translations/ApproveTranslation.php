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
        if ($locale === $project->base_locale || ! in_array($locale, $project->locales, true)) {
            throw new InvalidArgumentException('Only translations into the project languages are reviewed.');
        }

        if ($correctedValue !== null && $error = IcuMessage::error($correctedValue)) {
            throw new InvalidArgumentException($error);
        }

        return DB::transaction(function () use ($project, $key, $locale, $expectedVersion, $correctedValue, $actor) {
            $before = $key->translation($locale);
            $now = new UTCDateTime(now());
            $set = [
                "translations.$locale.state" => 'approved',
                "translations.$locale.version" => $expectedVersion + 1,
                "translations.$locale.reviewed_by" => $actor->id,
                "translations.$locale.reviewed_at" => $now,
                'updated_at' => $now,
            ];
            $changed = $correctedValue !== null && $correctedValue !== ($before['value'] ?? null);

            if ($changed) {
                $set["translations.$locale.value"] = $correctedValue;
                $set["translations.$locale.updated_by"] = $actor->id;
                $set["translations.$locale.updated_at"] = $now;
            }

            $matched = TranslationKey::where('_id', $key->id)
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
                subject: ['type' => 'translation_key', 'id' => $key->id, 'label' => $key->label(), 'locale' => $locale],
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
    }
}
