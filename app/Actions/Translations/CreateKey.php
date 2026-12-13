<?php

namespace App\Actions\Translations;

use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Models\Project;
use App\Models\TranslationKey;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use MongoDB\BSON\UTCDateTime;

class CreateKey
{
    public function __construct(private AuditRecorder $audit) {}

    /**
     * Add a key, optionally with its base-language text. The base text is the source, so it is saved approved.
     *
     * @throws InvalidArgumentException when the project already has this key
     */
    public function handle(
        Project $project,
        string $namespace,
        string $key,
        ?string $description,
        ?string $baseValue,
        Actor $actor,
    ): TranslationKey {
        return DB::transaction(function () use ($project, $namespace, $key, $description, $baseValue, $actor) {
            // Query, then create: firstOrCreate would open a nested transaction. The unique index backs this check.
            if (TranslationKey::where('project_id', $project->id)->where('namespace', $namespace)->where('key', $key)->exists()) {
                throw new InvalidArgumentException('The project already has this key.');
            }

            $translations = [];

            if ($baseValue !== null && $baseValue !== '') {
                $translations[$project->base_locale] = [
                    'value' => $baseValue,
                    'state' => 'approved',
                    'version' => 1,
                    'updated_by' => $actor->id,
                    'updated_at' => new UTCDateTime(now()),
                ];
            }

            $translationKey = TranslationKey::create([
                'project_id' => $project->id,
                'namespace' => $namespace,
                'key' => $key,
                'description' => $description,
                'translations' => (object) $translations,
                'version' => 1,
            ]);

            $this->audit->record(
                action: 'key.created',
                actor: $actor,
                subject: ['type' => 'translation_key', 'id' => $translationKey->id, 'label' => $translationKey->label()],
                changes: AuditRecorder::diff([], array_filter([
                    'description' => $description,
                    'base_value' => $baseValue,
                ], fn ($value) => $value !== null && $value !== '')),
                teamId: $project->team_id,
                projectId: $project->id,
                subjectVersion: 1,
            );

            // Reload: translations went in as an object (so it is a BSON document, not an array) and must come back as an array.
            return $translationKey->fresh() ?? $translationKey;
        });
    }
}
