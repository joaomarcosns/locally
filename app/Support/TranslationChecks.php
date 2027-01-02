<?php

namespace App\Support;

/**
 * Warnings for a translation compared with its base text. Warnings, not errors: a translation may differ on purpose.
 *
 * Markup, numbers and URLs are compared as multisets, so reordering them is fine but a missing or repeated one is not.
 */
final class TranslationChecks
{
    private const END_PUNCTUATION = '/[.!?:;…。！？]$/u';

    private const URL = '~\b(?:https?://|mailto:)[^\s<>"\')\]]+~iu';

    /** HTML tags (by name, ignoring attributes) and Markdown markers: bold, strike, code and links. */
    private const MARKUP = '#</?([a-z][\w-]*)\b[^<>]*?/?>|\*\*|__|~~|`|\]\(#iu';

    /** ICU argument names ({0}, {count, plural…}), exact plural selectors (=0 {…}) and offsets are syntax, not numbers. */
    private const ICU_SYNTAX = '~\{\s*[\w.]+\s*(?=[,}])|=\d+(?=\s*\{)|offset:\s*\d+~u';

    private const NUMBER = '~\d+(?:[.,]\d+)*~';

    /**
     * @return list<'too_long'|'whitespace'|'punctuation'|'double_space'|'markup'|'numbers'|'urls'>
     */
    public static function for(?string $base, ?string $target, ?int $maxLength): array
    {
        if ($target === null || $target === '') {
            return [];
        }

        $checks = [];

        if (self::exceeds($target, $maxLength)) {
            $checks[] = 'too_long';
        }

        if ($base !== null && $base !== '') {
            if (self::edges($base) !== self::edges($target)) {
                $checks[] = 'whitespace';
            }

            if (preg_match(self::END_PUNCTUATION, rtrim($base)) !== preg_match(self::END_PUNCTUATION, rtrim($target))) {
                $checks[] = 'punctuation';
            }

            if (self::doubledSpace($target) && ! self::doubledSpace($base)) {
                $checks[] = 'double_space';
            }

            $baseTokens = self::tokens($base);
            $targetTokens = self::tokens($target);

            foreach (['markup', 'numbers', 'urls'] as $kind) {
                if ($baseTokens[$kind] !== $targetTokens[$kind]) {
                    $checks[] = $kind;
                }
            }
        }

        return $checks;
    }

    /**
     * The smallest limit among the platforms, with every platform that shares it (a tie names them all).
     *
     * @param  array<string, int>  $limits  limit by platform
     * @return array{limit: int, platforms: list<string>}|null
     */
    public static function strictestLimit(array $limits): ?array
    {
        if ($limits === []) {
            return null;
        }

        $limit = min($limits);

        return ['limit' => $limit, 'platforms' => array_keys($limits, $limit, true)];
    }

    /** Whether the text is longer than the limit, counted in characters (code points), not bytes. */
    public static function exceeds(?string $text, ?int $limit): bool
    {
        return $text !== null && $limit !== null && mb_strlen($text) > $limit;
    }

    /** Whether the text starts and ends with whitespace. */
    private static function edges(string $text): string
    {
        return (preg_match('/^\s/u', $text) ? 'L' : '').(preg_match('/\s$/u', $text) ? 'R' : '');
    }

    private static function doubledSpace(string $text): bool
    {
        return preg_match('/\S {2,}\S/u', $text) === 1;
    }

    /**
     * Sorted tokens per kind. URLs come out first and markup next, so their digits are not counted as numbers.
     *
     * @return array{markup: list<string>, numbers: list<string>, urls: list<string>}
     */
    private static function tokens(string $text): array
    {
        preg_match_all(self::URL, $text, $urls);
        $urls = array_map(fn (string $url) => rtrim($url, '.,;:!?'), $urls[0]);
        $text = preg_replace(self::URL, ' ', $text) ?? $text;

        preg_match_all(self::MARKUP, $text, $markup, PREG_SET_ORDER);
        $markup = array_map(
            fn (array $match) => isset($match[1])
                ? (str_starts_with($match[0], '</') ? '</' : '<').strtolower($match[1]).'>'
                : $match[0],
            $markup,
        );
        $text = preg_replace(self::MARKUP, ' ', $text) ?? $text;

        $text = preg_replace(self::ICU_SYNTAX, ' ', $text) ?? $text;
        preg_match_all(self::NUMBER, $text, $numbers);
        // Locales group and separate decimals differently (1,000.5 and 1.000,5), so only the digits are compared.
        $numbers = array_map(fn (string $number) => str_replace(['.', ','], '', $number), $numbers[0]);

        sort($urls);
        sort($markup);
        sort($numbers);

        return ['markup' => $markup, 'numbers' => $numbers, 'urls' => $urls];
    }
}
