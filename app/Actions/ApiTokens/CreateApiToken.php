<?php

namespace App\Actions\ApiTokens;

use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Models\ApiToken;
use App\Models\Project;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class CreateApiToken
{
    public function __construct(private AuditRecorder $audit) {}

    /**
     * Create a token for one project. The plain token is returned once and never stored.
     *
     * @param  list<string>  $scopes
     * @return array{0: ApiToken, 1: string} the token and its plain value
     *
     * @throws InvalidArgumentException when a scope is unknown or none is given
     */
    public function handle(Project $project, string $name, array $scopes, Actor $actor): array
    {
        $scopes = array_values(array_unique($scopes));

        if ($scopes === [] || array_diff($scopes, ApiToken::SCOPES) !== []) {
            throw new InvalidArgumentException('Choose at least one known scope.');
        }

        // "lcl_" lets secret scanners recognise a leaked token (docs/api/README.md#authentication).
        $plain = 'lcl_'.Str::random(40);

        $token = DB::transaction(function () use ($project, $name, $scopes, $actor, $plain) {
            $token = ApiToken::create([
                'project_id' => $project->id,
                'name' => $name,
                'token_hash' => ApiToken::hash($plain),
                'prefix' => substr($plain, 0, 8),
                'scopes' => $scopes,
                'created_by' => $actor->id,
                'last_used_at' => null,
                'expires_at' => null,
                'revoked_at' => null,
            ]);

            $this->audit->record(
                action: 'api_token.created',
                actor: $actor,
                subject: ['type' => 'api_token', 'id' => $token->id, 'label' => $name],
                changes: AuditRecorder::diff([], ['name' => $name, 'prefix' => $token->prefix, 'scopes' => $scopes]),
                teamId: $project->team_id,
                projectId: $project->id,
            );

            return $token;
        });

        return [$token, $plain];
    }
}
