<?php

namespace App\Actions\Teams;

use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class ChangeMemberRole
{
    public function __construct(private AuditRecorder $audit) {}

    public function handle(Team $team, User $member, TeamRole $role, Actor $actor): void
    {
        DB::transaction(function () use ($team, $member, $role, $actor) {
            $membership = $team->memberships()->where('user_id', $member->id)->firstOrFail();
            $before = $membership->role;

            $membership->update(['role' => $role]);

            $this->audit->record(
                action: 'member.role_changed',
                actor: $actor,
                subject: ['type' => 'team', 'id' => $team->id, 'label' => $team->name],
                changes: ['member' => [
                    'before' => ['id' => $member->id, 'name' => $member->name, 'role' => $before->value],
                    'after' => ['id' => $member->id, 'name' => $member->name, 'role' => $role->value],
                ]],
                teamId: $team->id,
            );
        });
    }
}
