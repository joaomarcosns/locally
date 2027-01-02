<?php

namespace App\Audit;

use App\Jobs\DeliverWebhook;
use App\Models\AuditEvent;
use App\Models\Webhook;
use Illuminate\Support\Facades\App;

/**
 * Writes audit events. Only Actions call it, inside the same transaction as their change.
 */
class AuditRecorder
{
    public const SCHEMA_VERSION = 1;

    /**
     * @param  array{type: string, id: string, label: string, locale?: string, branch?: string}  $subject
     * @param  array<string, array{before: mixed, after: mixed}>  $changes
     */
    public function record(
        string $action,
        Actor $actor,
        array $subject,
        array $changes = [],
        ?string $teamId = null,
        ?string $projectId = null,
        ?int $subjectVersion = null,
    ): AuditEvent {
        $event = AuditEvent::create([
            'occurred_at' => now(),
            'action' => $action,
            'actor' => $actor->toArray(),
            'team_id' => $teamId,
            'project_id' => $projectId,
            'subject' => $subject,
            'changes' => $changes,
            'subject_version' => $subjectVersion,
            'context' => $this->context(),
            'schema_version' => self::SCHEMA_VERSION,
        ]);

        // Work on a branch is unpublished: webhooks hear about it once it reaches main.
        if ($projectId !== null && ! isset($subject['branch'])) {
            $this->notifyWebhooks($event);
        }

        return $event;
    }

    /**
     * Queue a delivery to each of the project's webhooks that wants this event, once the transaction commits
     * (a rolled-back change is never announced). The payload leaves out request context (IP, user agent).
     */
    private function notifyWebhooks(AuditEvent $event): void
    {
        $payload = [
            'id' => $event->id,
            'action' => $event->action,
            'occurred_at' => $event->occurred_at->toIso8601ZuluString(),
            'project_id' => $event->project_id,
            'actor' => ['type' => $event->actor['type'], 'display' => $event->actor['display']],
            'subject' => $event->subject,
            'changes' => (object) $event->changes,
        ];

        foreach (Webhook::where('project_id', $event->project_id)->get() as $webhook) {
            if ($webhook->wants($event->action)) {
                DeliverWebhook::dispatch($webhook->id, $payload)->afterCommit();
            }
        }
    }

    /**
     * Only fields whose value changed, as {before, after} pairs.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array<string, array{before: mixed, after: mixed}>
     */
    public static function diff(array $before, array $after): array
    {
        $changes = [];

        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $field) {
            if (($before[$field] ?? null) !== ($after[$field] ?? null)) {
                $changes[$field] = ['before' => $before[$field] ?? null, 'after' => $after[$field] ?? null];
            }
        }

        return $changes;
    }

    /**
     * Request details for tying the event to logs. Not business input, so reading the request here is allowed.
     *
     * @return array<string, ?string>
     */
    private function context(): array
    {
        if (App::runningInConsole() && ! App::runningUnitTests()) {
            return ['channel' => 'system'];
        }

        $request = request();

        return [
            'channel' => $request->is('api/*') ? 'api' : 'web',
            'request_id' => $request->header('X-Request-Id'),
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ];
    }
}
