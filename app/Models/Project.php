<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use MongoDB\Laravel\Eloquent\Model;

/**
 * A translatable product owned by a team. See docs/architecture/data-model.md#projects.
 *
 * @property string $id
 * @property string $team_id
 * @property string $name
 * @property string $slug
 * @property string $base_locale
 * @property list<string> $locales
 * @property array{require_review: bool} $settings
 * @property array<string, list<string>>|null $locale_access languages each limited member may edit, by user id
 * @property string|null $delivery_key public read-only key for the delivery link; null when it is off
 * @property int $version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Team $team
 */
#[Fillable(['team_id', 'name', 'slug', 'base_locale', 'locales', 'settings', 'locale_access', 'delivery_key', 'version'])]
class Project extends Model
{
    protected function casts(): array
    {
        return ['version' => 'integer'];
    }

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * The languages a member may edit here, or null when they may edit all of them.
     *
     * @return list<string>|null
     */
    public function localesFor(string $userId): ?array
    {
        return $this->locale_access[$userId] ?? null;
    }

    public function requiresReview(): bool
    {
        return (bool) ($this->settings['require_review'] ?? true);
    }

    /**
     * A slug unique within the team: "checkout-app", then "checkout-app-2".
     */
    public static function uniqueSlug(string $teamId, string $name): string
    {
        $base = Str::slug($name) ?: 'project';
        $slug = $base;

        for ($i = 2; static::where('team_id', $teamId)->where('slug', $slug)->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }
}
