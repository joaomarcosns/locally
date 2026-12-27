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
 * @property int|null $max_length legacy limit, used on a platform without its own
 * @property array<string, int>|null $length_limits limit by platform (ios, android, web)
 * @property list<string>|null $tags
 * @property array<string, array{value: string, state: string, version: int, updated_by: string|null, updated_at?: UTCDateTime}> $translations
 * @property int $version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Project $project
 */
#[Fillable(['project_id', 'namespace', 'key', 'description', 'max_length', 'length_limits', 'tags', 'translations', 'version'])]
class TranslationKey extends Model
{
    public const DEFAULT_NAMESPACE = 'common';

    public const NAMESPACE_PATTERN = '/^[a-z0-9_-]+$/';

    public const KEY_PATTERN = '/^[A-Za-z0-9_.-]+$/';

    public const TAG_PATTERN = '/^[a-z0-9_-]{1,32}$/';

    public const MAX_TAGS = 20;

    /** Platforms a key can carry its own length limit for. */
    public const PLATFORMS = ['ios', 'android', 'web'];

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
     * The limit that applies on each platform: its own, or the legacy max_length. Platforms without one are left out.
     *
     * @return array<string, int>
     */
    public function lengthLimits(): array
    {
        $own = (array) ($this->length_limits ?? []);
        $limits = [];

        foreach (self::PLATFORMS as $platform) {
            $limit = $own[$platform] ?? $this->max_length;

            if ($limit !== null) {
                $limits[$platform] = (int) $limit;
            }
        }

        return $limits;
    }

    /**
     * Platform limits as stored: known platforms in a fixed order, positive integers, null when none is set.
     *
     * @param  array<string, mixed>|null  $limits
     * @return array<string, int>|null
     */
    public static function normalizeLengthLimits(?array $limits): ?array
    {
        $normalized = [];

        foreach (self::PLATFORMS as $platform) {
            if (isset($limits[$platform]) && (int) $limits[$platform] > 0) {
                $normalized[$platform] = (int) $limits[$platform];
            }
        }

        return $normalized === [] ? null : $normalized;
    }

    /**
     * @return array{value: string, state: string, version: int, updated_by: string|null}|null
     */
    public function translation(string $locale): ?array
    {
        return $this->translations[$locale] ?? null;
    }
}
