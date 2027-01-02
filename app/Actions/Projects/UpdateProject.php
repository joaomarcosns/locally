<?php

namespace App\Actions\Projects;

use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Exceptions\VersionConflict;
use App\Models\Project;
use App\Models\TranslationKey;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class UpdateProject
{
    public function __construct(private AuditRecorder $audit) {}

    /**
     * Save name, languages, and review policy, only if nobody saved since $expectedVersion.
     *
     * Removing a locale hides it from the project; translations stay stored (data-model.md#projects).
     *
     * @param  list<string>  $locales
     */
    public function handle(
        Project $project,
        string $name,
        string $baseLocale,
        array $locales,
        bool $requireReview,
        int $expectedVersion,
        Actor $actor,
    ): Project {
        $locales = array_values(array_unique($locales));

        if (! in_array($baseLocale, $locales, true)) {
            throw new InvalidArgumentException('The base locale must be one of the project locales.');
        }

        return DB::transaction(function () use ($project, $name, $baseLocale, $locales, $requireReview, $expectedVersion, $actor) {
            $before = [
                'name' => $project->name,
                'base_locale' => $project->base_locale,
                'require_review' => $project->requiresReview(),
            ];
            $after = ['name' => $name, 'base_locale' => $baseLocale, 'require_review' => $requireReview];
            $added = array_values(array_diff($locales, $project->locales));
            $removed = array_values(array_diff($project->locales, $locales));

            // Conditional on the version, so a concurrent save is reported instead of overwritten.
            $matched = Project::where('_id', $project->id)
                ->where('version', $expectedVersion)
                ->update([
                    'name' => $name,
                    'base_locale' => $baseLocale,
                    'locales' => $locales,
                    'settings.require_review' => $requireReview,
                    'version' => $expectedVersion + 1,
                    'updated_at' => now(),
                ]);

            if ($matched === 0) {
                throw new VersionConflict($project->fresh() ?? $project);
            }

            $project = $project->fresh() ?? $project;
            $subject = ['type' => 'project', 'id' => $project->id, 'label' => $project->name];
            $record = fn (string $action, array $changes) => $this->audit->record(
                action: $action,
                actor: $actor,
                subject: $subject,
                changes: $changes,
                teamId: $project->team_id,
                projectId: $project->id,
                subjectVersion: $project->version,
            );

            if ($changes = AuditRecorder::diff($before, $after)) {
                $record('project.updated', $changes);
            }

            foreach ($added as $locale) {
                $record('project.locale_added', ['locale' => ['before' => null, 'after' => $locale]]);
            }

            foreach ($removed as $locale) {
                $record('project.locale_removed', ['locale' => ['before' => $locale, 'after' => null]]);
            }

            // Editor search covers the project's languages only: a removed one's texts drop out, a re-added one's return.
            if ($added !== [] || $removed !== []) {
                TranslationKey::reindexSearch($project);
            }

            return $project;
        });
    }
}
