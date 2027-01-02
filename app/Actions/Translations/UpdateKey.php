<?php

namespace App\Actions\Translations;

use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Exceptions\VersionConflict;
use App\Models\Project;
use App\Models\TranslationKey;
use Illuminate\Support\Facades\DB;

class UpdateKey
{
    public function __construct(private AuditRecorder $audit) {}

    /**
     * Change a key's instructions for translators: its description, maximum length, platform limits, and tags.
     * $lengthLimits replaces every platform limit ([] clears them); null keeps the current ones.
     *
     * @param  list<string>  $tags
     * @param  array<string, int|null>|null  $lengthLimits  limit by platform (ios, android, web)
     *
     * @throws VersionConflict when someone changed the key first
     */
    public function handle(Project $project, TranslationKey $key, ?string $description, ?int $maxLength, array $tags, int $expectedVersion, Actor $actor, ?array $lengthLimits = null): TranslationKey
    {
        return DB::transaction(function () use ($project, $key, $description, $maxLength, $tags, $expectedVersion, $actor, $lengthLimits) {
            $tags = array_values(array_unique($tags));
            $currentLimits = TranslationKey::normalizeLengthLimits((array) ($key->length_limits ?? []));
            $lengthLimits = $lengthLimits === null ? $currentLimits : TranslationKey::normalizeLengthLimits($lengthLimits);
            $before = ['description' => $key->description, 'max_length' => $key->max_length, 'length_limits' => $currentLimits, 'tags' => $key->tags ?? []];
            $after = ['description' => $description, 'max_length' => $maxLength, 'length_limits' => $lengthLimits, 'tags' => $tags];

            // Conditional on the key version, so a concurrent change is reported instead of overwritten.
            $matched = TranslationKey::onBranch($key->branch)->where('_id', $key->id)
                ->where('version', $expectedVersion)
                ->update([...$after, 'version' => $expectedVersion + 1, 'updated_at' => now()]);

            if ($matched === 0) {
                throw new VersionConflict($key->fresh() ?? $key);
            }

            $key = $key->fresh() ?? $key;

            if ($changes = AuditRecorder::diff($before, $after)) {
                $this->audit->record(
                    action: 'key.updated',
                    actor: $actor,
                    subject: ['type' => 'translation_key', 'id' => $key->id, 'label' => $key->label(), ...$key->branchSubject()],
                    changes: $changes,
                    teamId: $project->team_id,
                    projectId: $project->id,
                    subjectVersion: $key->version,
                );
            }

            return $key;
        });
    }
}
