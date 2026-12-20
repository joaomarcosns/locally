<?php

namespace App\Support;

use App\Models\Project;
use App\Models\TranslationKey;
use Illuminate\Support\Collection;

/**
 * Approved translations of the same or a similar base text, across a team's projects with the same base language.
 */
class TranslationMemory
{
    /** Matches below this similarity are noise for UI text. */
    public const MIN_SCORE = 75;

    /** shortcut: scans at most this many approved keys per lookup; add a search index if teams grow past it. */
    private const MAX_SCANNED = 20000;

    /**
     * @param  Collection<string, Project>  $projects  the team's projects with this base language, by id
     * @return list<array{value: string, project: string, key: string, score: int}>
     */
    public static function find(Collection $projects, string $baseLocale, string $locale, string $source, string $excludeKeyId, int $limit = 5): array
    {
        $matches = [];
        $length = mb_strlen($source);

        $candidates = TranslationKey::whereIn('project_id', $projects->keys()->all())
            ->where('_id', '!=', $excludeKeyId)
            ->where("translations.$locale.state", 'approved')
            ->select(['project_id', 'namespace', 'key', "translations.$baseLocale", "translations.$locale"])
            ->limit(self::MAX_SCANNED)
            ->cursor();

        foreach ($candidates as $candidate) {
            $other = $candidate->translation($baseLocale)['value'] ?? null;

            // Cheap length check first: texts of very different length cannot reach the minimum score.
            if ($other === null || abs(mb_strlen($other) - $length) > $length * (100 - self::MIN_SCORE) / 100 + 1) {
                continue;
            }

            $score = self::similarity($source, $other);

            if ($score >= self::MIN_SCORE) {
                $matches[] = [
                    'value' => $candidate->translation($locale)['value'],
                    'project' => $projects[$candidate->project_id]->name,
                    'key' => $candidate->label(),
                    'score' => $score,
                ];
            }
        }

        return array_values(collect($matches)->sortByDesc('score')->unique('value')->take($limit)->all());
    }

    /** 100 for the same text (ignoring case and surrounding spaces), less the more edits it takes to get there. */
    public static function similarity(string $a, string $b): int
    {
        $a = mb_strtolower(trim($a));
        $b = mb_strtolower(trim($b));

        if ($a === $b) {
            return 100;
        }

        // levenshtein() counts bytes; mapping each character to one byte keeps accents from counting twice.
        $chars = [];
        $encode = function (string $text) use (&$chars): string {
            return implode('', array_map(function (string $char) use (&$chars) {
                return chr($chars[$char] ??= count($chars) % 256);
            }, mb_str_split($text)));
        };
        $x = $encode($a);
        $y = $encode($b);

        return (int) floor(100 * (1 - levenshtein($x, $y) / max(strlen($x), strlen($y))));
    }
}
