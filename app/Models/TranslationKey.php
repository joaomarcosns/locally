<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Laravel\Connection;
use MongoDB\Laravel\Eloquent\Builder as MongoBuilder;
use MongoDB\Laravel\Eloquent\Model;
use stdClass;

/**
 * One key in one project, with its translations embedded per locale.
 * See docs/architecture/data-model.md#translation_keys.
 *
 * @property string $id
 * @property string $project_id
 * @property string $namespace
 * @property string $key
 * @property string|null $branch null on main; a branch's keys stay apart from main (data-model.md#branches)
 * @property array<string, int>|null $base_versions on a branch key: main's translation versions when it was added, null when main had no such key
 * @property string|null $description
 * @property int|null $max_length legacy limit, used on a platform without its own
 * @property array<string, int>|null $length_limits limit by platform (ios, android, web)
 * @property list<string>|null $tags
 * @property array<string, array{value: string, state: string, version: int, updated_by: string|null, updated_at?: UTCDateTime}> $translations
 * @property list<string>|null $search_values texts of the project's languages, for the editor's text index
 * @property int $version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Project $project
 */
#[Fillable(['project_id', 'branch', 'base_versions', 'namespace', 'key', 'description', 'max_length', 'length_limits', 'tags', 'translations', 'version'])]
class TranslationKey extends Model
{
    public const DEFAULT_NAMESPACE = 'common';

    public const NAMESPACE_PATTERN = '/^[a-z0-9_-]+$/';

    public const KEY_PATTERN = '/^[A-Za-z0-9_.-]+$/';

    /** The branch every key is on unless a client names another; stored as no branch at all. */
    public const MAIN_BRANCH = 'main';

    /** Branch names: what git allows in practice, kept to URL-safe characters. */
    public const BRANCH_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._\/-]{0,99}$/';

    public const TAG_PATTERN = '/^[a-z0-9_-]{1,32}$/';

    public const MAX_TAGS = 20;

    /** Platforms a key can carry its own length limit for. */
    public const PLATFORMS = ['ios', 'android', 'web'];

    /** Weights of the editor's text index: a key name match ranks above a description match, above a text match. */
    public const SEARCH_WEIGHTS = ['key' => 10, 'description' => 5, 'search_values' => 1];

    /** Every query reads main unless it asks for a branch with onBranch(), so branches never leak into exports, delivery or review. */
    protected static function booted(): void
    {
        static::addGlobalScope('branch', fn (Builder $query) => $query->whereNull('branch'));
    }

    /**
     * Keys on one branch only; null (or "main") is main.
     *
     * @return MongoBuilder<self>
     */
    public static function onBranch(?string $branch): MongoBuilder
    {
        $branch = self::branchName($branch);
        $query = static::withoutGlobalScope('branch');

        return $branch === null ? $query->whereNull('branch') : $query->where('branch', $branch);
    }

    /**
     * Keys on every branch, main included: for lookups by `_id`, which is unique across branches.
     *
     * @return MongoBuilder<self>
     */
    public static function anyBranch(): MongoBuilder
    {
        return static::withoutGlobalScope('branch');
    }

    /**
     * The branches of a project that hold keys, by name, with how many keys each holds.
     *
     * @return list<array{name: string, keys: int}>
     */
    public static function branchesIn(string $projectId): array
    {
        /** @var list<array{_id: mixed, keys: mixed}> $rows */
        $rows = self::raw(fn ($collection) => $collection->aggregate([
            ['$match' => ['project_id' => $projectId, 'branch' => ['$type' => 'string']]],
            ['$group' => ['_id' => '$branch', 'keys' => ['$sum' => 1]]],
            ['$sort' => ['_id' => 1]],
        ], ['typeMap' => ['root' => 'array']])->toArray());

        return array_map(fn (array $row) => ['name' => (string) $row['_id'], 'keys' => (int) $row['keys']], $rows);
    }

    /** The stored form of a branch name: null for main. */
    public static function branchName(?string $branch): ?string
    {
        return $branch === null || $branch === '' || $branch === self::MAIN_BRANCH ? null : $branch;
    }

    /**
     * The branch part of an audit subject: empty on main, so main events keep their old shape.
     *
     * @return array{branch?: string}
     */
    public function branchSubject(): array
    {
        return $this->branch !== null ? ['branch' => $this->branch] : [];
    }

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
     * Namespaces used on one branch of a project (main by default), sorted, for the editor's namespace filter.
     *
     * @return list<string>
     */
    public static function namespacesIn(string $projectId, ?string $branch = null): array
    {
        $namespaces = (array) self::raw(fn ($collection) => $collection->distinct('namespace', ['project_id' => $projectId, 'branch' => self::branchName($branch)]));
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

    /**
     * Recompute search_values, the translation texts the editor's text index covers: values in the project's
     * current languages only, so a removed language's text is never found. Runs on the stored translations in
     * one server-side update, inside the caller's transaction when there is one.
     */
    public static function reindexSearch(Project $project, ?string $keyId = null): void
    {
        $filter = ['project_id' => $project->id] + ($keyId !== null ? ['_id' => new ObjectId($keyId)] : []);
        /** @var Connection $connection */
        $connection = DB::connection('mongodb');
        $session = $connection->getSession();
        $values = ['$map' => [
            'input' => ['$filter' => [
                // A key without translations (absent, or stored as an empty array) has no texts.
                'input' => ['$objectToArray' => ['$cond' => [['$eq' => [['$type' => '$translations'], 'object']], '$translations', new stdClass]]],
                'cond' => ['$in' => ['$$this.k', $project->locales]],
            ]],
            'in' => '$$this.v.value',
        ]];

        self::raw(fn ($collection) => $collection->updateMany($filter, [['$set' => ['search_values' => $values]]], $session !== null ? ['session' => $session] : []));
    }

    /** Opaque cursor for a ranked search row: its score and ID, bound to the filters that produced it. */
    public static function searchCursor(float $score, string $id, string $filters): string
    {
        return rtrim(strtr(base64_encode((string) json_encode([$score, $id, $filters])), '+/', '-_'), '=');
    }

    /**
     * The score and ID in a ranked search cursor, or null when it is not one or came from other filters.
     *
     * @return array{0: float, 1: string}|null
     */
    public static function decodeSearchCursor(mixed $cursor, string $filters): ?array
    {
        if (! is_string($cursor) || $cursor === '') {
            return null;
        }

        $decoded = json_decode((string) base64_decode(strtr($cursor, '-_', '+/'), true), true);

        if (! is_array($decoded) || ! array_is_list($decoded) || count($decoded) !== 3) {
            return null;
        }

        [$score, $id, $boundTo] = $decoded;

        return (is_float($score) || is_int($score)) && is_string($id) && preg_match('/^[0-9a-f]{24}$/', $id) === 1 && $boundTo === $filters
            ? [(float) $score, $id]
            : null;
    }
}
