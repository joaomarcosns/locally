<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Support\Carbon;
use MongoDB\Laravel\Eloquent\Model;

/**
 * One translation-file import job and, once it ran, its summary. See docs/architecture/data-model.md#imports.
 *
 * @property string $id
 * @property string $project_id
 * @property string $locale
 * @property string $format
 * @property 'add_missing'|'overwrite' $mode
 * @property string|null $namespace
 * @property string|null $branch null on main; an import on a branch only reads and writes that branch's keys
 * @property string $file_name
 * @property string|null $path
 * @property 'queued'|'running'|'completed'|'failed' $status
 * @property array{created: int, updated: int, skipped: int, rejected: int}|null $counts
 * @property list<array{key: string, reason: string}> $rejected_rows
 * @property string|null $error
 * @property list<array{key: string, choice: 'file'|'current', version: int}>|null $resolutions sides chosen on the preview
 * @property array{type: string, id: ?string, display: string} $actor
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 */
#[Fillable(['project_id', 'branch', 'locale', 'format', 'mode', 'namespace', 'file_name', 'path', 'status', 'counts', 'rejected_rows', 'resolutions', 'error', 'actor', 'finished_at'])]
class Import extends Model
{
    public const MODES = ['add_missing', 'overwrite'];

    protected function casts(): array
    {
        return ['finished_at' => 'datetime'];
    }
}
