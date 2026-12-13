<?php

namespace App\Audit;

use App\Models\AuditEvent;
use Illuminate\Support\Facades\App;

/**
 * Writes audit events. Only Actions call it, inside the same transaction as their change.
 */
class AuditRecorder
{
    public const SCHEMA_VERSION = 1;

    /**
     * @param  array{type: string, id: string, label: string, locale?: string}  $subject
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
        return AuditEvent::create([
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
