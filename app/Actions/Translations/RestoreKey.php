<?php

namespace App\Actions\Translations;

use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Models\AuditEvent;
use App\Models\Project;
use App\Models\TranslationKey;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;

class RestoreKey
{
    public function __construct(private AuditRecorder $audit) {}

    /**
     * Recreate a deleted key from its key.deleted event, under its old id so its history continues.
     * Texts in languages the project no longer has are left out. A key deleted on a branch comes back on that branch.
     *
     * @throws InvalidArgumentException when the event is not a key deletion, or a key with that name exists again
     */
    public function handle(Project $project, AuditEvent $deletion, Actor $actor): TranslationKey
    {
        if ($deletion->action !== 'key.deleted' || $deletion->project_id !== $project->id) {
            throw new InvalidArgumentException('The event is not a key deletion in this project.');
        }

        [$namespace, $name] = explode(':', $deletion->subject['label'], 2);
        $before = fn (string $field) => $deletion->changes[$field]['before'] ?? null;
        $branch = $deletion->subject['branch'] ?? null;

        return DB::transaction(function () use ($project, $deletion, $actor, $namespace, $name, $before, $branch) {
            // Query, then create: firstOrCreate would open a nested transaction. The unique index backs this check.
            if (TranslationKey::onBranch($branch)->where('project_id', $project->id)->where('namespace', $namespace)->where('key', $name)->exists()) {
                throw new InvalidArgumentException('The project has a key with this name again.');
            }

            $translations = [];

            foreach ((array) $before('translations') as $locale => $translation) {
                if (in_array($locale, $project->locales, true)) {
                    $translations[$locale] = [
                        'value' => $translation['value'],
                        'state' => $translation['state'],
                        'version' => 1,
                        'updated_by' => $actor->id,
                        'updated_at' => new UTCDateTime(now()),
                    ];
                }
            }

            $key = new TranslationKey([
                'project_id' => $project->id,
                'branch' => $branch,
                'namespace' => $namespace,
                'key' => $name,
                'description' => $before('description'),
                'max_length' => $before('max_length'),
                'length_limits' => TranslationKey::normalizeLengthLimits((array) ($before('length_limits') ?? [])),
                'tags' => $before('tags') ?? [],
                'translations' => (object) $translations,
                'version' => 1,
            ]);
            $key->_id = new ObjectId($deletion->subject['id']);
            $key->save();
            TranslationKey::reindexSearch($project, $key->id);

            $this->audit->record(
                action: 'key.restored',
                actor: $actor,
                subject: ['type' => 'translation_key', 'id' => $key->id, 'label' => $key->label(), ...$key->branchSubject()],
                changes: ['translations' => ['before' => null, 'after' => array_map(
                    fn (array $translation) => ['value' => $translation['value'], 'state' => $translation['state']],
                    $translations,
                )]],
                teamId: $project->team_id,
                projectId: $project->id,
                subjectVersion: 1,
            );

            return $key->fresh() ?? $key;
        });
    }
}
