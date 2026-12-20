<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use MongoDB\Laravel\Eloquent\Model;

/**
 * A project term with its agreed translation per language. See docs/architecture/data-model.md#glossary.
 *
 * @property string $id
 * @property string $project_id
 * @property string $term in the base language
 * @property array<string, string> $translations agreed text by locale; absent means "keep the term as is"
 * @property string|null $note
 * @property int $version
 * @property Carbon|null $created_at
 */
#[Fillable(['project_id', 'term', 'translations', 'note', 'version'])]
class GlossaryTerm extends Model
{
    /**
     * The project's terms that appear in a text, case-insensitively.
     *
     * @return Collection<int, self>
     */
    public static function foundIn(string $projectId, string $text): Collection
    {
        // shortcut: substring match, so "cart" also matches "carts"; word boundaries need per-language rules.
        return static::where('project_id', $projectId)->orderBy('term')->get()
            ->filter(fn (self $term) => mb_stripos($text, $term->term) !== false)
            ->values();
    }
}
