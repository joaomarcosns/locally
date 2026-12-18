<?php

namespace App\Http\Middleware;

use App\Models\ApiToken;
use App\Models\Project;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Authenticates a project API token and checks its scope: `api.token:translations:read`.
 *
 * A token belongs to one project. A {project} in the URL that is not the token's project answers 404,
 * so a token cannot discover which other projects exist (docs/api/README.md#authentication).
 */
class AuthenticateApiToken
{
    public function handle(Request $request, Closure $next, string $scope): Response
    {
        $plain = $request->bearerToken();
        $token = $plain !== null ? ApiToken::findUsable($plain) : null;

        if ($token === null) {
            throw new AuthenticationException('The token is missing, invalid, expired, or revoked.');
        }

        // The project may have been deleted since the token was made.
        $project = Project::find($token->project_id);

        if ($project === null || $request->route('project') !== $project->slug) {
            throw new NotFoundHttpException('Project not found.');
        }

        if (! $token->can($scope)) {
            throw new AccessDeniedHttpException("The token lacks the {$scope} scope.");
        }

        // Bookkeeping, not audited (audit.md#action-catalogue). Once a minute is enough to show "last used".
        if ($token->last_used_at === null || $token->last_used_at->lt(now()->subMinute())) {
            $token->update(['last_used_at' => now()]);
        }

        $request->attributes->set('api_token', $token);
        $request->attributes->set('project', $project);

        return $next($request);
    }
}
