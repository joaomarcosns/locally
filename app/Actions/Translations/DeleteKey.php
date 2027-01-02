<?php

namespace App\Actions\Translations;

use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Models\Project;
use App\Models\TranslationKey;
use Illuminate\Support\Facades\DB;

class DeleteKey
{
    public function __construct(private AuditRecorder $audit) {}

    /**
     * Remove a key. The event keeps its description and every translation, so it can be recreated from the log.
     */
    public function handle(Project $project, TranslationKey $key, Actor $actor): void
    {
        DB::transaction(function () use ($project, $key, $actor) {
            $this->audit->record(
                action: 'key.deleted',
                actor: $actor,
                subject: ['type' => 'translation_key', 'id' => $key->id, 'label' => $key->label(), ...$key->branchSubject()],
                changes: [
                    'description' => ['before' => $key->description, 'after' => null],
                    'max_length' => ['before' => $key->max_length, 'after' => null],
                    'length_limits' => ['before' => TranslationKey::normalizeLengthLimits((array) ($key->length_limits ?? [])), 'after' => null],
                    'tags' => ['before' => $key->tags ?? [], 'after' => null],
                    'translations' => [
                        'before' => array_map(fn (array $translation) => [
                            'value' => $translation['value'],
                            'state' => $translation['state'],
                        ], (array) $key->translations),
                        'after' => null,
                    ],
                ],
                teamId: $project->team_id,
                projectId: $project->id,
                subjectVersion: $key->version,
            );

            $key->delete();
        });
    }
}
