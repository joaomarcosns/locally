<?php

namespace App\Actions\Teams;

use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Models\Team;
use Illuminate\Support\Facades\DB;

class RenameTeam
{
    public function __construct(private AuditRecorder $audit) {}

    public function handle(Team $team, string $name, Actor $actor): Team
    {
        return DB::transaction(function () use ($team, $name, $actor) {
            $team = Team::whereKey($team->id)->lockForUpdate()->firstOrFail();
            $before = ['name' => $team->name, 'slug' => $team->slug];

            $team->update(['name' => $name]);

            $changes = AuditRecorder::diff($before, ['name' => $team->name, 'slug' => $team->slug]);

            // Saving the same name changes nothing, so there is nothing to audit.
            if ($changes !== []) {
                $this->audit->record(
                    action: 'team.updated',
                    actor: $actor,
                    subject: ['type' => 'team', 'id' => $team->id, 'label' => $team->name],
                    changes: $changes,
                    teamId: $team->id,
                );
            }

            return $team;
        });
    }
}
