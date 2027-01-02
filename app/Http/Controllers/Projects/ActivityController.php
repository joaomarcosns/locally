<?php

namespace App\Http\Controllers\Projects;

use App\Http\Controllers\Controller;
use App\Http\Resources\ActivityResource;
use App\Http\Resources\ProjectResource;
use App\Models\AuditEvent;
use App\Models\Team;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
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
        'key.merged',
        'branch.deleted',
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
        'project.fallbacks_changed',
        'translation.ai_batch_completed',
        'glossary.term_added',
        'glossary.term_updated',
        'glossary.term_removed',
        'api_token.created',
        'api_token.revoked',
        'webhook.created',
        'webhook.deleted',
        'github.connected',
        'github.disconnected',
        'github.revoked',
        'github.pull_request_opened',
        'github.pull_request_updated',
    ];

    /** Actions recorded with a team and no project, shown only in the team-wide feed. */
    public const TEAM_ACTIONS = [
        'invitation.created',
        'invitation.accepted',
        'invitation.cancelled',
        'member.role_changed',
        'member.removed',
        'team.updated',
        'team.deleted',
        'ai_provider.saved',
        'ai_provider.removed',
    ];

    public function index(Request $request, string $currentTeam, string $project): Response
    {
        $project = Team::where('slug', $currentTeam)->firstOrFail()->projects()->where('slug', $project)->firstOrFail();
        Gate::authorize('view', $project);

        $filters = $this->filters($request);
        $query = $this->filtered(AuditEvent::where('project_id', $project->id), $filters, self::ACTIONS, $project->locales);

        return Inertia::render('projects/activity', [
            'project' => (new ProjectResource($project))->resolve(),
            'events' => $this->page($query),
            'filters' => $filters,
            'actions' => self::ACTIONS,
            'actors' => $this->distinct('actor.display', ['project_id' => $project->id]),
            'canRestoreKeys' => $request->user()->can('update', $project),
        ]);
    }

    /**
     * The team-wide feed for owners and admins (the route requires the admin role): every event of the team,
     * including projectless team events and events of projects that no longer exist.
     */
    public function team(Request $request, string $currentTeam): Response
    {
        $team = Team::where('slug', $currentTeam)->firstOrFail();

        $filters = $this->filters($request, withProject: true);
        $locales = $this->distinct('subject.locale', ['team_id' => $team->id]);
        $query = $this->filtered(AuditEvent::where('team_id', $team->id), $filters, [...self::ACTIONS, ...self::TEAM_ACTIONS], $locales);

        // Scoped by team_id above, so a project ID from another team matches nothing.
        if (isset($filters['project'])) {
            $query->where('project_id', $filters['project']);
        }

        return Inertia::render('projects/activity', [
            'project' => null,
            'projects' => $this->projects($team),
            'events' => $this->page($query),
            'filters' => $filters,
            'actions' => [...self::ACTIONS, ...self::TEAM_ACTIONS],
            'actors' => $this->distinct('actor.display', ['team_id' => $team->id]),
            'locales' => $locales,
            'canRestoreKeys' => false,
        ]);
    }

    /**
     * Every filter, null when absent, so the page always gets the same keys.
     *
     * @return array<string, ?string>
     */
    private function filters(Request $request, bool $withProject = false): array
    {
        $rules = [
            'action' => ['nullable', 'string'],
            'locale' => ['nullable', 'string'],
            'actor' => ['nullable', 'string'],
            'since' => ['nullable', 'date_format:Y-m-d'],
            'until' => ['nullable', 'date_format:Y-m-d'],
        ];

        if ($withProject) {
            $rules['project'] = ['nullable', 'string'];
        }

        $valid = $request->validate($rules);

        return array_merge(array_fill_keys(array_keys($rules), null), $valid);
    }

    /**
     * @param  Builder<AuditEvent>  $query
     * @param  array<string, ?string>  $filters
     * @param  list<string>  $actions
     * @param  list<string>  $locales
     * @return Builder<AuditEvent>
     */
    private function filtered(Builder $query, array $filters, array $actions, array $locales): Builder
    {
        if (in_array($filters['action'], $actions, true)) {
            $query->where('action', $filters['action']);
        }

        if (in_array($filters['locale'], $locales, true)) {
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

        return $query;
    }

    /**
     * @param  Builder<AuditEvent>  $query
     * @return LengthAwarePaginator<int, array<array-key, mixed>>
     */
    private function page(Builder $query): LengthAwarePaginator
    {
        // shortcut: offset pagination like the editor; switch to cursors if a feed grows past ~100k events.
        return $query->orderByDesc('occurred_at')->orderByDesc('_id')->paginate(50)->withQueryString()
            ->through(fn (AuditEvent $event) => (new ActivityResource($event))->resolve());
    }

    /**
     * Distinct string values of a field, sorted, for a filter's options.
     *
     * @param  array<string, mixed>  $match
     * @return list<string>
     */
    private function distinct(string $field, array $match): array
    {
        $values = AuditEvent::raw(fn ($collection) => $collection->distinct($field, $match));
        $values = array_values(array_filter((array) $values, 'is_string'));
        sort($values, SORT_NATURAL | SORT_FLAG_CASE);

        return $values;
    }

    /**
     * Every project that has events in the team, current or removed, as {id, name}. A removed project keeps the
     * name its `project.created` event recorded.
     *
     * @return list<array{id: string, name: string}>
     */
    private function projects(Team $team): array
    {
        $ids = $this->distinct('project_id', ['team_id' => $team->id]);
        $names = $team->projects()->get(['name'])->pluck('name', 'id')->all();

        $removed = array_values(array_diff($ids, array_keys($names)));
        if ($removed !== []) {
            $names += AuditEvent::where('action', 'project.created')->where('team_id', $team->id)
                ->whereIn('project_id', $removed)->get()->pluck('subject.label', 'project_id')->all();
        }

        $projects = array_map(fn (string $id) => ['id' => $id, 'name' => $names[$id] ?? $id], array_values(array_unique([...array_keys($names), ...$ids])));
        usort($projects, fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));

        return $projects;
    }
}
