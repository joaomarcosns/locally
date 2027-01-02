<?php

namespace App\Http\Controllers\Translations;

use Anthropic\Core\Exceptions\AnthropicException;
use App\Actions\Translations\CreateKey;
use App\Actions\Translations\DeleteKey;
use App\Actions\Translations\RestoreKey;
use App\Actions\Translations\SaveTranslation;
use App\Actions\Translations\SuggestTranslations;
use App\Actions\Translations\TranslateMissing;
use App\Actions\Translations\UpdateKey;
use App\Audit\Actor;
use App\Exceptions\VersionConflict;
use App\Http\Controllers\Controller;
use App\Http\Requests\Translations\CreateKeyRequest;
use App\Http\Requests\Translations\SaveTranslationRequest;
use App\Http\Resources\ProjectResource;
use App\Http\Resources\TranslationKeyResource;
use App\Jobs\TranslateMissing as TranslateMissingJob;
use App\Models\AuditEvent;
use App\Models\Project;
use App\Models\Team;
use App\Models\TranslationKey;
use App\Support\KeyPresence;
use App\Support\TranslationFile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use MongoDB\BSON\ObjectId;
use MongoDB\Laravel\Query\Builder as MongoQuery;

/**
 * The translation editor: list keys with one target language, add keys, save translations.
 */
class TranslationController extends Controller
{
    private const STATES = ['missing', 'draft', 'reviewed', 'approved', 'outdated'];

    /** Keys per editor page; the browser only renders the rows in view. */
    public const PAGE_SIZE = 100;

    public function show(Request $request, string $currentTeam, string $project): Response
    {
        $project = $this->project($currentTeam, $project);
        Gate::authorize('view', $project);

        $targets = array_values(array_diff($project->locales, [$project->base_locale]));
        $locale = in_array($request->query('locale'), $targets, true) ? $request->query('locale') : ($targets[0] ?? $project->base_locale);
        $state = in_array($request->query('state'), self::STATES, true) ? $request->query('state') : null;
        $search = trim((string) $request->query('search'));
        $tag = is_string($request->query('tag')) && preg_match(TranslationKey::TAG_PATTERN, $request->query('tag')) ? $request->query('tag') : null;
        $branch = $this->branch($request);
        $namespaces = TranslationKey::namespacesIn($project->id, $branch);
        $namespace = in_array($request->query('namespace'), $namespaces, true) ? $request->query('namespace') : null;

        $query = TranslationKey::onBranch($branch)->where('project_id', $project->id);

        if ($namespace !== null) {
            $query->where('namespace', $namespace);
        }

        if ($state === 'missing') {
            $query->whereNull("translations.$locale");
        } elseif ($state !== null) {
            $query->where("translations.$locale.state", $state);
        }

        if ($tag !== null) {
            $query->where('tags', $tag);
        }

        if ($search !== '') {
            // The text index covers key, description and search_values (texts of the project's languages only).
            // The MongoDB builder takes a filter document here; Larastan's stub only knows SQL strings.
            $query->whereRaw(['$text' => ['$search' => $search]]); // @phpstan-ignore argument.type
        }

        $total = (clone $query)->count();

        [$rows, $nextCursor, $prevCursor] = $search !== ''
            ? $this->rankedPage($request, $query, [$locale, $state, $search, $tag, $namespace, $branch])
            : $this->orderedPage($request, $query);

        return Inertia::render('projects/show', [
            'project' => (new ProjectResource($project))->resolve(),
            // Not "locale": that shared prop is the interface language.
            'targetLocale' => $locale,
            'filters' => ['state' => $state, 'search' => $search, 'tag' => $tag, 'namespace' => $namespace],
            'namespaces' => $namespaces,
            // The branch shown (main is "main") and the branches that hold keys, for the switcher.
            'branch' => $branch ?? TranslationKey::MAIN_BRANCH,
            'branches' => TranslationKey::branchesIn($project->id),
            'keys' => [
                'data' => $rows->map(fn (TranslationKey $key) => (new TranslationKeyResource($key, $project->base_locale, $locale, $project))->resolve())->all(),
                'total' => $total,
                'next_cursor' => $nextCursor,
                'prev_cursor' => $prevCursor,
            ],
            // Changing or deleting a key (not its translations) is for people who can change the project.
            'canDeleteKeys' => $request->user()->can('update', $project),
            'canSuggest' => SuggestTranslations::providerFor($project->team_id) !== null,
            // Languages this person may edit; null means all.
            'editableLocales' => $request->user()->can('update', $project) ? null : $project->localesFor($request->user()->id),
            // For "download all languages", a ZIP in one of these formats.
            'formats' => array_keys(TranslationFile::FORMATS),
            // Reverb connection for live key presence; null when presence is off.
            'presence' => KeyPresence::config(),
        ]);
    }

    public function storeKey(CreateKeyRequest $request, string $currentTeam, string $project, CreateKey $createKey): RedirectResponse
    {
        $project = $this->project($currentTeam, $project);
        Gate::authorize('view', $project);

        $translations = array_filter((array) $request->validated('translations'), fn ($value) => $value !== null);
        $targets = array_diff($project->locales, [$project->base_locale]);

        if (array_diff(array_keys($translations), $targets) !== []) {
            throw ValidationException::withMessages(['translations' => __('Translations must be for the project languages.')]);
        }

        foreach ([...array_keys($translations), ...($request->validated('value') ? [$project->base_locale] : [])] as $locale) {
            Gate::authorize('translate', [$project, $locale]);
        }

        try {
            $key = $createKey->handle(
                $project,
                $request->validated('namespace'),
                $request->validated('key'),
                $request->validated('description'),
                $request->validated('value'),
                Actor::user($request->user()),
                $translations,
                branch: $this->branch($request),
            );
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['key' => __('This project already has this key.')]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Key :key added.', ['key' => $key->label()])]);

        return back();
    }

    /**
     * Suggested target-language texts for the New key dialog. Saves nothing.
     */
    /**
     * How many keys an AI run for this language would translate, and roughly how many tokens it would use.
     */
    public function aiEstimate(Request $request, string $currentTeam, string $project, TranslateMissing $translateMissing): JsonResponse
    {
        $project = $this->project($currentTeam, $project);
        $locale = $this->aiLocale($request, $project);

        return response()->json($translateMissing->estimate($project, $locale));
    }

    public function aiTranslate(Request $request, string $currentTeam, string $project): RedirectResponse
    {
        $project = $this->project($currentTeam, $project);
        $locale = $this->aiLocale($request, $project);

        TranslateMissingJob::dispatch($project->id, $locale, Actor::user($request->user()));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Translating the missing :locale texts in the background. Drafts appear as they are ready.', ['locale' => $locale])]);

        return back();
    }

    private function aiLocale(Request $request, Project $project): string
    {
        abort_unless(SuggestTranslations::providerFor($project->team_id) !== null, 404);

        $locale = $request->validate([
            'locale' => ['required', 'string', Rule::in(array_values(array_diff($project->locales, [$project->base_locale])))],
        ])['locale'];
        Gate::authorize('translate', [$project, $locale]);

        return $locale;
    }

    public function suggest(Request $request, string $currentTeam, string $project, SuggestTranslations $suggest): JsonResponse
    {
        $project = $this->project($currentTeam, $project);
        Gate::authorize('view', $project);
        abort_unless(SuggestTranslations::providerFor($project->team_id) !== null, 404);

        $data = $request->validate([
            'value' => ['required', 'string', 'max:10000'],
            'namespace' => ['nullable', 'string', 'max:64'],
            'key' => ['nullable', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:1000'],
            'locales' => ['required', 'array', 'max:50'],
            'locales.*' => ['string'],
        ]);

        try {
            $translations = $suggest->handle(
                $project,
                $data['value'],
                ($data['namespace'] ?? TranslationKey::DEFAULT_NAMESPACE).':'.($data['key'] ?? ''),
                $data['description'] ?? null,
                array_values($data['locales']),
            );
        } catch (AnthropicException|RequestException|ConnectionException $exception) {
            report($exception);

            return response()->json(['message' => __('Could not generate translations right now. Try again in a moment.')], 503);
        }

        return response()->json(['translations' => (object) $translations]);
    }

    public function update(SaveTranslationRequest $request, string $currentTeam, string $project, string $key, string $locale, SaveTranslation $saveTranslation): RedirectResponse
    {
        $project = $this->project($currentTeam, $project);
        Gate::authorize('translate', [$project, $locale]);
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

    /**
     * Signs a subscription to one key's presence channel for the Reverb connection `socket_id`.
     * Only members who can see the project get one; 404 when presence is off.
     */
    public function presence(Request $request, string $currentTeam, string $project, string $key): JsonResponse
    {
        abort_if(KeyPresence::config() === null, 404);
        $project = $this->project($currentTeam, $project);
        Gate::authorize('view', $project);
        $translationKey = $this->key($project, $key);

        $socketId = $request->validate(['socket_id' => ['required', 'string', 'regex:/^\d+\.\d+\z/']])['socket_id'];

        return response()->json(KeyPresence::authorize($translationKey, $request->user(), $socketId));
    }

    public function updateKey(Request $request, string $currentTeam, string $project, string $key, UpdateKey $updateKey): RedirectResponse
    {
        $project = $this->project($currentTeam, $project);
        Gate::authorize('update', $project);
        $translationKey = $this->key($project, $key);

        $data = $request->validate([
            'description' => ['nullable', 'string', 'max:1000'],
            'max_length' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'length_limits' => ['sometimes', 'nullable', 'array:'.implode(',', TranslationKey::PLATFORMS)],
            'length_limits.*' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'tags' => ['nullable', 'array', 'max:'.TranslationKey::MAX_TAGS],
            'tags.*' => ['string', 'regex:'.TranslationKey::TAG_PATTERN],
            'version' => ['required', 'integer', 'min:1'],
        ]);

        try {
            $updateKey->handle($project, $translationKey, $data['description'] ?? null, $data['max_length'] ?? null, $data['tags'] ?? [], $data['version'], Actor::user($request->user()), array_key_exists('length_limits', $data) ? ($data['length_limits'] ?? []) : null);
        } catch (VersionConflict) {
            throw ValidationException::withMessages(['version' => __('Someone else changed this key while you were editing. Review their change and try again.')]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Key :key updated.', ['key' => $translationKey->label()])]);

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

    /**
     * Recreate a deleted key from its key.deleted event on the activity page.
     */
    public function restoreKey(Request $request, string $currentTeam, string $project, string $event, RestoreKey $restoreKey): RedirectResponse
    {
        $project = $this->project($currentTeam, $project);
        Gate::authorize('update', $project);
        $deletion = AuditEvent::where('project_id', $project->id)->where('_id', $event)->where('action', 'key.deleted')->firstOrFail();

        try {
            $key = $restoreKey->handle($project, $deletion, Actor::user($request->user()));
        } catch (InvalidArgumentException) {
            Inertia::flash('toast', ['type' => 'error', 'message' => __('The project already has a key named :key.', ['key' => $deletion->subject['label']])]);

            return back();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Key :key restored.', ['key' => $key->label()])]);

        return back();
    }

    /**
     * One editor page in namespace, key, then ID order. A cursor is the last row seen (after) or the first (before),
     * so edits elsewhere never shift a page.
     *
     * @param  Builder<TranslationKey>  $query
     * @return array{0: Collection<int, TranslationKey>, 1: string|null, 2: string|null}
     */
    private function orderedPage(Request $request, Builder $query): array
    {
        $after = TranslationKey::decodeCursor($request->query('after'));
        $before = $after === null ? TranslationKey::decodeCursor($request->query('before')) : null;

        if ($after !== null || $before !== null) {
            TranslationKey::beyondCursor($query, $after ?? $before, $before !== null);
        }

        $direction = $before !== null ? 'desc' : 'asc';
        $rows = $query->orderBy('namespace', $direction)->orderBy('key', $direction)->orderBy('_id', $direction)->limit(self::PAGE_SIZE + 1)->get();
        $more = $rows->count() > self::PAGE_SIZE;
        $rows = $rows->take(self::PAGE_SIZE);

        if ($before !== null) {
            $rows = $rows->reverse()->values();
        }

        $hasNext = $before !== null || $more;
        $hasPrevious = $after !== null || ($before !== null && $more);

        return [
            $rows,
            $hasNext && $rows->isNotEmpty() ? $rows->last()->cursor() : null,
            $hasPrevious && $rows->isNotEmpty() ? $rows->first()->cursor() : null,
        ];
    }

    /**
     * One page of search results, best match first: text score descending, then ID ascending, so ties keep one
     * order across pages. Cursors carry the score and ID and are bound to the filters; one from other filters
     * starts again at the first page.
     *
     * @param  Builder<TranslationKey>  $query  already narrowed by the filters and the $text search
     * @param  list<string|null>  $filters
     * @return array{0: Collection<int, TranslationKey>, 1: string|null, 2: string|null}
     */
    private function rankedPage(Request $request, Builder $query, array $filters): array
    {
        $binding = hash('xxh128', (string) json_encode($filters));
        $after = TranslationKey::decodeSearchCursor($request->query('after'), $binding);
        $before = $after === null ? TranslationKey::decodeSearchCursor($request->query('before'), $binding) : null;
        $cursor = $after ?? $before;
        $direction = $before !== null ? 1 : -1;

        // applyScopes: the raw pipeline would otherwise skip the model's main-branch scope.
        /** @var MongoQuery $base */
        $base = $query->applyScopes()->getQuery();
        $pipeline = [
            ['$match' => $base->toMql()['find'][0]],
            ['$project' => ['score' => ['$meta' => 'textScore']]],
        ];

        if ($cursor !== null) {
            [$score, $id] = $cursor;
            $pipeline[] = ['$match' => ['$or' => [
                ['score' => [$before !== null ? '$gt' : '$lt' => $score]],
                ['score' => $score, '_id' => [$before !== null ? '$lt' : '$gt' => new ObjectId($id)]],
            ]]];
        }

        $pipeline[] = ['$sort' => ['score' => $direction, '_id' => -$direction]];
        $pipeline[] = ['$limit' => self::PAGE_SIZE + 1];

        $hits = collect(TranslationKey::raw(fn ($collection) => $collection->aggregate($pipeline, ['typeMap' => ['root' => 'array']]))->toArray())
            ->map(fn (array $hit) => ['id' => (string) $hit['id'], 'score' => (float) $hit['score']]);
        $more = $hits->count() > self::PAGE_SIZE;
        $hits = $hits->take(self::PAGE_SIZE);

        if ($before !== null) {
            $hits = $hits->reverse()->values();
        }

        $models = TranslationKey::anyBranch()->whereIn('_id', $hits->pluck('id')->all())->get()->keyBy(fn (TranslationKey $key) => (string) $key->id);
        // A key deleted between the two reads is left out.
        $hits = $hits->filter(fn (array $hit) => $models->has($hit['id']))->values();
        $rows = $hits->map(fn (array $hit) => $models[$hit['id']]);

        $hasNext = $before !== null || $more;
        $hasPrevious = $after !== null || ($before !== null && $more);
        $cursorOf = fn (?array $hit) => $hit === null ? null : TranslationKey::searchCursor($hit['score'], $hit['id'], $binding);

        return [
            $rows,
            $hasNext ? $cursorOf($hits->last()) : null,
            $hasPrevious ? $cursorOf($hits->first()) : null,
        ];
    }

    private function project(string $teamSlug, string $slug): Project
    {
        return Team::where('slug', $teamSlug)->firstOrFail()->projects()->where('slug', $slug)->firstOrFail();
    }

    /** A key by ID, on any branch: the editor works on the branch it shows, and IDs are unique across branches. */
    private function key(Project $project, string $id): TranslationKey
    {
        return TranslationKey::anyBranch()->where('project_id', $project->id)->where('_id', $id)->firstOrFail();
    }

    /** The editor's branch from the `branch` query or body field: null (main) when absent, "main" or not a branch name. */
    private function branch(Request $request): ?string
    {
        $branch = $request->input('branch');

        return is_string($branch) && preg_match(TranslationKey::BRANCH_PATTERN, $branch) ? TranslationKey::branchName($branch) : null;
    }
}
