<?php

namespace App\Http\Controllers\Translations;

use App\Actions\Translations\DeleteBranch;
use App\Actions\Translations\MergeBranch;
use App\Audit\Actor;
use App\Exceptions\UnresolvedMergeConflicts;
use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\Team;
use App\Models\TranslationKey;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use InvalidArgumentException;

/**
 * The editor's merge and delete of a translation branch, through the same Actions as the API, so both agree
 * (data-model.md#branch-merge). Publishing to main or discarding a branch is for people who can change the project.
 */
class BranchController extends Controller
{
    public function preview(Request $request, string $currentTeam, string $project, MergeBranch $merge): JsonResponse
    {
        $project = $this->project($currentTeam, $project);
        Gate::authorize('update', $project);

        try {
            return response()->json($merge->preview($project, $this->branch($request)));
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['branch' => $exception->getMessage()]);
        }
    }

    public function merge(Request $request, string $currentTeam, string $project, MergeBranch $merge): RedirectResponse
    {
        $project = $this->project($currentTeam, $project);
        Gate::authorize('update', $project);
        $branch = $this->branch($request);
        $data = $request->validate([
            'keys' => ['present', 'array', 'max:5000'],
            'keys.*' => ['string', 'max:300'],
            'choices' => ['nullable', 'array'],
            'choices.*.key' => ['required', 'string', 'max:300'],
            'choices.*.locale' => ['required', 'string', 'max:35'],
            'choices.*.choice' => ['required', 'in:branch,main'],
            'choices.*.version' => ['present', 'nullable', 'integer', 'min:1'],
        ]);

        try {
            $result = $merge->handle($project, $branch, $data['keys'], $data['choices'] ?? [], Actor::user($request->user()));
        } catch (UnresolvedMergeConflicts) {
            throw ValidationException::withMessages(['choices' => __('Main changed while you were choosing. Review the conflicts again.')]);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['branch' => $exception->getMessage()]);
        }

        Inertia::flash('toast', $result['conflicts'] === []
            ? ['type' => 'success', 'message' => __('Keys merged into main: :count.', ['count' => count($result['merged'])])]
            : ['type' => 'error', 'message' => __(':merged merged; :conflicts changed on main during the merge and stayed on the branch.', ['merged' => count($result['merged']), 'conflicts' => count($result['conflicts'])])]);

        // What is left of the branch, or main once nothing is.
        $left = TranslationKey::onBranch($branch)->where('project_id', $project->id)->exists();

        return to_route('projects.show', ['project' => $project->slug, ...($left ? ['branch' => $branch] : [])]);
    }

    public function destroy(Request $request, string $currentTeam, string $project, DeleteBranch $deleteBranch): RedirectResponse
    {
        $project = $this->project($currentTeam, $project);
        Gate::authorize('update', $project);
        $branch = $this->branch($request);

        try {
            $count = $deleteBranch->handle($project, $branch, Actor::user($request->user()));
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['branch' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Branch :branch deleted, with its keys: :count.', ['branch' => $branch, 'count' => $count])]);

        return to_route('projects.show', ['project' => $project->slug]);
    }

    private function project(string $teamSlug, string $slug): Project
    {
        return Team::where('slug', $teamSlug)->firstOrFail()->projects()->where('slug', $slug)->firstOrFail();
    }

    private function branch(Request $request): string
    {
        return $request->validate(['branch' => ['required', 'string', 'regex:'.TranslationKey::BRANCH_PATTERN]])['branch'];
    }
}
