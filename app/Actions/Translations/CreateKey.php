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
     * Add a key, optionally with its base-language text and target-language texts. The base text is the
     * source, so it is saved approved; target texts are drafts that go to the review queue.
     *
     * @param  array<string, string>  $targetValues  text by target locale
     * @param  list<string>  $tags
     * @param  string|null  $branch  the branch to add it on; null (or "main") is main
     *
     * @throws InvalidArgumentException when the branch already has this key, or a locale is not a target language
     */
    public function handle(
        Project $project,
        string $namespace,
        string $key,
        ?string $description,
        ?string $baseValue,
        Actor $actor,
        array $targetValues = [],
        ?int $maxLength = null,
        array $tags = [],
        ?string $branch = null,
    ): TranslationKey {
        $branch = TranslationKey::branchName($branch);
        $targetValues = array_filter($targetValues, fn ($value) => $value !== '');

        foreach (array_keys($targetValues) as $locale) {
            if ($locale === $project->base_locale || ! in_array($locale, $project->locales, true)) {
                throw new InvalidArgumentException('The locale is not one of the project target languages.');
            }
        }

        return DB::transaction(function () use ($project, $namespace, $key, $description, $baseValue, $actor, $targetValues, $maxLength, $tags, $branch) {
            // Query, then create: firstOrCreate would open a nested transaction. The unique index backs this check.
            if (TranslationKey::onBranch($branch)->where('project_id', $project->id)->where('namespace', $namespace)->where('key', $key)->exists()) {
                throw new InvalidArgumentException('The project already has this key.');
            }

            $translations = [];
            // A branch key remembers main's versions when it was added: the base its merge compares against.
            $main = $branch === null ? null : TranslationKey::where('project_id', $project->id)->where('namespace', $namespace)->where('key', $key)->first();

            if ($baseValue !== null && $baseValue !== '') {
                $translations[$project->base_locale] = [
                    'value' => $baseValue,
                    'state' => 'approved',
                    'version' => 1,
                    'updated_by' => $actor->id,
                    'updated_at' => new UTCDateTime(now()),
                ];
            }

            foreach ($targetValues as $locale => $value) {
                $translations[$locale] = [
                    'value' => $value,
                    'state' => 'draft',
                    'version' => 1,
                    'updated_by' => $actor->id,
                    'updated_at' => new UTCDateTime(now()),
                ];
            }

            $translationKey = TranslationKey::create([
                'project_id' => $project->id,
                'branch' => $branch,
                'base_versions' => $main === null ? null : (object) array_map(fn (array $translation) => (int) $translation['version'], (array) $main->translations),
                'namespace' => $namespace,
                'key' => $key,
                'description' => $description,
                'max_length' => $maxLength,
                'tags' => array_values(array_unique($tags)),
                'translations' => (object) $translations,
                'version' => 1,
            ]);
            TranslationKey::reindexSearch($project, $translationKey->id);

            $this->audit->record(
                action: 'key.created',
                actor: $actor,
                subject: ['type' => 'translation_key', 'id' => $translationKey->id, 'label' => $translationKey->label(), ...$translationKey->branchSubject()],
                changes: AuditRecorder::diff([], array_filter([
                    'description' => $description,
                    'max_length' => $maxLength,
                    'tags' => $tags,
                    'base_value' => $baseValue,
                ], fn ($value) => $value !== null && $value !== '' && $value !== [])),
                teamId: $project->team_id,
                projectId: $project->id,
                subjectVersion: 1,
            );

            // Same event the editor records for a first save, so each language's history starts here.
            foreach ($targetValues as $locale => $value) {
                $this->audit->record(
                    action: 'translation.updated',
                    actor: $actor,
                    subject: ['type' => 'translation_key', 'id' => $translationKey->id, 'label' => $translationKey->label(), 'locale' => $locale, ...$translationKey->branchSubject()],
                    changes: AuditRecorder::diff([], ['value' => $value, 'state' => 'draft']),
                    teamId: $project->team_id,
                    projectId: $project->id,
                    subjectVersion: 1,
                );
            }

            // Reload: translations went in as an object (so it is a BSON document, not an array) and must come back as an array.
            return $translationKey->fresh() ?? $translationKey;
        });
    }
}
