<?php

namespace App\Support;

use App\Models\Project;
use App\Models\TranslationKey;
use Illuminate\Support\Collection;

/**
 * How far each language of a project is: keys per review state, counted in MongoDB.
 */
final class ProjectProgress
{
    private const STATES = ['approved', 'reviewed', 'draft', 'outdated'];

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
            ['$match' => ['project_id' => $project->id]],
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
