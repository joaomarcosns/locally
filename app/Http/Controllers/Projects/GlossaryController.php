<?php

namespace App\Http\Controllers\Projects;

use App\Actions\Glossary\AddGlossaryTerm;
use App\Actions\Glossary\RemoveGlossaryTerm;
use App\Actions\Glossary\UpdateGlossaryTerm;
use App\Audit\Actor;
use App\Exceptions\VersionConflict;
use App\Http\Controllers\Controller;
use App\Http\Resources\ProjectResource;
use App\Models\GlossaryTerm;
use App\Models\Project;
use App\Models\Team;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

class GlossaryController extends Controller
{
    public function index(Request $request, string $currentTeam, string $project): Response
    {
        $project = $this->project($currentTeam, $project);
        Gate::authorize('view', $project);

        return Inertia::render('projects/glossary', [
            'project' => (new ProjectResource($project))->resolve(),
            'terms' => GlossaryTerm::where('project_id', $project->id)->orderBy('term')->get()
                ->map(fn (GlossaryTerm $term) => ['id' => $term->id, 'term' => $term->term, 'translations' => (object) $term->translations, 'note' => $term->note, 'version' => $term->version])
                ->values(),
            'canUpdate' => $request->user()->can('update', $project),
        ]);
    }

    public function store(Request $request, string $currentTeam, string $project, AddGlossaryTerm $addTerm): RedirectResponse
    {
        $project = $this->project($currentTeam, $project);
        Gate::authorize('update', $project);

        $data = $request->validate([
            'term' => ['required', 'string', 'max:200'],
            'translations' => ['array'],
            'translations.*' => ['nullable', 'string', 'max:200'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $addTerm->handle($project, $data['term'], $data['translations'] ?? [], $data['note'] ?? null, Actor::user($request->user()));
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['term' => __($exception->getMessage())]);
        }

        return back();
    }

    public function update(Request $request, string $currentTeam, string $project, string $term, UpdateGlossaryTerm $updateTerm): RedirectResponse
    {
        $project = $this->project($currentTeam, $project);
        Gate::authorize('update', $project);
        $glossaryTerm = GlossaryTerm::where('project_id', $project->id)->where('_id', $term)->firstOrFail();

        $data = $request->validate([
            'term' => ['required', 'string', 'max:200'],
            'translations' => ['array'],
            'translations.*' => ['nullable', 'string', 'max:200'],
            'note' => ['nullable', 'string', 'max:500'],
            'version' => ['required', 'integer', 'min:1'],
        ]);

        try {
            $updateTerm->handle($project, $glossaryTerm, $data['term'], $data['translations'] ?? [], $data['note'] ?? null, $data['version'], Actor::user($request->user()));
        } catch (VersionConflict) {
            throw ValidationException::withMessages(['term' => __('Someone else changed this term. Reload to see their change.')]);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['term' => __($exception->getMessage())]);
        }

        return back();
    }

    public function destroy(Request $request, string $currentTeam, string $project, string $term, RemoveGlossaryTerm $removeTerm): RedirectResponse
    {
        $project = $this->project($currentTeam, $project);
        Gate::authorize('update', $project);

        $removeTerm->handle($project, GlossaryTerm::where('project_id', $project->id)->where('_id', $term)->firstOrFail(), Actor::user($request->user()));

        return back();
    }

    private function project(string $teamSlug, string $slug): Project
    {
        return Team::where('slug', $teamSlug)->firstOrFail()->projects()->where('slug', $slug)->firstOrFail();
    }
}
