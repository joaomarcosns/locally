<?php

namespace App\Http\Controllers\Api\V1;

use App\Audit\Actor;
use App\Http\Controllers\Controller;
use App\Models\ApiToken;
use App\Models\Project;
use App\Models\TranslationKey;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use MongoDB\Laravel\Eloquent\Builder;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Shared helpers for token-authenticated endpoints. AuthenticateApiToken has already put the token and its
 * project on the request.
 */
abstract class ApiController extends Controller
{
    protected function project(Request $request): Project
    {
        return $request->attributes->get('project');
    }

    protected function actor(Request $request): Actor
    {
        /** @var ApiToken $token */
        $token = $request->attributes->get('api_token');

        return Actor::token($token);
    }

    /**
     * The branch a request works on: the `branch` query or body field, main when absent or "main" (stored as null).
     *
     * @throws ValidationException when the name is not a branch name
     */
    protected function branch(Request $request): ?string
    {
        $branch = $request->input('branch');

        if ($branch !== null && (! is_string($branch) || ! preg_match(TranslationKey::BRANCH_PATTERN, $branch))) {
            throw ValidationException::withMessages(['branch' => 'Branch names use letters, numbers, ., /, - and _, up to 100 characters.']);
        }

        return TranslationKey::branchName($branch);
    }

    /** A key by its "namespace:key" id, on the request's branch: a key on another branch is not found. */
    protected function key(Project $project, string $id, ?string $branch = null): TranslationKey
    {
        [$namespace, $key] = explode(':', $id, 2) + [1 => ''];

        return TranslationKey::onBranch($branch)->where('project_id', $project->id)->where('namespace', $namespace)->where('key', $key)->first()
            ?? throw new NotFoundHttpException("Key {$id} not found.");
    }

    /**
     * One page of a cursor-paginated list, ordered by _id (docs/api/README.md#pagination).
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return array{0: Collection<int, TModel>, 1: ?string} the page and the next cursor
     */
    protected function page(Request $request, Builder $query, bool $newestFirst = false): array
    {
        $limit = max(1, min(500, (int) $request->query('limit', '100')));

        if ($cursor = $request->query('cursor')) {
            $after = base64_decode(strtr((string) $cursor, '-_', '+/'), true);

            if ($after === false || ! preg_match('/^[0-9a-f]{24}$/', $after)) {
                throw new BadRequestHttpException('The cursor is not valid.');
            }

            $query->where('_id', $newestFirst ? '<' : '>', $after);
        }

        $items = $query->orderBy('_id', $newestFirst ? 'desc' : 'asc')->limit($limit + 1)->get();
        $next = $items->count() > $limit ? rtrim(strtr(base64_encode((string) $items[$limit - 1]->getKey()), '+/', '-_'), '=') : null;

        return [$items->take($limit), $next];
    }
}
