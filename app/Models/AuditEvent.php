<?php

namespace App\Models;

use Illuminate\Support\Carbon;
use LogicException;
use MongoDB\Laravel\Eloquent\Model;

/**
 * One insert-only entry in the audit log. See docs/architecture/audit.md.
 *
 * @property string $id
 * @property Carbon $occurred_at
 * @property string $action
 * @property array{type: string, id: ?string, display: string} $actor
 * @property ?string $team_id
 * @property ?string $project_id
 * @property array{type: string, id: string, label: string, locale?: string, branch?: string} $subject
 * @property array<string, array{before: mixed, after: mixed}> $changes
 * @property ?int $subject_version
 * @property array<string, ?string> $context
 * @property int $schema_version
 */
class AuditEvent extends Model
{
    protected $table = 'audit_events';

    public $timestamps = false;

    /** Project events that change which keys exist, which languages count, or a translation's state (ProjectProgress::history). */
    public const PROGRESS_ACTIONS = [
        'project.created',
        'project.updated',
        'project.locale_added',
        'project.locale_removed',
        'key.created',
        'key.deleted',
        'key.restored',
        'translation.updated',
        'translation.state_changed',
    ];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'subject_version' => 'integer',
            'schema_version' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Audit events cannot be changed.'));
        static::deleting(fn () => throw new LogicException('Audit events cannot be deleted.'));
    }
}
