<?php

namespace App\Http\Controllers\Translations;

use App\Actions\Translations\ApproveTranslation;
use App\Audit\Actor;
use App\Exceptions\VersionConflict;
use App\Http\Controllers\Controller;
use App\Http\Requests\Translations\ApproveTranslationRequest;
use App\Http\Requests\Translations\ReviewSelectedRequest;
use App\Http\Resources\ProjectResource;
use App\Http\Resources\TranslationKeyResource;
use App\Models\Project;
use App\Models\Team;
use App\Models\TranslationKey;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * The review queue: draft, reviewed, and outdated translations waiting for an owner or admin, one language at a time.
 */
class ReviewController extends Controller
{
    public function index(Request $request, string $currentTeam, string $project): Response
    {
        $project = $this->project($currentTeam, $project);
        Gate::authorize('view', $project);

        $targets = array_values(array_diff($project->locales, [$project->base_locale]));
        $pending = fn (string $locale) => TranslationKey::where('project_id', $project->id)
            ->whereIn("translations.$locale.state", ApproveTranslation::PENDING)
            // Sent back for correction: waits for its translator, not the reviewer.
            ->whereNull("translations.$locale.returned_at");
        $counts = array_combine($targets, array_map(fn ($locale) => $pending($locale)->count(), $targets));

        // Default to the language with the most waiting, so the queue opens on work.
        $requested = $request->query('locale');
        $locale = in_array($requested, $targets, true)
            ? $requested
            : (array_search(max($counts ?: [0]), $counts, true) ?: ($targets[0] ?? $project->base_locale));

        // Oldest first: the translation that has waited longest is reviewed first. With no target language
        // the locale is the base one, which is never pending, so the queue is empty.
        $keys = $pending($locale)->orderBy("translations.$locale.updated_at")->paginate(25)->withQueryString();

        $translators = User::whereIn('_id', $keys->getCollection()
            ->map(fn (TranslationKey $key) => $key->translation($locale)['updated_by'] ?? null)
            ->filter()->unique()->values()->all())
            ->pluck('name', 'id');

        return Inertia::render('projects/review', [
            'project' => (new ProjectResource($project))->resolve(),
            // Not "locale": that shared prop is the interface language.
            'targetLocale' => $locale,
            'counts' => (object) $counts,
            'keys' => $keys->through(fn (TranslationKey $key) => [
                ...(new TranslationKeyResource($key, $project->base_locale, $locale))->resolve(),
                'translated_by' => $translators[$key->translation($locale)['updated_by'] ?? ''] ?? null,
            ]),
            'canReview' => $request->user()->can('review', $project),
        ]);
    }

    public function approve(ApproveTranslationRequest $request, string $currentTeam, string $project, string $key, string $locale, ApproveTranslation $approve): RedirectResponse
    {
        $project = $this->project($currentTeam, $project);
        Gate::authorize('review', $project);
        $translationKey = TranslationKey::where('project_id', $project->id)->where('_id', $key)->firstOrFail();

        try {
            $approve->handle(
                $project,
                $translationKey,
                $locale,
                (int) $request->validated('version'),
                $request->validated('value'),
                Actor::user($request->user()),
            );
        } catch (VersionConflict) {
            throw ValidationException::withMessages([
                'version' => __('This translation changed since you opened the queue. Check the new text before approving.'),
            ]);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['value' => $exception->getMessage()]);
        }

        return back();
    }

    /**
     * Approve or return the selected rows. Each row gets its own result; the page keeps the rows that failed
     * selected so the reviewer can retry them.
     */
    public function reviewSelected(ReviewSelectedRequest $request, string $currentTeam, string $project, ApproveTranslation $approve): RedirectResponse
    {
        $project = $this->project($currentTeam, $project);
        Gate::authorize('review', $project);

        /** @var list<array{key: string, locale: string, version: int}> $rows */
        $rows = array_map(fn (array $row) => [...$row, 'version' => (int) $row['version']], $request->validated('rows'));

        $results = $approve->handleMany(
            $project,
            $rows,
            $request->validated('decision') === 'approve',
            Actor::user($request->user()),
        );

        Inertia::flash('reviewResults', $results);

        return back();
    }

    private function project(string $teamSlug, string $slug): Project
    {
        return Team::where('slug', $teamSlug)->firstOrFail()->projects()->where('slug', $slug)->firstOrFail();
    }
}
