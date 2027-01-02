<?php

namespace App\Http\Controllers\Projects;

use App\Actions\GitHub\ConnectGitHub;
use App\Actions\GitHub\DisconnectGitHub;
use App\Audit\Actor;
use App\GitHub\GitHubClient;
use App\GitHub\GitHubException;
use App\Http\Controllers\Controller;
use App\Models\GitHubConnection;
use App\Models\Project;
use App\Models\Team;
use App\Support\TranslationFile;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

class GitHubController extends Controller
{
    /** The connection waiting for GitHub's sign-in, kept in the session with its one-time state. */
    private const PENDING = 'github.connect';

    /**
     * Check the repository, branch and layout, then send the person to GitHub to sign in, so the callback can
     * confirm which app installation they may bind.
     */
    public function store(Request $request, string $currentTeam, string $project, GitHubClient $github): Response
    {
        $project = $this->project($currentTeam, $project);
        Gate::authorize('update', $project);
        abort_unless(GitHubClient::configured(), 404);

        $data = $request->validate([
            'repository' => ['required', 'string', 'max:140', 'regex:'.GitHubConnection::REPOSITORY_PATTERN],
            'base_branch' => ['required', 'string', 'max:200', 'regex:'.GitHubConnection::BRANCH_PATTERN],
            'path' => ['required', 'string', 'max:200', $this->layout(...)],
            'format' => ['required', Rule::in(array_keys(TranslationFile::FORMATS))],
        ]);

        if (GitHubConnection::where('project_id', $project->id)->exists()) {
            return back()->withErrors(['repository' => __('Disconnect the connected repository first.')]);
        }

        $state = Str::random(40);
        $request->session()->put(self::PENDING, ['state' => $state, 'project_id' => $project->id, ...$data]);

        return Inertia::location($github->authorizeUrl($state, route('github.callback')));
    }

    /** GitHub's sign-in sends the person back here with a one-time code and the state this session holds. */
    public function callback(Request $request, GitHubClient $github, ConnectGitHub $connect): RedirectResponse
    {
        $pending = $request->session()->pull(self::PENDING);

        abort_unless(is_array($pending) && hash_equals($pending['state'], (string) $request->query('state')), 403);

        $project = Project::with('team')->where('_id', (string) $pending['project_id'])->firstOrFail();
        Gate::authorize('update', $project);
        $settings = redirect()->route('projects.settings', ['current_team' => $project->team->slug, 'project' => $project->slug]);
        $code = $request->query('code');

        // GitHub sends no code when the person cancels the sign-in.
        if (! is_string($code) || $code === '') {
            return $settings->withErrors(['github' => __('The GitHub sign-in was cancelled.')]);
        }

        try {
            $connect->handle(
                $project,
                $github->userToken($code),
                $pending['repository'], $pending['base_branch'], $pending['path'], $pending['format'],
                Actor::user($request->user()),
            );
        } catch (InvalidArgumentException|GitHubException $exception) {
            return $settings->withErrors(['github' => __($exception->getMessage())]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('GitHub repository connected.')]);

        return $settings;
    }

    public function destroy(Request $request, string $currentTeam, string $project, DisconnectGitHub $disconnect): RedirectResponse
    {
        $project = $this->project($currentTeam, $project);
        Gate::authorize('update', $project);

        $disconnect->handle($project, GitHubConnection::where('project_id', $project->id)->firstOrFail(), Actor::user($request->user()));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('GitHub repository disconnected.')]);

        return back();
    }

    private function layout(string $attribute, mixed $value, Closure $fail): void
    {
        if ($error = GitHubConnection::pathError((string) $value)) {
            $fail(__($error));
        }
    }

    private function project(string $teamSlug, string $slug): Project
    {
        return Team::where('slug', $teamSlug)->firstOrFail()->projects()->where('slug', $slug)->firstOrFail();
    }
}
