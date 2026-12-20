<?php

namespace App\Support;

/**
 * Warnings for a translation compared with its base text. Warnings, not errors: a translation may differ on purpose.
 */
final class TranslationChecks
{
    private const END_PUNCTUATION = '/[.!?:;…。！？]$/u';

    /**
     * @return list<'too_long'|'whitespace'|'punctuation'>
     */
    public static function for(?string $base, ?string $target, ?int $maxLength): array
    {
        if ($target === null || $target === '') {
            return [];
        }

        $checks = [];

        if ($maxLength !== null && mb_strlen($target) > $maxLength) {
            $checks[] = 'too_long';
        }

        if ($base !== null && $base !== '') {
            if (self::edges($base) !== self::edges($target)) {
                $checks[] = 'whitespace';
            }

            if (preg_match(self::END_PUNCTUATION, rtrim($base)) !== preg_match(self::END_PUNCTUATION, rtrim($target))) {
                $checks[] = 'punctuation';
            }
        }

        return $checks;
    }

    /** Whether the text starts and ends with whitespace. */
    private static function edges(string $text): string
    {
        return (preg_match('/^\s/u', $text) ? 'L' : '').(preg_match('/\s$/u', $text) ? 'R' : '');
    }
}
