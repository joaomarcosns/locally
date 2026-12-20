<?php

namespace App\Actions\Notifications;

use App\Actions\Translations\ApproveTranslation;
use App\Enums\TeamPermission;
use App\Models\Project;
use App\Models\Team;
use App\Models\TranslationKey;
use App\Notifications\ReviewDigest;
use Illuminate\Support\Facades\Notification;

class SendReviewDigests
{
    /**
     * E-mail each team's reviewers (owners and admins) the projects with translations waiting for review.
     * Teams with nothing waiting get no e-mail. Sending changes no data, so nothing is audited.
     *
     * @return int how many e-mails were queued
     */
    public function handle(): int
    {
        $sent = 0;

        foreach (Team::query()->cursor() as $team) {
            $projects = [];

            foreach (Project::where('team_id', $team->id)->orderBy('name')->get() as $project) {
                $waiting = $this->waiting($project);

                if ($waiting > 0) {
                    $projects[] = [
                        'name' => $project->name,
                        'waiting' => $waiting,
                        'url' => route('projects.review', ['current_team' => $team->slug, 'project' => $project->slug]),
                    ];
                }
            }

            if ($projects === []) {
                continue;
            }

            $reviewers = $team->members()->get()->filter(fn ($user) => $user->wantsReviewDigest() && $user->hasTeamPermission($team, TeamPermission::ReviewTranslations));
            Notification::send($reviewers, new ReviewDigest($team->name, $projects));
            $sent += $reviewers->count();
        }

        return $sent;
    }

    private function waiting(Project $project): int
    {
        $count = 0;

        foreach (array_diff($project->locales, [$project->base_locale]) as $locale) {
            $count += TranslationKey::where('project_id', $project->id)->whereIn("translations.$locale.state", ApproveTranslation::PENDING)->count();
        }

        return $count;
    }
}
