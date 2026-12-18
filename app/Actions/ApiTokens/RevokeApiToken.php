<?php

namespace App\Actions\ApiTokens;

use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Models\ApiToken;
use App\Models\Project;
use Illuminate\Support\Facades\DB;

class RevokeApiToken
{
    public function __construct(private AuditRecorder $audit) {}

    /**
     * Stop a token from working at once. The document stays, so the audit log can still name it.
     */
    public function handle(Project $project, ApiToken $token, Actor $actor): void
    {
        if ($token->revoked_at !== null) {
            return;
        }

        DB::transaction(function () use ($project, $token, $actor) {
            $token->update(['revoked_at' => now()]);

            $this->audit->record(
                action: 'api_token.revoked',
                actor: $actor,
                subject: ['type' => 'api_token', 'id' => $token->id, 'label' => $token->name],
                changes: ['revoked' => ['before' => false, 'after' => true]],
                teamId: $project->team_id,
                projectId: $project->id,
            );
        });
    }
}
