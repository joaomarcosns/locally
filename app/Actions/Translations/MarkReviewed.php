<?php

namespace App\Actions\Translations;

use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Exceptions\VersionConflict;
use App\Models\Project;
use App\Models\TranslationKey;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use MongoDB\BSON\UTCDateTime;

class MarkReviewed
{
    public function __construct(private AuditRecorder $audit) {}

    /**
     * Move a draft to reviewed: checked, still waiting for an approver. API tokens may do this; only people
     * approve (data-model.md#translation-states).
     *
     * @throws VersionConflict when the translation changed, or is no longer a draft
     * @throws InvalidArgumentException when the locale is not a target language
     */
    public function handle(Project $project, TranslationKey $key, string $locale, int $expectedVersion, Actor $actor): TranslationKey
    {
        if ($locale === $project->base_locale || ! in_array($locale, $project->locales, true)) {
            throw new InvalidArgumentException('Only translations into the project languages are reviewed.');
        }

        return DB::transaction(function () use ($project, $key, $locale, $expectedVersion, $actor) {
            $matched = TranslationKey::onBranch($key->branch)->where('_id', $key->id)
                ->where("translations.$locale.version", $expectedVersion)
                ->where("translations.$locale.state", 'draft')
                ->update([
                    "translations.$locale.state" => 'reviewed',
                    "translations.$locale.version" => $expectedVersion + 1,
                    'updated_at' => new UTCDateTime(now()),
                ]);

            if ($matched === 0) {
                throw new VersionConflict($key->fresh() ?? $key);
            }

            $key = $key->fresh() ?? $key;

            $this->audit->record(
                action: 'translation.state_changed',
                actor: $actor,
                subject: ['type' => 'translation_key', 'id' => $key->id, 'label' => $key->label(), 'locale' => $locale, ...$key->branchSubject()],
                changes: AuditRecorder::diff(['state' => 'draft'], ['state' => 'reviewed']),
                teamId: $project->team_id,
                projectId: $project->id,
                subjectVersion: $expectedVersion + 1,
            );

            return $key;
        });
    }
}
