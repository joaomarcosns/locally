<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Support\Carbon;
use MongoDB\Laravel\Eloquent\Model;

/**
 * One attempt to deliver an event to a webhook. An operational log like failed_jobs, not project data:
 * written by the delivery job, never audited, and removed after 30 days by a TTL index.
 *
 * @property string $id
 * @property string $webhook_id
 * @property string $event_id
 * @property string $action
 * @property int $attempt
 * @property bool $succeeded
 * @property int|null $response_status
 * @property string|null $error
 * @property int $duration_ms
 * @property Carbon $attempted_at
 */
#[Fillable(['webhook_id', 'event_id', 'action', 'attempt', 'succeeded', 'response_status', 'error', 'duration_ms', 'attempted_at'])]
class WebhookDelivery extends Model
{
    public const KEEP_DAYS = 30;

    public $timestamps = false;

    protected function casts(): array
    {
        return ['succeeded' => 'boolean', 'attempted_at' => 'datetime'];
    }
}
