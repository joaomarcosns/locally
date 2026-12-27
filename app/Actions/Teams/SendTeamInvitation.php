<?php

namespace App\Actions\Teams;

use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Notifications\Teams\TeamInvitation as TeamInvitationNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

class SendTeamInvitation
{
    public function __construct(private AuditRecorder $audit) {}

    public function handle(Team $team, string $email, TeamRole $role, Actor $actor): TeamInvitation
    {
        $invitation = DB::transaction(function () use ($team, $email, $role, $actor) {
            $invitation = $team->invitations()->create([
                'email' => $email,
                'role' => $role,
                'invited_by' => $actor->id,
                'expires_at' => now()->addDays(3),
            ]);

            // The invitation code is the secret that lets someone join; it never enters the event.
            $this->audit->record(
                action: 'invitation.created',
                actor: $actor,
                subject: ['type' => 'team_invitation', 'id' => $invitation->id, 'label' => $email],
                changes: AuditRecorder::diff([], ['email' => $email, 'role' => $role->value]),
                teamId: $team->id,
            );

            return $invitation;
        });

        // After commit: a rolled-back invitation is never e-mailed.
        Notification::route('mail', $invitation->email)->notify(new TeamInvitationNotification($invitation));

        return $invitation;
    }
}
