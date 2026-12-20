<?php

namespace App\Actions\Projects;

use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Exceptions\VersionConflict;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class SetLocaleAccess
{
    public function __construct(private AuditRecorder $audit) {}

    /**
     * Limit a member to editing some of the project's languages, or (null) let them edit all of them.
     *
     * @param  list<string>|null  $locales
     *
     * @throws InvalidArgumentException when a locale is not one of the project's
     * @throws VersionConflict when the project changed first
     */
    public function handle(Project $project, User $member, ?array $locales, int $expectedVersion, Actor $actor): Project
    {
        if ($locales !== null) {
            $locales = array_values(array_unique($locales));

            if (array_diff($locales, $project->locales) !== []) {
                throw new InvalidArgumentException('Only the project languages can be given.');
            }
        }

        return DB::transaction(function () use ($project, $member, $locales, $expectedVersion, $actor) {
            $before = $project->localesFor($member->id);
            $field = "locale_access.{$member->id}";
            $query = Project::where('_id', $project->id)->where('version', $expectedVersion);
            $set = ['version' => $expectedVersion + 1, 'updated_at' => now()];

            $matched = $locales === null
                ? $query->update([...$set, '$unset' => [$field => '']])
                : $query->update([...$set, $field => $locales]);

            if ($matched === 0) {
                throw new VersionConflict($project->fresh() ?? $project);
            }

            $this->audit->record(
                action: 'project.locale_access_changed',
                actor: $actor,
                subject: ['type' => 'project_member', 'id' => $member->id, 'label' => $member->name],
                changes: AuditRecorder::diff(['locales' => $before], ['locales' => $locales]),
                teamId: $project->team_id,
                projectId: $project->id,
                subjectVersion: $expectedVersion + 1,
            );

            return $project->fresh() ?? $project;
        });
    }
}
