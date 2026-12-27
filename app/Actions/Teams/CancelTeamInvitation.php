<?php

namespace App\Actions\Teams;

use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Models\TeamInvitation;
use Illuminate\Support\Facades\DB;

class CancelTeamInvitation
{
    public function __construct(private AuditRecorder $audit) {}

    public function handle(TeamInvitation $invitation, Actor $actor): void
    {
        DB::transaction(function () use ($invitation, $actor) {
            $this->audit->record(
                action: 'invitation.cancelled',
                actor: $actor,
                subject: ['type' => 'team_invitation', 'id' => $invitation->id, 'label' => $invitation->email],
                changes: AuditRecorder::diff(['email' => $invitation->email, 'role' => $invitation->role->value], []),
                teamId: $invitation->team_id,
            );

            $invitation->delete();
        });
    }
}
