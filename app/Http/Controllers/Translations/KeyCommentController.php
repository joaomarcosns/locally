<?php

namespace App\Http\Controllers\Translations;

use App\Actions\Comments\AddKeyComment;
use App\Actions\Comments\RemoveKeyComment;
use App\Audit\Actor;
use App\Http\Controllers\Controller;
use App\Models\KeyComment;
use App\Models\Project;
use App\Models\Team;
use App\Models\TranslationKey;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Comments on a key: everyone on the project reads and writes them; authors and people who can change the
 * project remove them.
 */
class KeyCommentController extends Controller
{
    public function index(Request $request, string $currentTeam, string $project, string $key): JsonResponse
    {
        [$project, $key] = $this->resolve($currentTeam, $project, $key);
        Gate::authorize('view', $project);

        $comments = KeyComment::where('key_id', $key->id)->orderBy('created_at')->get();
        // Names only (no e-mail): anyone on the team can mention anyone else on it.
        $members = $project->team->members()->orderBy('name')->get(['id', 'name']);
        $names = $members->pluck('name', 'id');
        $canModerate = $request->user()->can('update', $project);

        return response()->json([
            // shortcut: every comment of the key in one list; add paging if keys collect hundreds.
            'comments' => $comments->map(fn (KeyComment $comment) => [
                'id' => $comment->id,
                'author' => $names[$comment->author_id] ?? __('Former member'),
                'body' => $comment->body,
                'created_at' => $comment->created_at?->toIso8601ZuluString(),
                'can_remove' => $canModerate || $comment->author_id === $request->user()->id,
            ]),
            'members' => $members->reject(fn (User $user) => $user->id === $request->user()->id)
                ->map(fn (User $user) => ['id' => $user->id, 'name' => $user->name])->values(),
        ]);
    }

    public function store(Request $request, string $currentTeam, string $project, string $key, AddKeyComment $addKeyComment): RedirectResponse
    {
        [$project, $key] = $this->resolve($currentTeam, $project, $key);
        Gate::authorize('view', $project);

        $data = $request->validate([
            'body' => ['required', 'string', 'max:'.KeyComment::MAX_LENGTH],
            'mentions' => ['nullable', 'array', 'max:20'],
            'mentions.*' => ['string'],
        ]);

        try {
            $addKeyComment->handle($project, $key, $request->user(), $data['body'], $data['mentions'] ?? [], Actor::user($request->user()));
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['body' => __('Write a comment first.')]);
        }

        return back();
    }

    public function destroy(Request $request, string $currentTeam, string $project, string $key, string $comment, RemoveKeyComment $removeKeyComment): RedirectResponse
    {
        [$project, $key] = $this->resolve($currentTeam, $project, $key);
        Gate::authorize('view', $project);
        $comment = KeyComment::where('key_id', $key->id)->where('_id', $comment)->firstOrFail();

        abort_unless($comment->author_id === $request->user()->id || $request->user()->can('update', $project), 403);

        $removeKeyComment->handle($project, $key, $comment, Actor::user($request->user()));

        return back();
    }

    /** @return array{Project, TranslationKey} */
    private function resolve(string $teamSlug, string $projectSlug, string $keyId): array
    {
        $project = Team::where('slug', $teamSlug)->firstOrFail()->projects()->where('slug', $projectSlug)->firstOrFail();

        return [$project, TranslationKey::anyBranch()->where('project_id', $project->id)->where('_id', $keyId)->firstOrFail()];
    }
}
