<?php

namespace App\Http\Resources\Api\V1;

use App\Models\AuditEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AuditEvent
 */
class AuditEventResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'occurred_at' => $this->occurred_at->toIso8601ZuluString(),
            'action' => $this->action,
            'actor' => $this->actor,
            'subject' => $this->subject,
            'changes' => (object) $this->changes,
            'subject_version' => $this->subject_version,
            // Not the IP address or user agent: a project token should not reveal where people work from.
            'context' => [
                'channel' => $this->context['channel'] ?? null,
                'request_id' => $this->context['request_id'] ?? null,
            ],
            'schema_version' => $this->schema_version,
        ];
    }
}
