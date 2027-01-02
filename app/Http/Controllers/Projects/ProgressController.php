<?php

namespace App\Http\Controllers\Projects;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProjectResource;
use App\Models\Team;
use App\Support\ProjectProgress;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The read-only progress dashboard: weekly totals per language rebuilt from the audit log (audit.md#progress-over-time).
 */
class ProgressController extends Controller
{
    /** The longest period one request may replay into weeks. */
    public const MAX_WEEKS = 104;

    public function __invoke(Request $request, string $currentTeam, string $project): Response
    {
        $project = Team::where('slug', $currentTeam)->firstOrFail()->projects()->where('slug', $project)->firstOrFail();
        Gate::authorize('view', $project);

        $valid = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'until' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $until = isset($valid['until']) ? CarbonImmutable::parse($valid['until'], 'UTC') : CarbonImmutable::now('UTC');
        $from = isset($valid['from']) ? CarbonImmutable::parse($valid['from'], 'UTC') : $until->subWeeks(11);

        if ($from > $until) {
            throw ValidationException::withMessages(['from' => __('The start date must be on or before the end date.')]);
        }

        if ($from->startOfWeek(CarbonImmutable::MONDAY)->diffInWeeks($until->startOfWeek(CarbonImmutable::MONDAY)) >= self::MAX_WEEKS) {
            throw ValidationException::withMessages(['from' => __('Choose a period of at most :weeks weeks.', ['weeks' => self::MAX_WEEKS])]);
        }

        return Inertia::render('projects/progress', [
            'project' => (new ProjectResource($project))->resolve(),
            'history' => ProjectProgress::history($project, $from, $until),
        ]);
    }
}
