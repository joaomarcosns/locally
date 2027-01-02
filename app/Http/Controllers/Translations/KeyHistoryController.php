<?php

namespace App\Http\Controllers\Translations;

use App\Http\Controllers\Controller;
use App\Http\Resources\ActivityResource;
use App\Models\AuditEvent;
use App\Models\Team;
use App\Models\TranslationKey;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * The history of one key for the editor's side panel, read from the audit log (audit.md#reading-the-log).
 */
class KeyHistoryController extends Controller
{
    private const LIMIT = 100;

    public function __invoke(string $currentTeam, string $project, string $key): JsonResponse
    {
        $project = Team::where('slug', $currentTeam)->firstOrFail()->projects()->where('slug', $project)->firstOrFail();
        Gate::authorize('view', $project);
        $key = TranslationKey::anyBranch()->where('project_id', $project->id)->where('_id', $key)->firstOrFail();

        // shortcut: the newest 100 events; a key edited more often than that needs a "load more" cursor.
        $events = AuditEvent::where('project_id', $project->id)
            ->where('subject.id', $key->id)
            ->orderByDesc('occurred_at')
            ->limit(self::LIMIT)
            ->get();

        return response()->json(['events' => ActivityResource::collection($events)->resolve()]);
    }
}
