<?php

namespace App\Http\Controllers\Projects;

use App\Actions\Projects\CreateProject;
use App\Actions\Projects\UpdateProject;
use App\Audit\Actor;
use App\Exceptions\VersionConflict;
use App\Http\Controllers\Controller;
use App\Http\Requests\Projects\SaveProjectRequest;
use App\Http\Resources\ProjectResource;
use App\Models\Project;
use App\Models\Team;
use App\Support\ProjectProgress;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
        ]);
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
