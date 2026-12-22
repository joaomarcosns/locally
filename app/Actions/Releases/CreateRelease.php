<?php

namespace App\Actions\Releases;

use App\Actions\Translations\ExportTranslations;
use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Models\Project;
use App\Models\Release;
use App\Models\ReleaseFile;
use App\Support\TranslationFile;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class CreateRelease
{
    public function __construct(private AuditRecorder $audit, private ExportTranslations $export) {}

    /**
     * Freeze what the delivery link serves right now, for every project language.
     *
     * @throws InvalidArgumentException when the name is invalid or taken, or the project has too many releases
     */
    public function handle(Project $project, string $name, string $createdBy, Actor $actor): Release
    {
        $name = trim($name);

        if (preg_match(Release::NAME_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException('Use up to 40 letters, numbers, dots, dashes or underscores.');
        }

        if (Release::where('project_id', $project->id)->where('name', $name)->exists()) {
            throw new InvalidArgumentException('This project already has a version with that name.');
        }

        if (Release::where('project_id', $project->id)->count() >= Release::MAX_PER_PROJECT) {
            // Translated by the controller, which fills :count.
            throw new InvalidArgumentException('Delete an old version first: a project keeps at most :count.');
        }

        // Rendered before the transaction, with the same states and fallback as the live link.
        $files = [];
        $keys = 0;

        foreach ($project->locales as $locale) {
            $entries = $this->export->handle($project, $locale, ['approved', 'outdated']);
            $keys = max($keys, count($entries));
            $files[$locale] = TranslationFile::render($entries, 'json', $locale, [], $project->base_locale);
        }

        return DB::transaction(function () use ($project, $name, $createdBy, $actor, $files, $keys) {
            $release = Release::create([
                'project_id' => $project->id,
                'name' => $name,
                'locales' => array_keys($files),
                'keys' => $keys,
                'created_by' => $createdBy,
            ]);

            foreach ($files as $locale => $body) {
                ReleaseFile::create(['release_id' => $release->id, 'project_id' => $project->id, 'locale' => $locale, 'body' => $body]);
            }

            $this->audit->record(
                action: 'release.created',
                actor: $actor,
                subject: ['type' => 'release', 'id' => $release->id, 'label' => $name],
                changes: AuditRecorder::diff([], ['locales' => array_keys($files), 'keys' => $keys]),
                teamId: $project->team_id,
                projectId: $project->id,
            );

            return $release;
        });
    }
}
