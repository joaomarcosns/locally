<?php

namespace App\Actions\Teams;

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;

class CreateTeam
{
    /**
     * Create a new team and add the user as owner.
     *
     * Callers run this inside DB::transaction: MongoDB cannot nest transactions.
     */
    public function handle(User $user, string $name, bool $isPersonal = false): Team
    {
        $team = Team::create([
            'name' => $name,
            'is_personal' => $isPersonal,
        ]);

        $team->addMember($user, TeamRole::Owner);

        $user->switchTeam($team);

        return $team;
    }
}
