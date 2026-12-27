<?php

namespace App\Actions\Teams;

use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class DeleteTeam
{
    public function __construct(private AuditRecorder $audit) {}

    /**
     * Soft-deletes the team and removes its memberships and invitations. The deleting user is the actor and is
     * moved to their next team when this was their current one.
     */
    public function handle(Team $team, User $user): void
    {
        $fallbackTeam = $user->isCurrentTeam($team) ? $user->fallbackTeam($team) : null;

        DB::transaction(function () use ($user, $team) {
            User::where('current_team_id', $team->id)
                ->where('id', '!=', $user->id)
                ->each(fn (User $affectedUser) => $affectedUser->switchTeam($affectedUser->personalTeam()));

            $this->audit->record(
                action: 'team.deleted',
                actor: Actor::user($user),
                subject: ['type' => 'team', 'id' => $team->id, 'label' => $team->name],
                changes: AuditRecorder::diff(['name' => $team->name, 'slug' => $team->slug], []),
                teamId: $team->id,
            );

            $team->invitations()->delete();
            $team->memberships()->delete();
            $team->delete();
        });

        if ($fallbackTeam) {
            $user->switchTeam($fallbackTeam);
        }
    }
}
