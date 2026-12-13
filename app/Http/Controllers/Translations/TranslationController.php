<?php

namespace App\Http\Controllers\Translations;

use App\Actions\Translations\CreateKey;
use App\Actions\Translations\DeleteKey;
use App\Actions\Translations\SaveTranslation;
use App\Audit\Actor;
use App\Exceptions\VersionConflict;
use App\Http\Controllers\Controller;
use App\Http\Requests\Translations\CreateKeyRequest;
use App\Http\Requests\Translations\SaveTranslationRequest;
use App\Http\Resources\ProjectResource;
use App\Http\Resources\TranslationKeyResource;
use App\Models\Project;
use App\Models\Team;
use App\Models\TranslationKey;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use MongoDB\BSON\Regex;

/**
 * The translation editor: list keys with one target language, add keys, save translations.
 */
class TranslationController extends Controller
{
    private const STATES = ['missing', 'draft', 'approved', 'outdated'];

    public function show(Request $request, string $currentTeam, string $project): Response
    {
        $project = $this->project($currentTeam, $project);
        Gate::authorize('view', $project);

        $targets = array_values(array_diff($project->locales, [$project->base_locale]));
        $locale = in_array($request->query('locale'), $targets, true) ? $request->query('locale') : ($targets[0] ?? $project->base_locale);
        $state = in_array($request->query('state'), self::STATES, true) ? $request->query('state') : null;
        $search = trim((string) $request->query('search'));

        $query = TranslationKey::where('project_id', $project->id);

        if ($state === 'missing') {
            $query->whereNull("translations.$locale");
        } elseif ($state !== null) {
            $query->where("translations.$locale.state", $state);
        }

        if ($search !== '') {
            // shortcut: unindexed regex scan, fine for thousands of keys; add the planned text index past that.
            $pattern = new Regex(preg_quote($search), 'i');
            $query->where(fn ($where) => $where
                ->where('key', 'regex', $pattern)
                ->orWhere('namespace', 'regex', $pattern)
                ->orWhere("translations.{$project->base_locale}.value", 'regex', $pattern)
                ->orWhere("translations.$locale.value", 'regex', $pattern));
        }

        // shortcut: offset pagination; the editor plan asks for cursor pagination at tens of thousands of keys.
        $keys = $query->orderBy('namespace')->orderBy('key')->paginate(50)->withQueryString();

        return Inertia::render('projects/show', [
            'project' => (new ProjectResource($project))->resolve(),
            // Not "locale": that shared prop is the interface language.
            'targetLocale' => $locale,
            'filters' => ['state' => $state, 'search' => $search],
            'keys' => $keys->through(fn (TranslationKey $key) => (new TranslationKeyResource($key, $project->base_locale, $locale))->resolve()),
            'canDeleteKeys' => $request->user()->can('update', $project),
        ]);
    }

    public function storeKey(CreateKeyRequest $request, string $currentTeam, string $project, CreateKey $createKey): RedirectResponse
    {
        $project = $this->project($currentTeam, $project);
        Gate::authorize('view', $project);

        try {
            $key = $createKey->handle(
                $project,
                $request->validated('namespace'),
                $request->validated('key'),
                $request->validated('description'),
                $request->validated('value'),
                Actor::user($request->user()),
            );
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['key' => __('This project already has this key.')]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Key :key added.', ['key' => $key->label()])]);

        return back();
    }

    public function update(SaveTranslationRequest $request, string $currentTeam, string $project, string $key, string $locale, SaveTranslation $saveTranslation): RedirectResponse
    {
        $project = $this->project($currentTeam, $project);
        Gate::authorize('view', $project);
        $translationKey = $this->key($project, $key);

        try {
            $saveTranslation->handle(
                $project,
                $translationKey,
                $locale,
                $request->validated('value'),
                $request->validated('version'),
                Actor::user($request->user()),
            );
        } catch (VersionConflict) {
            throw ValidationException::withMessages([
                'version' => __('Someone else saved this translation while you were editing. Press Enter to keep yours, or Esc to keep theirs.'),
            ]);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['value' => $exception->getMessage()]);
        }

        return back();
    }

    public function destroyKey(Request $request, string $currentTeam, string $project, string $key, DeleteKey $deleteKey): RedirectResponse
    {
        $project = $this->project($currentTeam, $project);
        Gate::authorize('update', $project);
        $translationKey = $this->key($project, $key);

        $deleteKey->handle($project, $translationKey, Actor::user($request->user()));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Key :key deleted.', ['key' => $translationKey->label()])]);

        return back();
    }

    private function project(string $teamSlug, string $slug): Project
    {
        return Team::where('slug', $teamSlug)->firstOrFail()->projects()->where('slug', $slug)->firstOrFail();
    }

    private function key(Project $project, string $id): TranslationKey
    {
        return TranslationKey::where('project_id', $project->id)->where('_id', $id)->firstOrFail();
    }
}
