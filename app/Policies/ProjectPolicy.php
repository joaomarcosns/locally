<?php

namespace App\Policies;

use App\Enums\TeamPermission;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;

class ProjectPolicy
{
    public function view(User $user, Project $project): bool
    {
        return $user->belongsToTeam($project->team);
    }

    public function create(User $user, Team $team): bool
    {
        return $user->hasTeamPermission($team, TeamPermission::CreateProject);
    }

    public function update(User $user, Project $project): bool
    {
        return $user->hasTeamPermission($project->team, TeamPermission::UpdateProject);
    }

    /**
     * Edit texts in one language. Owners and admins edit every language; a member may be limited to some.
     */
    public function translate(User $user, Project $project, string $locale): bool
    {
        if (! $this->view($user, $project)) {
            return false;
        }

        $allowed = $this->update($user, $project) ? null : $project->localesFor($user->id);

        return $allowed === null || in_array($locale, $allowed, true);
    }

    public function review(User $user, Project $project): bool
    {
        return $user->hasTeamPermission($project->team, TeamPermission::ReviewTranslations);
    }
}
