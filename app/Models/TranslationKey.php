<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Laravel\Eloquent\Model;

/**
 * One key in one project, with its translations embedded per locale.
 * See docs/architecture/data-model.md#translation_keys.
 *
 * @property string $id
 * @property string $project_id
 * @property string $namespace
 * @property string $key
 * @property string|null $description
 * @property int|null $max_length
 * @property list<string>|null $tags
 * @property array<string, array{value: string, state: string, version: int, updated_by: string|null, updated_at?: UTCDateTime}> $translations
 * @property int $version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Project $project
 */
#[Fillable(['project_id', 'namespace', 'key', 'description', 'max_length', 'tags', 'translations', 'version'])]
class TranslationKey extends Model
{
    public const DEFAULT_NAMESPACE = 'common';

    public const NAMESPACE_PATTERN = '/^[a-z0-9_-]+$/';

    public const KEY_PATTERN = '/^[A-Za-z0-9_.-]+$/';

    public const TAG_PATTERN = '/^[a-z0-9_-]{1,32}$/';

    public const MAX_TAGS = 20;

    protected function casts(): array
    {
        return ['version' => 'integer', 'max_length' => 'integer'];
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** "checkout:button.pay", the identifier used in URLs, exports, and the audit log. */
    public function label(): string
    {
        return $this->namespace.':'.$this->key;
    }

    /**
     * @return array{value: string, state: string, version: int, updated_by: string|null}|null
     */
    public function translation(string $locale): ?array
    {
        return $this->translations[$locale] ?? null;
    }
}
