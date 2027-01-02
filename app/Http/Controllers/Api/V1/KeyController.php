<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Translations\CreateKey;
use App\Actions\Translations\DeleteKey;
use App\Actions\Translations\MarkReviewed;
use App\Actions\Translations\RestoreKey;
use App\Actions\Translations\SaveTranslation;
use App\Actions\Translations\UpdateKey;
use App\Exceptions\VersionConflict;
use App\Http\ProblemDetails;
use App\Http\Resources\Api\V1\KeyResource;
use App\Models\AuditEvent;
use App\Models\TranslationKey;
use App\Rules\IcuMessageRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use MongoDB\BSON\Regex;
use MongoDB\BSON\UTCDateTime;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Every key endpoint takes an optional `branch` (query or body field): the keys of that branch only, apart from
 * main. Without it, or with `main`, the endpoints work on main as before. A key on another branch is not found.
 */
class KeyController extends ApiController
{
    /**
     * List keys.
     *
     * Scope: `translations:read`. Cursor-paginated: pass `next_cursor` back as `cursor`. Lists main, or the
     * keys added on `branch`.
     */
    public function index(Request $request, string $project): JsonResponse
    {
        $project = $this->project($request);
        $filters = $request->validate([
            'namespace' => ['nullable', 'string', 'max:64'],
            'tag' => ['nullable'],
            'tag.*' => ['string'],
            'missing' => ['nullable', 'string'],
            'state' => ['nullable', 'string', 'regex:/^[A-Za-z0-9-]+:(draft|reviewed|approved|outdated)$/'],
            'updated_since' => ['nullable', 'date'],
            'q' => ['nullable', 'string', 'max:200'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:500'],
            'cursor' => ['nullable', 'string'],
        ]);

        $query = TranslationKey::onBranch($this->branch($request))->where('project_id', $project->id);

        if (isset($filters['namespace'])) {
            $query->where('namespace', $filters['namespace']);
        }

        // Repeat ?tag[]= for keys that have every tag.
        foreach ((array) ($filters['tag'] ?? []) as $tag) {
            $query->where('tags', (string) $tag);
        }

        if (isset($filters['missing']) && in_array($filters['missing'], $project->locales, true)) {
            $query->whereNull("translations.{$filters['missing']}");
        }

        if (isset($filters['state'])) {
            [$locale, $state] = explode(':', $filters['state']);
            $query->where("translations.$locale.state", $state);
        }

        if (isset($filters['updated_since'])) {
            $query->where('updated_at', '>', new UTCDateTime(now()->parse($filters['updated_since'])));
        }

        if (isset($filters['q'])) {
            // shortcut: unindexed regex scan, like the editor's search; add the planned text index for large projects.
            $pattern = new Regex(preg_quote($filters['q']), 'i');
            $query->where(function ($where) use ($pattern, $project) {
                $where->where('key', 'regex', $pattern)->orWhere('description', 'regex', $pattern);

                foreach ($project->locales as $locale) {
                    $where->orWhere("translations.$locale.value", 'regex', $pattern);
                }
            });
        }

        [$keys, $next] = $this->page($request, $query);

        return response()->json([
            'data' => KeyResource::collection($keys)->resolve(),
            'next_cursor' => $next,
        ]);
    }

    /**
     * Get one key.
     *
     * Scope: `translations:read`. The key is `namespace:key`, URL-encoded.
     */
    public function show(Request $request, string $project, string $key): KeyResource
    {
        return new KeyResource($this->key($this->project($request), $key, $this->branch($request)));
    }

    /**
     * Create a key.
     *
     * Scope: `translations:write`. Returns `409` when the key already exists on that branch (main by default);
     * update its translations instead. The same key can exist on main and on each branch.
     * The base-language text is saved approved; other languages are saved as drafts for review.
     */
    public function store(Request $request, string $project, CreateKey $createKey): JsonResponse
    {
        $project = $this->project($request);
        $data = $request->validate([
            'namespace' => ['nullable', 'string', 'max:64', 'regex:'.TranslationKey::NAMESPACE_PATTERN],
            'key' => ['required', 'string', 'max:200', 'regex:'.TranslationKey::KEY_PATTERN],
            'description' => ['nullable', 'string', 'max:1000'],
            'max_length' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'tags' => ['nullable', 'array', 'max:'.TranslationKey::MAX_TAGS],
            'tags.*' => ['string', 'regex:'.TranslationKey::TAG_PATTERN],
            'translations' => ['nullable', 'array'],
            'translations.*' => ['nullable', 'string', 'max:10000', new IcuMessageRule],
        ]);
        $namespace = $data['namespace'] ?? TranslationKey::DEFAULT_NAMESPACE;
        $branch = $this->branch($request);
        $translations = array_filter($data['translations'] ?? [], fn ($value) => $value !== null && $value !== '');

        if ($unknown = array_diff(array_keys($translations), $project->locales)) {
            throw ValidationException::withMessages(['translations' => 'Not project languages: '.implode(', ', $unknown).'.']);
        }

        $id = $namespace.':'.$data['key'];

        if (TranslationKey::onBranch($branch)->where('project_id', $project->id)->where('namespace', $namespace)->where('key', $data['key'])->exists()) {
            return ProblemDetails::response(409, "Key {$id} already exists. Update its translations instead.", type: 'key-exists', title: 'The key already exists');
        }

        try {
            $key = $createKey->handle(
                $project,
                $namespace,
                $data['key'],
                $data['description'] ?? null,
                $translations[$project->base_locale] ?? null,
                $this->actor($request),
                array_diff_key($translations, [$project->base_locale => true]),
                $data['max_length'] ?? null,
                $data['tags'] ?? [],
                $branch,
            );
        } catch (InvalidArgumentException) {
            // Someone created it between the check and the write.
            return ProblemDetails::response(409, "Key {$id} already exists. Update its translations instead.", type: 'key-exists', title: 'The key already exists');
        }

        return (new KeyResource($key))->response()->setStatusCode(201);
    }

    /**
     * Update a key's metadata.
     *
     * Scope: `translations:write`. Changes `description`, `max_length`, `length_limits`, and `tags`; a field you
     * leave out keeps its value, and `null` clears it. `length_limits` (`ios`, `android`, `web`) replaces every
     * platform limit; a platform without one uses `max_length`. `expected_version` is the key's top-level `version` you last read.
     * Returns the key, or `409` with the current key when someone changed it first.
     */
    public function update(Request $request, string $project, string $key, UpdateKey $updateKey): JsonResponse|KeyResource
    {
        $project = $this->project($request);
        $translationKey = $this->key($project, $key, $this->branch($request));
        $data = $request->validate([
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'max_length' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:10000'],
            'length_limits' => ['sometimes', 'nullable', 'array:'.implode(',', TranslationKey::PLATFORMS)],
            'length_limits.*' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'tags' => ['sometimes', 'nullable', 'array', 'max:'.TranslationKey::MAX_TAGS],
            'tags.*' => ['string', 'regex:'.TranslationKey::TAG_PATTERN],
            'expected_version' => ['required', 'integer', 'min:1'],
        ]);

        try {
            return new KeyResource($updateKey->handle(
                $project,
                $translationKey,
                array_key_exists('description', $data) ? $data['description'] : $translationKey->description,
                array_key_exists('max_length', $data) ? $data['max_length'] : $translationKey->max_length,
                array_key_exists('tags', $data) ? ($data['tags'] ?? []) : ($translationKey->tags ?? []),
                $data['expected_version'],
                $this->actor($request),
                array_key_exists('length_limits', $data) ? ($data['length_limits'] ?? []) : null,
            ));
        } catch (VersionConflict $conflict) {
            /** @var TranslationKey $current */
            $current = $conflict->current;

            return ProblemDetails::response(
                409,
                "Key {$current->label()} is at version {$current->version}; you sent expected_version {$data['expected_version']}.",
                type: 'version-conflict',
                title: 'The key changed since you read it',
                extra: ['current' => (new KeyResource($current))->resolve()],
            );
        }
    }

    /**
     * Update a translation.
     *
     * Scope: `translations:write`. `expected_version` is this locale's translation `version` you last read, or
     * `null` when the translation was missing. Returns `409` with the current key when someone changed it
     * first: re-read, decide, and retry. The text becomes a draft; a base-language change marks approved
     * translations as outdated.
     */
    public function updateTranslation(Request $request, string $project, string $key, string $locale, SaveTranslation $saveTranslation): JsonResponse|KeyResource
    {
        $project = $this->project($request);
        $translationKey = $this->key($project, $key, $this->branch($request));
        $data = $request->validate([
            'value' => ['required', 'string', 'max:10000'],
            'expected_version' => ['present', 'nullable', 'integer', 'min:1'],
        ]);

        try {
            return new KeyResource($saveTranslation->handle(
                $project,
                $translationKey,
                $locale,
                $data['value'],
                $data['expected_version'],
                $this->actor($request),
            ));
        } catch (VersionConflict $conflict) {
            /** @var TranslationKey $current */
            $current = $conflict->current;
            $version = $current->translation($locale)['version'] ?? null;

            return ProblemDetails::response(
                409,
                "Translation {$current->label()} in {$locale} is at version ".($version ?? 'none (missing)')
                    .'; you sent expected_version '.($data['expected_version'] ?? 'null').'.',
                type: 'version-conflict',
                title: 'The key changed since you read it',
                extra: ['current' => (new KeyResource($current))->resolve()],
            );
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                str_contains($exception->getMessage(), 'locale') ? 'locale' : 'value' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Change a translation's state.
     *
     * Scope: `translations:write`. Only `reviewed`, and only from `draft`: tokens never approve, so a pipeline
     * cannot bypass review. `expected_version` is the translation's current `version`. Returns the key, or
     * `409` with the current key when the translation changed or is not a draft.
     */
    public function updateState(Request $request, string $project, string $key, string $locale, MarkReviewed $markReviewed): JsonResponse|KeyResource
    {
        $project = $this->project($request);
        $translationKey = $this->key($project, $key, $this->branch($request));
        $data = $request->validate([
            'state' => ['required', 'in:reviewed'],
            'expected_version' => ['required', 'integer', 'min:1'],
        ], ['state.in' => 'API tokens can only set "reviewed". Approving is done by people in Locally.']);

        try {
            return new KeyResource($markReviewed->handle($project, $translationKey, $locale, $data['expected_version'], $this->actor($request)));
        } catch (VersionConflict $conflict) {
            /** @var TranslationKey $current */
            $current = $conflict->current;
            $translation = $current->translation($locale);

            return ProblemDetails::response(
                409,
                "Translation {$current->label()} in {$locale} is ".($translation ? "{$translation['state']} at version {$translation['version']}" : 'missing')
                    ."; only a draft at expected_version {$data['expected_version']} can be marked reviewed.",
                type: 'version-conflict',
                title: 'The key changed since you read it',
                extra: ['current' => (new KeyResource($current))->resolve()],
            );
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['locale' => $exception->getMessage()]);
        }
    }

    /**
     * Delete a key.
     *
     * Scope: `keys:delete`. Removes the key and its translations from exports and the editor. The `key.deleted`
     * audit event keeps its content, so `POST …/restore` can bring it back. Returns `204`.
     */
    public function destroy(Request $request, string $project, string $key, DeleteKey $deleteKey): Response
    {
        $project = $this->project($request);
        $deleteKey->handle($project, $this->key($project, $key, $this->branch($request)), $this->actor($request));

        return response()->noContent();
    }

    /**
     * Restore a deleted key.
     *
     * Scope: `keys:delete`. Recreates the key from its latest deletion, with the same id, description, tags,
     * and texts (texts in languages the project no longer has are left out). Returns `201` with the key,
     * `404` if the key was never deleted, or `409` if a key with that name exists again.
     */
    public function restore(Request $request, string $project, string $key, RestoreKey $restoreKey): JsonResponse
    {
        $project = $this->project($request);
        $deletion = AuditEvent::where('project_id', $project->id)
            ->where('action', 'key.deleted')
            ->where('subject.label', $key)
            ->where('subject.branch', $this->branch($request))
            ->orderByDesc('occurred_at')
            ->first() ?? throw new NotFoundHttpException("No deleted key {$key}.");

        try {
            $restored = $restoreKey->handle($project, $deletion, $this->actor($request));
        } catch (InvalidArgumentException) {
            return ProblemDetails::response(409, "Key {$key} exists again. Delete it first to restore the old one.", type: 'key-exists', title: 'The key already exists');
        }

        return (new KeyResource($restored))->response()->setStatusCode(201);
    }
}
