<?php

namespace App\Http\Controllers\Projects;

use App\Actions\Releases\CreateRelease;
use App\Actions\Releases\DeleteRelease;
use App\Audit\Actor;
use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\Release;
use App\Models\Team;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use InvalidArgumentException;

/**
 * Frozen versions of the delivery link, managed from project settings by people who can change the project.
 */
class ReleaseController extends Controller
{
    public function store(Request $request, string $currentTeam, string $project, CreateRelease $createRelease): RedirectResponse
    {
        $project = $this->project($currentTeam, $project);
        Gate::authorize('update', $project);
        $name = $request->validate(['name' => ['required', 'string', 'max:40']])['name'];

        try {
            $release = $createRelease->handle($project, $name, $request->user()->name, Actor::user($request->user()));
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['name' => __($exception->getMessage(), ['count' => Release::MAX_PER_PROJECT])]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Version :name frozen.', ['name' => $release->name])]);

        return back();
    }

    public function destroy(Request $request, string $currentTeam, string $project, string $release, DeleteRelease $deleteRelease): RedirectResponse
    {
        $project = $this->project($currentTeam, $project);
        Gate::authorize('update', $project);
        $release = Release::where('project_id', $project->id)->where('_id', $release)->firstOrFail();

        $deleteRelease->handle($project, $release, Actor::user($request->user()));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Version :name deleted.', ['name' => $release->name])]);

        return back();
    }

    private function project(string $teamSlug, string $slug): Project
    {
        return Team::where('slug', $teamSlug)->firstOrFail()->projects()->where('slug', $slug)->firstOrFail();
    }
}
