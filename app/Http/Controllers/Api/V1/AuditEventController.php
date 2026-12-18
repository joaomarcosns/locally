<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\Api\V1\AuditEventResource;
use App\Models\AuditEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuditEventController extends ApiController
{
    /**
     * List the project's audit events.
     *
     * Scope: `audit:read`. Newest first, cursor-paginated.
     */
    public function index(Request $request, string $project): JsonResponse
    {
        $filters = $request->validate([
            'key' => ['nullable', 'string'],
            'actor' => ['nullable', 'string'],
            'action' => ['nullable', 'string'],
            'locale' => ['nullable', 'string'],
            'since' => ['nullable', 'date'],
            'until' => ['nullable', 'date'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:500'],
            'cursor' => ['nullable', 'string'],
        ]);

        $query = AuditEvent::where('project_id', $this->project($request)->id);

        foreach (['key' => 'subject.label', 'actor' => 'actor.id', 'action' => 'action', 'locale' => 'subject.locale'] as $filter => $field) {
            if (isset($filters[$filter])) {
                $query->where($field, $filters[$filter]);
            }
        }

        if (isset($filters['since'])) {
            $query->where('occurred_at', '>=', now()->parse($filters['since']));
        }

        if (isset($filters['until'])) {
            $query->where('occurred_at', '<', now()->parse($filters['until']));
        }

        [$events, $next] = $this->page($request, $query, newestFirst: true);

        return response()->json([
            'data' => AuditEventResource::collection($events)->resolve(),
            'next_cursor' => $next,
        ]);
    }
}
