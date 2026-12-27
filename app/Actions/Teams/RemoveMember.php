<?php

namespace App\Actions\Teams;

use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class RemoveMember
{
    public function __construct(private AuditRecorder $audit) {}

    public function handle(Team $team, User $member, Actor $actor): void
    {
        DB::transaction(function () use ($team, $member, $actor) {
            $membership = $team->memberships()->where('user_id', $member->id)->firstOrFail();

            $this->audit->record(
                action: 'member.removed',
                actor: $actor,
                subject: ['type' => 'team', 'id' => $team->id, 'label' => $team->name],
                changes: ['member' => [
                    'before' => ['id' => $member->id, 'name' => $member->name, 'role' => $membership->role->value],
                    'after' => null,
                ]],
                teamId: $team->id,
            );

            $membership->delete();

            if ($member->isCurrentTeam($team)) {
                $member->switchTeam($member->personalTeam());
            }
        });
    }
}
