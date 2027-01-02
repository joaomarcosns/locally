<?php

namespace App\Http\Controllers\Projects;

use App\Actions\Projects\CreateProject;
use App\Actions\Projects\SetDelivery;
use App\Actions\Projects\SetFallbackLocales;
use App\Actions\Projects\SetLocaleAccess;
use App\Actions\Projects\UpdateProject;
use App\Audit\Actor;
use App\Enums\TeamRole;
use App\Exceptions\VersionConflict;
use App\GitHub\GitHubClient;
use App\Http\Controllers\Controller;
use App\Http\Requests\Projects\SaveProjectRequest;
use App\Http\Resources\ProjectResource;
use App\Models\GitHubConnection;
use App\Models\Membership;
use App\Models\Project;
use App\Models\Release;
use App\Models\Team;
use App\Models\User;
use App\Support\ProjectProgress;
use App\Support\TranslationFile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ProjectController extends Controller
{
    public function index(Request $request, string $currentTeam): Response
    {
        $team = $this->team($currentTeam);
        $projects = $team->projects()->orderBy('name')->get();

        return Inertia::render('projects/index', [
            'projects' => ProjectResource::collection($projects)->resolve(),
            'progress' => (object) ProjectProgress::for($projects),
            'canCreate' => $request->user()->can('create', [Project::class, $team]),
        ]);
    }

    public function store(SaveProjectRequest $request, string $currentTeam, CreateProject $createProject): RedirectResponse
    {
        $team = $this->team($currentTeam);
        Gate::authorize('create', [Project::class, $team]);

        $project = $createProject->handle(
            $team,
            $request->validated('name'),
            $request->validated('base_locale'),
            $request->validated('locales', []),
            Actor::user($request->user()),
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Project created.')]);

        return to_route('projects.show', ['project' => $project->slug]);
    }

    public function settings(Request $request, string $currentTeam, string $project): Response
    {
        $project = $this->project($currentTeam, $project);
        Gate::authorize('view', $project);

        return Inertia::render('projects/settings', [
            'project' => (new ProjectResource($project))->resolve(),
            'canUpdate' => $request->user()->can('update', $project),
            // Members only: owners and admins can change these settings, so a limit would not hold them.
            'members' => $request->user()->can('update', $project)
                ? $this->members($project)->map(fn (User $member) => [
                    'id' => $member->id,
                    'name' => $member->name,
                    'locales' => $project->localesFor($member->id),
                ])->values()
                : [],
            'deliveryUrl' => $request->user()->can('update', $project) && $project->delivery_key !== null
                ? route('api.v1.delivery', ['key' => $project->delivery_key, 'locale' => '__LOCALE__'])
                : null,
            'releases' => $request->user()->can('update', $project)
                ? Release::where('project_id', $project->id)->orderByDesc('created_at')->get()->map(fn (Release $release) => [
                    'id' => $release->id,
                    'name' => $release->name,
                    'keys' => $release->keys,
                    'locales' => $release->locales,
                    'created_by' => $release->created_by,
                    'created_at' => $release->created_at?->toIso8601ZuluString(),
                ])->values()
                : [],
            'github' => $request->user()->can('update', $project) ? $this->github($project) : null,
        ]);
    }

    /**
     * The GitHub section: whether the server has an app, and the connection without any credential.
     *
     * @return array<string, mixed>
     */
    private function github(Project $project): array
    {
        $connection = GitHubConnection::where('project_id', $project->id)->first();

        return [
            'available' => GitHubClient::configured(),
            'installUrl' => GitHubClient::installUrl(),
            'formats' => array_keys(TranslationFile::FORMATS),
            'connection' => $connection === null ? null : [
                'repository' => $connection->repository,
                'base_branch' => $connection->base_branch,
                'head_branch' => $connection->head_branch,
                'path' => $connection->path,
                'format' => $connection->format,
                'status' => $connection->status,
                'pull_request_number' => $connection->pull_request_number,
                'pull_request_url' => $connection->pull_request_url,
                'last_error' => $connection->last_error,
                'last_synced_at' => $connection->last_synced_at?->toIso8601ZuluString(),
            ],
        ];
    }

    public function delivery(Request $request, string $currentTeam, string $project, SetDelivery $setDelivery): RedirectResponse
    {
        $project = $this->project($currentTeam, $project);
        Gate::authorize('update', $project);

        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'version' => ['required', 'integer', 'min:1'],
        ]);

        try {
            $setDelivery->handle($project, $data['enabled'], $data['version'], Actor::user($request->user()));
        } catch (VersionConflict) {
            throw ValidationException::withMessages(['version' => __('Someone else changed this project while you were editing. Reload to see their changes.')]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $data['enabled'] ? __('Delivery link ready.') : __('Delivery link turned off.')]);

        return back();
    }

    public function fallbacks(Request $request, string $currentTeam, string $project, SetFallbackLocales $setFallbackLocales): RedirectResponse
    {
        $project = $this->project($currentTeam, $project);
        Gate::authorize('update', $project);

        $data = $request->validate([
            'fallbacks' => ['array'],
            'fallbacks.*' => ['nullable', 'string'],
            'version' => ['required', 'integer', 'min:1'],
        ]);

        try {
            $setFallbackLocales->handle($project, $data['fallbacks'] ?? [], $data['version'], Actor::user($request->user()));
        } catch (VersionConflict) {
            throw ValidationException::withMessages(['version' => __('Someone else changed this project while you were editing. Reload to see their changes.')]);
        } catch (\InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['fallbacks' => __($exception->getMessage())]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Fallback languages saved.')]);

        return back();
    }

    public function localeAccess(Request $request, string $currentTeam, string $project, string $member, SetLocaleAccess $setLocaleAccess): RedirectResponse
    {
        $project = $this->project($currentTeam, $project);
        Gate::authorize('update', $project);
        $member = $this->members($project)->firstWhere('id', $member) ?? abort(404);

        $data = $request->validate([
            'all' => ['boolean'],
            'locales' => ['array'],
            'locales.*' => ['string'],
            'version' => ['required', 'integer', 'min:1'],
        ]);

        try {
            $setLocaleAccess->handle(
                $project,
                $member,
                ($data['all'] ?? false) ? null : ($data['locales'] ?? []),
                $data['version'],
                Actor::user($request->user()),
            );
        } catch (VersionConflict) {
            throw ValidationException::withMessages(['version' => __('Someone else changed this project while you were editing. Reload to see their changes.')]);
        } catch (\InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['locales' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Language access for :name saved.', ['name' => $member->name])]);

        return back();
    }

    /**
     * The team's members with the Member role: the people a language limit applies to.
     *
     * @return Collection<int, User>
     */
    private function members(Project $project)
    {
        $ids = Membership::where('team_id', $project->team_id)->where('role', TeamRole::Member->value)->pluck('user_id')->all();

        return User::whereIn('id', $ids)->orderBy('name')->get();
    }

    public function update(SaveProjectRequest $request, string $currentTeam, string $project, UpdateProject $updateProject): RedirectResponse
    {
        $project = $this->project($currentTeam, $project);
        Gate::authorize('update', $project);

        try {
            $updateProject->handle(
                $project,
                $request->validated('name'),
                $request->validated('base_locale'),
                $request->validated('locales'),
                $request->boolean('require_review'),
                (int) $request->validated('version'),
                Actor::user($request->user()),
            );
        } catch (VersionConflict) {
            throw ValidationException::withMessages([
                'version' => __('Someone else saved this project while you were editing. Reload to see their changes.'),
            ]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Project saved.')]);

        return back();
    }

    private function team(string $slug): Team
    {
        return Team::where('slug', $slug)->firstOrFail();
    }

    private function project(string $teamSlug, string $slug): Project
    {
        return $this->team($teamSlug)->projects()->where('slug', $slug)->firstOrFail();
    }
}
