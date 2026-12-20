<?php

namespace App\Actions\Translations;

use App\Models\Project;
use App\Models\TranslationKey;

class ExportTranslations
{
    /**
     * One locale's texts by "namespace:key", sorted. By default only approved and outdated texts are exported
     * (outdated still beats nothing), plus drafts and reviewed texts when the project does not require review. With $fallback, a
     * key without an exported text in $locale gets the base-language text.
     *
     * @param  list<string>|null  $states
     * @return array<string, string>
     */
    public function handle(Project $project, string $locale, ?array $states = null, ?string $namespace = null, bool $fallback = true): array
    {
        $states ??= $project->requiresReview() ? ['approved', 'outdated'] : ['approved', 'outdated', 'reviewed', 'draft'];
        $entries = [];

        $keys = TranslationKey::where('project_id', $project->id)
            ->when($namespace !== null, fn ($query) => $query->where('namespace', $namespace))
            ->orderBy('namespace')->orderBy('key')
            ->cursor();

        foreach ($keys as $key) {
            $translation = $key->translation($locale);

            if ($translation === null || ! in_array($translation['state'], $states, true)) {
                // The base text is the source, always approved.
                $translation = $fallback ? $key->translation($project->base_locale) : null;
            }

            if ($translation !== null) {
                $entries[$key->label()] = $translation['value'];
            }
        }

        return $entries;
    }
}
