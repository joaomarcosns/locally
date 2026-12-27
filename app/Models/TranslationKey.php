<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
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

    /**
     * Namespaces used in a project, sorted, for the editor's namespace filter.
     *
     * @return list<string>
     */
    public static function namespacesIn(string $projectId): array
    {
        $namespaces = (array) self::raw(fn ($collection) => $collection->distinct('namespace', ['project_id' => $projectId]));
        sort($namespaces);

        return $namespaces;
    }

    /** Opaque editor cursor for this key: its namespace, key and ID, the editor's sort order. */
    public function cursor(): string
    {
        return rtrim(strtr(base64_encode((string) json_encode([$this->namespace, $this->key, (string) $this->id])), '+/', '-_'), '=');
    }

    /**
     * The namespace, key and ID in a cursor, or null when it is not one.
     *
     * @return array{0: string, 1: string, 2: string}|null
     */
    public static function decodeCursor(mixed $cursor): ?array
    {
        if (! is_string($cursor) || $cursor === '') {
            return null;
        }

        $decoded = json_decode((string) base64_decode(strtr($cursor, '-_', '+/'), true), true);

        if (! is_array($decoded) || ! array_is_list($decoded) || count($decoded) !== 3) {
            return null;
        }

        [$namespace, $key, $id] = $decoded;

        return is_string($namespace) && is_string($key) && is_string($id) ? [$namespace, $key, $id] : null;
    }

    /**
     * Narrow a query to the keys after (or before) a cursor in editor order: namespace, key, then ID.
     *
     * @param  Builder<self>  $query
     * @param  array{0: string, 1: string, 2: string}  $cursor
     * @return Builder<self>
     */
    public static function beyondCursor(Builder $query, array $cursor, bool $before = false): Builder
    {
        [$namespace, $key, $id] = $cursor;
        $operator = $before ? '<' : '>';

        return $query->where(fn ($where) => $where
            ->where('namespace', $operator, $namespace)
            ->orWhere(fn ($same) => $same->where('namespace', $namespace)->where('key', $operator, $key))
            ->orWhere(fn ($same) => $same->where('namespace', $namespace)->where('key', $key)->where('_id', $operator, $id)));
    }
}
