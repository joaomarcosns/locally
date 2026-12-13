<?php

namespace App\Actions\Projects;

use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Models\Project;
use App\Models\Team;
use Illuminate\Support\Facades\DB;

class CreateProject
{
    public function __construct(private AuditRecorder $audit) {}

    /**
     * @param  list<string>  $locales  Target locales; the base locale is added if missing.
     */
    public function handle(Team $team, string $name, string $baseLocale, array $locales, Actor $actor): Project
    {
        return DB::transaction(function () use ($team, $name, $baseLocale, $locales, $actor) {
            $project = Project::create([
                'team_id' => $team->id,
                'name' => $name,
                'slug' => Project::uniqueSlug($team->id, $name),
                'base_locale' => $baseLocale,
                'locales' => array_values(array_unique([$baseLocale, ...$locales])),
                'settings' => ['require_review' => true],
                'version' => 1,
            ]);

            $this->audit->record(
                action: 'project.created',
                actor: $actor,
                subject: ['type' => 'project', 'id' => $project->id, 'label' => $project->name],
                changes: AuditRecorder::diff([], [
                    'name' => $project->name,
                    'base_locale' => $project->base_locale,
                    'locales' => $project->locales,
                ]),
                teamId: $team->id,
                projectId: $project->id,
                subjectVersion: $project->version,
            );

            return $project;
        });
    }
}
