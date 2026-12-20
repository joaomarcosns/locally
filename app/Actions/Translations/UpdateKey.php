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
     * Change a key's instructions for translators: its description, maximum length, and tags.
     *
     * @param  list<string>  $tags
     *
     * @throws VersionConflict when someone changed the key first
     */
    public function handle(Project $project, TranslationKey $key, ?string $description, ?int $maxLength, array $tags, int $expectedVersion, Actor $actor): TranslationKey
    {
        return DB::transaction(function () use ($project, $key, $description, $maxLength, $tags, $expectedVersion, $actor) {
            $tags = array_values(array_unique($tags));
            $before = ['description' => $key->description, 'max_length' => $key->max_length, 'tags' => $key->tags ?? []];
            $after = ['description' => $description, 'max_length' => $maxLength, 'tags' => $tags];

            // Conditional on the key version, so a concurrent change is reported instead of overwritten.
            $matched = TranslationKey::where('_id', $key->id)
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
                    subject: ['type' => 'translation_key', 'id' => $key->id, 'label' => $key->label()],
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
