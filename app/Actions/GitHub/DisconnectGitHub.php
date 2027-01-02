<?php

namespace App\Actions\GitHub;

use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Models\GitHubConnection;
use App\Models\Project;
use Illuminate\Support\Facades\DB;

class DisconnectGitHub
{
    public function __construct(private AuditRecorder $audit) {}

    /** Stop syncing. An open pull request stays on GitHub for people to merge or close. */
    public function handle(Project $project, GitHubConnection $connection, Actor $actor): void
    {
        DB::transaction(function () use ($project, $connection, $actor) {
            $this->audit->record(
                action: 'github.disconnected',
                actor: $actor,
                subject: ['type' => 'github_connection', 'id' => $connection->id, 'label' => $connection->label()],
                changes: AuditRecorder::diff(ConnectGitHub::audited($connection), []),
                teamId: $project->team_id,
                projectId: $project->id,
            );

            $connection->delete();
        });
    }
}
