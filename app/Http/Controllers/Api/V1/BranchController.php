<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Translations\DeleteBranch;
use App\Actions\Translations\MergeBranch;
use App\Exceptions\UnresolvedMergeConflicts;
use App\Http\ProblemDetails;
use App\Models\TranslationKey;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Translation branches: list them, preview and run a merge into main, delete one (docs/api/README.md#branches).
 * The branch is the `branch` query or body field; main itself can be neither merged nor deleted (`422`).
 */
class BranchController extends ApiController
{
    /**
     * List branches.
     *
     * Scope: `translations:read`. The branches of the project that hold keys, with their key counts.
     */
    public function index(Request $request, string $project): JsonResponse
    {
        return response()->json(['data' => TranslationKey::branchesIn($this->project($request)->id)]);
    }

    /**
     * Preview a merge.
     *
     * Scope: `translations:read`. What merging `branch` into main would do, key by key. Saves nothing.
     */
    #[QueryParameter('branch', 'Name of the source branch.', required: true, type: 'string', example: 'feature-login')]
    public function preview(Request $request, string $project, MergeBranch $merge): JsonResponse
    {
        $project = $this->project($request);

        try {
            $preview = $merge->preview($project, $this->namedBranch($request));
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['branch' => $exception->getMessage()]);
        }

        if ($preview['keys'] === []) {
            throw new NotFoundHttpException('The project has no branch with this name.');
        }

        return response()->json(['data' => $preview]);
    }

    /**
     * Merge a branch into main.
     *
     * Scope: `translations:write`. Publishes the selected `keys` (all when absent) of `branch`. Each conflict
     * needs a `choices` entry with the main `version` the preview showed; otherwise the response is `409`
     * (`merge-conflict`) with the current `conflicts` and nothing is merged.
     */
    #[BodyParameter('branch', 'Name of the source branch.', required: true, type: 'string', example: 'feature-login')]
    public function merge(Request $request, string $project, MergeBranch $merge): JsonResponse
    {
        $data = $request->validate([
            'keys' => ['nullable', 'array', 'max:5000'],
            'keys.*' => ['string', 'max:300'],
            'choices' => ['nullable', 'array'],
            'choices.*.key' => ['required', 'string', 'max:300'],
            'choices.*.locale' => ['required', 'string', 'max:35'],
            'choices.*.choice' => ['required', 'in:branch,main'],
            'choices.*.version' => ['present', 'nullable', 'integer', 'min:1'],
        ]);

        try {
            $result = $merge->handle($this->project($request), $this->namedBranch($request), $data['keys'] ?? null, $data['choices'] ?? [], $this->actor($request));
        } catch (UnresolvedMergeConflicts $exception) {
            return ProblemDetails::response(409, $exception->getMessage(), type: 'merge-conflict', title: 'The branch conflicts with main', extra: ['conflicts' => $exception->conflicts]);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['branch' => $exception->getMessage()]);
        }

        return response()->json(['data' => $result]);
    }

    /**
     * Delete a branch.
     *
     * Scope: `keys:delete`. Discards the keys and import baselines of `branch`; main is untouched.
     */
    #[QueryParameter('branch', 'Name of the source branch.', required: true, type: 'string', example: 'feature-login')]
    public function destroy(Request $request, string $project, DeleteBranch $deleteBranch): JsonResponse
    {
        try {
            $count = $deleteBranch->handle($this->project($request), $this->namedBranch($request), $this->actor($request));
        } catch (InvalidArgumentException $exception) {
            if (str_contains($exception->getMessage(), 'no branch')) {
                throw new NotFoundHttpException($exception->getMessage());
            }

            throw ValidationException::withMessages(['branch' => $exception->getMessage()]);
        }

        return response()->json(['data' => ['deleted' => $count]]);
    }

    /** The request's branch, required here: without one it would mean main. */
    private function namedBranch(Request $request): string
    {
        $request->validate(['branch' => ['required']]);

        return $this->branch($request) ?? TranslationKey::MAIN_BRANCH;
    }
}
