<?php

namespace App\Actions\Projects;

use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Exceptions\VersionConflict;
use App\Models\Project;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class SetFallbackLocales
{
    public function __construct(private AuditRecorder $audit) {}

    /**
     * Replace the project's fallback edges ("pt-PT" => "pt-BR"). A language without an edge falls back to the base
     * language, as before. Only the edges are stored; no translation is copied.
     *
     * @param  array<string, string|null>  $edges  a null or empty fallback removes the edge
     *
     * @throws InvalidArgumentException for an unknown language, the base language, a self-link or a cycle
     * @throws VersionConflict when the project changed first
     */
    public function handle(Project $project, array $edges, int $expectedVersion, Actor $actor): Project
    {
        $edges = array_filter($edges, fn (?string $to) => $to !== null && $to !== '');
        ksort($edges);

        foreach ($edges as $from => $to) {
            $from = (string) $from;

            if (! in_array($from, $project->locales, true) || ! in_array($to, $project->locales, true)) {
                throw new InvalidArgumentException('Pick languages of this project.');
            }

            if ($from === $project->base_locale) {
                throw new InvalidArgumentException('The base language has no fallback: it is the source.');
            }

            if ($from === $to) {
                throw new InvalidArgumentException('A language cannot fall back to itself.');
            }

            for ($seen = [$from], $next = $to; isset($edges[$next]); $next = $edges[$next]) {
                if (in_array($next, $seen, true)) {
                    throw new InvalidArgumentException('These fallbacks form a loop.');
                }

                $seen[] = $next;
            }
        }

        $before = $project->fallbackLocales();
        ksort($before);

        $project = DB::transaction(function () use ($project, $edges, $before, $expectedVersion, $actor) {
            $matched = Project::where('_id', $project->id)
                ->where('version', $expectedVersion)
                // An empty map is stored as an object, so the field keeps one shape.
                ->update(['settings.fallback_locales' => (object) $edges, 'version' => $expectedVersion + 1, 'updated_at' => now()]);

            if ($matched === 0) {
                throw new VersionConflict($project->fresh() ?? $project);
            }

            if ($changes = AuditRecorder::diff(['fallback_locales' => $before], ['fallback_locales' => $edges])) {
                $this->audit->record(
                    action: 'project.fallbacks_changed',
                    actor: $actor,
                    subject: ['type' => 'project', 'id' => $project->id, 'label' => $project->name],
                    changes: $changes,
                    teamId: $project->team_id,
                    projectId: $project->id,
                    subjectVersion: $expectedVersion + 1,
                );
            }

            return $project->fresh() ?? $project;
        });

        // Any language's delivered texts may change, not only the edited one: a chain passes through others.
        foreach ($project->locales as $locale) {
            Cache::forget("delivery:{$project->id}:{$locale}");
        }

        return $project;
    }
}
