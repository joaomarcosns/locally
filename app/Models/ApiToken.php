<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use MongoDB\Laravel\Eloquent\Model;

/**
 * A project-scoped API token. Only the hash is stored. See docs/architecture/data-model.md#api_tokens.
 *
 * @property string $id
 * @property string $project_id
 * @property string $name
 * @property string $token_hash
 * @property string $prefix
 * @property list<string> $scopes
 * @property string|null $created_by
 * @property Carbon|null $last_used_at
 * @property Carbon|null $expires_at
 * @property Carbon|null $revoked_at
 * @property Carbon|null $created_at
 * @property-read Project $project
 */
#[Fillable(['project_id', 'name', 'token_hash', 'prefix', 'scopes', 'created_by', 'last_used_at', 'expires_at', 'revoked_at'])]
#[Hidden(['token_hash'])]
class ApiToken extends Model
{
    /** Scopes a token can have. See docs/api/README.md#scopes. */
    public const SCOPES = ['translations:read', 'translations:write', 'keys:delete', 'audit:read', 'screenshots:write'];

    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public static function hash(string $plain): string
    {
        return 'sha256:'.hash('sha256', $plain);
    }

    /** A token that still works: not revoked and not expired. */
    public static function findUsable(string $plain): ?self
    {
        $token = static::where('token_hash', static::hash($plain))->first();

        return $token !== null && $token->revoked_at === null && ($token->expires_at === null || $token->expires_at->isFuture())
            ? $token
            : null;
    }

    public function can(string $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }
}
