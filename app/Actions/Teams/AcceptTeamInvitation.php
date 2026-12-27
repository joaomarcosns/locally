<?php

namespace App\Actions\Teams;

use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Models\TeamInvitation;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class AcceptTeamInvitation
{
    public function __construct(private AuditRecorder $audit) {}

    /**
     * The accepting user is the actor: they join the team and switch to it.
     */
    public function handle(TeamInvitation $invitation, User $user): void
    {
        DB::transaction(function () use ($invitation, $user) {
            $team = $invitation->team;

            // Not firstOrCreate: it opens a nested transaction, which MongoDB cannot run.
            if (! $user->belongsToTeam($team)) {
                $team->addMember($user, $invitation->role);
            }

            $invitation->update(['accepted_at' => now()]);

            $this->audit->record(
                action: 'invitation.accepted',
                actor: Actor::user($user),
                subject: ['type' => 'team_invitation', 'id' => $invitation->id, 'label' => $invitation->email],
                changes: AuditRecorder::diff(
                    ['accepted_at' => null],
                    ['accepted_at' => $invitation->accepted_at->toIso8601ZuluString()],
                ),
                teamId: $team->id,
            );

            $user->switchTeam($team);
        });
    }
}
