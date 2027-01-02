<?php

namespace App\Support;

use App\Models\AuditEvent;
use App\Models\Project;
use App\Models\TranslationKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * How far each language of a project is: keys per review state, counted in MongoDB, and its history rebuilt from
 * the audit log (audit.md#progress-over-time).
 */
final class ProjectProgress
{
    private const STATES = ['approved', 'reviewed', 'draft', 'outdated'];

    /** Reasons the replayed history may not match what really happened, in the order the page lists them. */
    public const GAPS = ['missing_start', 'unknown_key', 'unknown_state', 'unknown_schema', 'totals_mismatch'];

    /**
     * Weekly translated and approved totals per current language, rebuilt by replaying the project's audit events.
     * Weeks run Monday 00:00 to Monday 00:00 UTC; `opening` is the state just before $from, each week's totals the
     * state at its end. Contributors are the actors of key and translation events inside the period. Reads only.
     *
     * @return array{
     *     time_zone: string,
     *     from: string,
     *     until: string,
     *     complete: bool,
     *     gaps: list<string>,
     *     locales: list<string>,
     *     opening: array<string, array{translated: int, approved: int}>,
     *     weeks: list<array{week: string, locales: array<string, array{translated: int, approved: int}>}>,
     *     contributors: array{count: int, top: list<array{name: string, type: string, events: int}>}
     * }
     */
    public static function history(Project $project, CarbonImmutable $from, CarbonImmutable $until): array
    {
        $from = $from->utc()->startOfWeek(CarbonImmutable::MONDAY);
        $end = $until->utc()->startOfWeek(CarbonImmutable::MONDAY)->addWeek();
        $boundaries = [];

        for ($week = $from; $week <= $end; $week = $week->addWeek()) {
            $boundaries[] = $week;
        }

        /** @var array<string, array<string, string>> $keys state per locale, per live key */
        $keys = [];
        /** @var array<string, bool> $active */
        $active = [];
        $base = null;
        $started = false;
        $found = [];
        $snapshots = [];
        $actors = [];
        $next = 0;

        $snapshot = function () use (&$keys, &$active, $project): array {
            $counts = [];

            foreach ($project->locales as $locale) {
                $translated = $approved = 0;

                if (isset($active[$locale])) {
                    foreach ($keys as $states) {
                        if (isset($states[$locale])) {
                            $translated++;
                            $approved += $states[$locale] === 'approved' ? 1 : 0;
                        }
                    }
                }

                $counts[$locale] = ['translated' => $translated, 'approved' => $approved];
            }

            return $counts;
        };

        // shortcut: replays the whole project log on every request; cache weekly snapshots if a project passes ~100k events.
        $events = AuditEvent::where('project_id', $project->id)
            ->whereIn('action', AuditEvent::PROGRESS_ACTIONS)
            ->whereNull('subject.branch')
            ->orderBy('occurred_at')->orderBy('_id')
            ->cursor();

        foreach ($events as $event) {
            while ($next < count($boundaries) && $event->occurred_at >= $boundaries[$next]) {
                $snapshots[] = $snapshot();
                $next++;
            }

            if ($event->schema_version !== 1) {
                $found['unknown_schema'] = true;

                continue;
            }

            $changes = $event->changes;
            $after = fn (string $field) => $changes[$field]['after'] ?? null;
            $id = $event->subject['id'];
            $locale = $event->subject['locale'] ?? '';

            if (! $started && $event->action !== 'project.created') {
                $found['missing_start'] = true;
            }

            switch ($event->action) {
                case 'project.created':
                    $started = true;
                    $base = $after('base_locale');
                    $active = array_fill_keys((array) $after('locales'), true);
                    break;
                case 'project.updated':
                    $base = $after('base_locale') ?? $base;
                    break;
                case 'project.locale_added':
                    $active[(string) $after('locale')] = true;
                    break;
                case 'project.locale_removed':
                    unset($active[(string) ($changes['locale']['before'] ?? '')]);
                    break;
                case 'key.created':
                    $keys[$id] = $after('base_value') !== null && $base !== null ? [$base => 'approved'] : [];
                    break;
                case 'key.deleted':
                    unset($keys[$id]);
                    break;
                case 'key.restored':
                    $keys[$id] = array_map(fn ($translation) => $translation['state'], (array) $after('translations'));
                    break;
                default: // translation.updated, translation.state_changed
                    $state = $after('state') ?? $keys[$id][$locale] ?? null;

                    if (! isset($keys[$id])) {
                        $found['unknown_key'] = true;
                    } elseif ($state === null) {
                        $found['unknown_state'] = true;
                    } else {
                        $keys[$id][$locale] = $state;
                    }
            }

            if (! str_starts_with($event->action, 'project.') && $event->occurred_at >= $from && $event->occurred_at < $end) {
                $actor = $event->actor;
                $who = $actor['type'].':'.($actor['id'] ?? $actor['display']);
                $actors[$who] ??= ['name' => (string) $actor['display'], 'type' => (string) $actor['type'], 'events' => 0];
                $actors[$who]['events']++;
            }
        }

        while ($next < count($boundaries)) {
            $snapshots[] = $snapshot();
            $next++;
        }

        // The full replay must land on today's counts; otherwise some change left no event the replay understands.
        $current = self::one($project)['locales'];
        $replayed = $snapshot();

        foreach ($project->locales as $locale) {
            $now = $current[$locale];
            if ($replayed[$locale] !== ['translated' => $now['approved'] + $now['reviewed'] + $now['draft'] + $now['outdated'], 'approved' => $now['approved']]) {
                $found['totals_mismatch'] = true;
            }
        }

        $top = array_values($actors);
        usort($top, fn ($a, $b) => [$b['events'], $a['name']] <=> [$a['events'], $b['name']]);
        $gaps = array_values(array_filter(self::GAPS, fn (string $gap) => isset($found[$gap])));

        return [
            'time_zone' => 'UTC',
            'from' => $from->toDateString(),
            'until' => $end->subDay()->toDateString(),
            'complete' => $gaps === [],
            'gaps' => $gaps,
            'locales' => $project->locales,
            'opening' => $snapshots[0],
            'weeks' => array_map(fn (int $i) => ['week' => $boundaries[$i]->toDateString(), 'locales' => $snapshots[$i + 1]], range(0, count($boundaries) - 2)),
            'contributors' => ['count' => count($actors), 'top' => array_slice($top, 0, 10)],
        ];
    }

    /**
     * @param  iterable<Project>  $projects
     * @return array<string, array{total: int, locales: array<string, array{approved: int, reviewed: int, draft: int, outdated: int, missing: int}>}>
     */
    public static function for(iterable $projects): array
    {
        return Collection::make($projects)->mapWithKeys(fn (Project $project) => [$project->id => self::one($project)])->all();
    }

    /**
     * @return array{total: int, locales: array<string, array{approved: int, reviewed: int, draft: int, outdated: int, missing: int}>}
     */
    private static function one(Project $project): array
    {
        $sums = ['total' => ['$sum' => 1]];

        // Field names cannot hold every locale tag safely, so counters are named by position.
        foreach ($project->locales as $i => $locale) {
            foreach (self::STATES as $state) {
                $sums["l{$i}_{$state}"] = ['$sum' => ['$cond' => [['$eq' => ['$translations.'.$locale.'.state', $state]], 1, 0]]];
            }
        }

        $row = TranslationKey::raw(fn ($collection) => $collection->aggregate([
            ['$match' => ['project_id' => $project->id, 'branch' => null]],
            ['$group' => ['_id' => null, ...$sums]],
        ])->toArray())[0] ?? null;

        $total = (int) ($row['total'] ?? 0);
        $locales = [];

        foreach ($project->locales as $i => $locale) {
            $counts = [];

            foreach (self::STATES as $state) {
                $counts[$state] = (int) ($row["l{$i}_{$state}"] ?? 0);
            }

            $locales[$locale] = [...$counts, 'missing' => $total - array_sum($counts)];
        }

        return ['total' => $total, 'locales' => $locales];
    }
}
