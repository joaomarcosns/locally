<?php

namespace App\Http\Controllers\Projects;

use App\Actions\ApiTokens\CreateApiToken;
use App\Actions\ApiTokens\RevokeApiToken;
use App\Audit\Actor;
use App\Http\Controllers\Controller;
use App\Http\Resources\ApiTokenResource;
use App\Http\Resources\ProjectResource;
use App\Models\ApiToken;
use App\Models\Project;
use App\Models\Team;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Project API tokens: list, create (shown once), revoke. Owners and admins only.
 */
class ApiTokenController extends Controller
{
    public function index(string $currentTeam, string $project): Response
    {
        $project = $this->project($currentTeam, $project);
        Gate::authorize('update', $project);

        return Inertia::render('projects/tokens', [
            'project' => (new ProjectResource($project))->resolve(),
            'tokens' => ApiTokenResource::collection(
                ApiToken::where('project_id', $project->id)->whereNull('revoked_at')->orderByDesc('created_at')->get(),
            )->resolve(),
            'scopes' => ApiToken::SCOPES,
        ]);
    }

    public function store(Request $request, string $currentTeam, string $project, CreateApiToken $createToken): RedirectResponse
    {
        $project = $this->project($currentTeam, $project);
        Gate::authorize('update', $project);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'scopes' => ['required', 'array', 'min:1'],
            'scopes.*' => [Rule::in(ApiToken::SCOPES)],
        ]);

        [, $plain] = $createToken->handle($project, $data['name'], array_values($data['scopes']), Actor::user($request->user()));

        // Flashed for one response only: the plain token is never stored.
        Inertia::flash('newToken', $plain);

        return back();
    }

    public function destroy(Request $request, string $currentTeam, string $project, string $token, RevokeApiToken $revokeToken): RedirectResponse
    {
        $project = $this->project($currentTeam, $project);
        Gate::authorize('update', $project);

        $apiToken = ApiToken::where('project_id', $project->id)->where('_id', $token)->firstOrFail();
        $revokeToken->handle($project, $apiToken, Actor::user($request->user()));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Token :name revoked.', ['name' => $apiToken->name])]);

        return back();
    }

    private function project(string $teamSlug, string $slug): Project
    {
        return Team::where('slug', $teamSlug)->firstOrFail()->projects()->where('slug', $slug)->firstOrFail();
    }
}
