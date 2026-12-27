<?php

namespace App\Actions\Translations;

use App\Models\Project;
use App\Models\TranslationKey;
use App\Support\TranslationChecks;
use App\Support\TranslationFile;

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

    /**
     * Exported texts longer than the limit of the format's platform (TranslationFile::PLATFORMS). Reported, never
     * truncated: the export keeps every text as it is.
     *
     * @param  array<string, string>  $entries  what handle() returned
     * @return list<array{key: string, platform: string, limit: int, length: int}>
     */
    public function lengthViolations(Project $project, array $entries, string $format): array
    {
        $platform = TranslationFile::PLATFORMS[$format] ?? null;

        if ($platform === null || $entries === []) {
            return [];
        }

        $violations = [];
        $keys = TranslationKey::where('project_id', $project->id)
            ->where(fn ($query) => $query->whereNotNull('max_length')->orWhereNotNull('length_limits.'.$platform))
            ->orderBy('namespace')->orderBy('key')
            ->cursor();

        foreach ($keys as $key) {
            $value = $entries[$key->label()] ?? null;
            $limit = $key->lengthLimits()[$platform] ?? null;

            if (TranslationChecks::exceeds($value, $limit)) {
                $violations[] = ['key' => $key->label(), 'platform' => $platform, 'limit' => (int) $limit, 'length' => mb_strlen((string) $value)];
            }
        }

        return $violations;
    }

    /**
     * Response headers that report lengthViolations() to whoever downloads the file: the count, and the keys.
     *
     * @param  list<array{key: string, platform: string, limit: int, length: int}>  $violations
     * @return array<string, string>
     */
    public static function violationHeaders(array $violations): array
    {
        if ($violations === []) {
            return [];
        }

        // shortcut: only the first 50 keys fit in the header; the count is exact, and the editor lists every one.
        $keys = array_map(fn (array $violation) => $violation['key'], array_slice($violations, 0, 50));

        return [
            'X-Locally-Length-Violations' => (string) count($violations),
            'X-Locally-Length-Violation-Keys' => implode(', ', $keys),
        ];
    }
}
