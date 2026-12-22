<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Support\Carbon;
use MongoDB\Laravel\Eloquent\Model;

/**
 * A named, frozen copy of a project's delivered translations (approved texts, base text as fallback), one file per
 * language in release_files. The delivery link serves it with ?release=name. See docs/architecture/data-model.md#releases.
 *
 * @property string $id
 * @property string $project_id
 * @property string $name such as v2.3 or 2026-12-launch
 * @property list<string> $locales
 * @property int $keys
 * @property string $created_by user name, kept as it was
 * @property Carbon|null $created_at
 */
#[Fillable(['project_id', 'name', 'locales', 'keys', 'created_by'])]
class Release extends Model
{
    public const NAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,39}$/';

    /** shortcut: a fixed cap per project; make it a setting if teams keep more versions live. */
    public const MAX_PER_PROJECT = 50;
}
