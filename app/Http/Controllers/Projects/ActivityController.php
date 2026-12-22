<?php

namespace App\Http\Controllers\Projects;

use App\Http\Controllers\Controller;
use App\Http\Resources\ActivityResource;
use App\Http\Resources\ProjectResource;
use App\Models\AuditEvent;
use App\Models\Project;
use App\Models\Team;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The project activity feed: its audit events, newest first, with filters (audit.md#reading-the-log).
 */
class ActivityController extends Controller
{
    /** Actions recorded with a project, in the order the filter lists them. */
    public const ACTIONS = [
        'translation.updated',
        'translation.state_changed',
        'key.created',
        'key.updated',
        'key.deleted',
        'key.restored',
        'key.screenshot_added',
        'key.screenshot_removed',
        'key.comment_added',
        'key.comment_removed',
        'import.completed',
        'project.created',
        'release.created',
        'release.deleted',
        'project.updated',
        'project.locale_added',
        'project.locale_removed',
        'project.locale_access_changed',
        'project.delivery_changed',
        'translation.ai_batch_completed',
        'glossary.term_added',
        'glossary.term_updated',
        'glossary.term_removed',
        'api_token.created',
        'api_token.revoked',
        'webhook.created',
        'webhook.deleted',
    ];

    public function index(Request $request, string $currentTeam, string $project): Response
    {
        $project = Team::where('slug', $currentTeam)->firstOrFail()->projects()->where('slug', $project)->firstOrFail();
        Gate::authorize('view', $project);

        $filters = $request->validate([
            'action' => ['nullable', 'string'],
            'locale' => ['nullable', 'string'],
            'actor' => ['nullable', 'string'],
            'since' => ['nullable', 'date_format:Y-m-d'],
            'until' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $query = AuditEvent::where('project_id', $project->id);

        if (in_array($filters['action'] ?? null, self::ACTIONS, true)) {
            $query->where('action', $filters['action']);
        }

        if (in_array($filters['locale'] ?? null, $project->locales, true)) {
            $query->where('subject.locale', $filters['locale']);
        }

        if (isset($filters['actor'])) {
            $query->where('actor.display', $filters['actor']);
        }

        if (isset($filters['since'])) {
            $query->where('occurred_at', '>=', Carbon::parse($filters['since'])->startOfDay());
        }

        if (isset($filters['until'])) {
            $query->where('occurred_at', '<', Carbon::parse($filters['until'])->addDay()->startOfDay());
        }

        // shortcut: offset pagination like the editor; switch to cursors if a feed grows past ~100k events.
        $events = $query->orderByDesc('occurred_at')->paginate(50)->withQueryString();

        return Inertia::render('projects/activity', [
            'project' => (new ProjectResource($project))->resolve(),
            'events' => $events->through(fn (AuditEvent $event) => (new ActivityResource($event))->resolve()),
            'filters' => [
                'action' => $filters['action'] ?? null,
                'locale' => $filters['locale'] ?? null,
                'actor' => $filters['actor'] ?? null,
                'since' => $filters['since'] ?? null,
                'until' => $filters['until'] ?? null,
            ],
            'actions' => self::ACTIONS,
            'actors' => $this->actors($project),
            'canRestoreKeys' => $request->user()->can('update', $project),
        ]);
    }

    /**
     * Names of everyone and every token that changed something here, for the filter.
     *
     * @return list<string>
     */
    private function actors(Project $project): array
    {
        $names = AuditEvent::raw(fn ($collection) => $collection->distinct('actor.display', ['project_id' => $project->id]));
        $names = array_values(array_filter((array) $names, 'is_string'));
        sort($names, SORT_NATURAL | SORT_FLAG_CASE);

        return $names;
    }
}
