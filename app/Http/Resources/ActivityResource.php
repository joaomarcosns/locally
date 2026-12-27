<?php

namespace App\Http\Resources;

use App\Models\AuditEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One audit event as the activity feed shows it: no request context (IP address, user agent).
 *
 * @mixin AuditEvent
 */
class ActivityResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'occurred_at' => $this->occurred_at->toIso8601String(),
            'action' => $this->action,
            'project_id' => $this->project_id,
            'actor' => ['type' => $this->actor['type'], 'display' => $this->actor['display']],
            'subject' => ['type' => $this->subject['type'], 'label' => $this->subject['label'], 'locale' => $this->subject['locale'] ?? null],
            'changes' => (object) $this->changes,
            'channel' => $this->context['channel'] ?? null,
        ];
    }
}
