<?php

namespace App\Http\Controllers\Translations;

use App\Actions\Screenshots\AddKeyScreenshot;
use App\Actions\Screenshots\RemoveKeyScreenshot;
use App\Audit\Actor;
use App\Http\Controllers\Controller;
use App\Models\KeyScreenshot;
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
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Screenshots of a key: anyone on the project sees them, people who can change the project add and remove them.
 */
class KeyScreenshotController extends Controller
{
    public function index(string $currentTeam, string $project, string $key): JsonResponse
    {
        [$project, $key] = $this->resolve($currentTeam, $project, $key);
        Gate::authorize('view', $project);

        $screenshots = KeyScreenshot::where('key_id', $key->id)->orderBy('created_at')->get()
            ->map(fn (KeyScreenshot $screenshot) => [
                'id' => $screenshot->id,
                'name' => $screenshot->name,
                'url' => route('keys.screenshots.show', [$currentTeam, $project->slug, $key->id, $screenshot->id]),
            ]);

        return response()->json(['screenshots' => $screenshots]);
    }

    public function show(string $currentTeam, string $project, string $key, string $screenshot): StreamedResponse
    {
        [$project, $key] = $this->resolve($currentTeam, $project, $key);
        Gate::authorize('view', $project);
        $screenshot = KeyScreenshot::where('key_id', $key->id)->where('_id', $screenshot)->firstOrFail();

        return KeyScreenshot::disk()->response($screenshot->path, $screenshot->name, [
            'Content-Type' => $screenshot->mime,
            'X-Content-Type-Options' => 'nosniff',
            // Same-origin files: never let one run as a document, whatever it contains.
            'Content-Security-Policy' => "sandbox; default-src 'none'",
            'Cache-Control' => 'private, max-age=3600',
        ], 'inline');
    }

    public function store(Request $request, string $currentTeam, string $project, string $key, AddKeyScreenshot $addKeyScreenshot): RedirectResponse
    {
        [$project, $key] = $this->resolve($currentTeam, $project, $key);
        Gate::authorize('update', $project);

        $request->validate([
            'screenshot' => ['required', 'file', 'image', 'mimes:'.implode(',', KeyScreenshot::MIMES), 'max:'.KeyScreenshot::MAX_KB],
        ]);

        try {
            $addKeyScreenshot->handle($project, $key, $request->file('screenshot'), $request->user()->id, Actor::user($request->user()));
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['screenshot' => __('A key can have at most :count screenshots.', ['count' => KeyScreenshot::MAX_PER_KEY])]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Screenshot added.')]);

        return back();
    }

    public function destroy(Request $request, string $currentTeam, string $project, string $key, string $screenshot, RemoveKeyScreenshot $removeKeyScreenshot): RedirectResponse
    {
        [$project, $key] = $this->resolve($currentTeam, $project, $key);
        Gate::authorize('update', $project);
        $screenshot = KeyScreenshot::where('key_id', $key->id)->where('_id', $screenshot)->firstOrFail();

        $removeKeyScreenshot->handle($project, $key, $screenshot, Actor::user($request->user()));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Screenshot removed.')]);

        return back();
    }

    /** @return array{Project, TranslationKey} */
    private function resolve(string $teamSlug, string $projectSlug, string $keyId): array
    {
        $project = Team::where('slug', $teamSlug)->firstOrFail()->projects()->where('slug', $projectSlug)->firstOrFail();

        return [$project, TranslationKey::anyBranch()->where('project_id', $project->id)->where('_id', $keyId)->firstOrFail()];
    }
}
