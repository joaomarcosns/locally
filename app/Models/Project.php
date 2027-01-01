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
 * @property array{require_review: bool, fallback_locales?: array<string, string>} $settings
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
     * The states a text needs to be exported or delivered: approved and outdated, plus drafts and reviewed texts
     * when the project does not require review.
     *
     * @return list<string>
     */
    public function exportStates(): array
    {
        return $this->requiresReview() ? ['approved', 'outdated'] : ['approved', 'outdated', 'reviewed', 'draft'];
    }

    /**
     * The fallback edges owners set, by locale: "pt-PT" => "pt-BR".
     *
     * @return array<string, string>
     */
    public function fallbackLocales(): array
    {
        return (array) ($this->settings['fallback_locales'] ?? []);
    }

    /**
     * The languages to try, nearest first, when $locale has no usable text: its fallback edges followed while they
     * point at project languages, then the base language. Stops at a loop, so stale data cannot hang a request.
     *
     * @return list<string>
     */
    public function fallbackChain(string $locale): array
    {
        if ($locale === $this->base_locale) {
            return [];
        }

        $edges = $this->fallbackLocales();
        $chain = [];

        for ($next = $edges[$locale] ?? null; $next !== null && $next !== $this->base_locale; $next = $edges[$next] ?? null) {
            if ($next === $locale || in_array($next, $chain, true) || ! in_array($next, $this->locales, true)) {
                break;
            }

            $chain[] = $next;
        }

        return [...$chain, $this->base_locale];
    }

    /**
     * The text apps get for $key in $locale, and the language it comes from: the locale's own text when its state is
     * in $states, else (with $fallback) the first fallback language whose text is, else the base text, which is the
     * source and used in any state. Null when not even the base has one. Nothing is stored.
     *
     * @param  list<string>  $states
     * @return array{value: string, state: string, locale: string}|null
     */
    public function resolveText(TranslationKey $key, string $locale, array $states, bool $fallback = true): ?array
    {
        foreach ([$locale, ...($fallback ? $this->fallbackChain($locale) : [])] as $candidate) {
            $translation = $key->translation($candidate);

            if ($translation !== null && (in_array($translation['state'], $states, true) || ($fallback && $candidate === $this->base_locale))) {
                return ['value' => $translation['value'], 'state' => $translation['state'], 'locale' => $candidate];
            }
        }

        return null;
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
