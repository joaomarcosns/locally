<?php

namespace App\Support;

/**
 * BCP 47 locale tags as Locally stores them: "pt-BR", "zh-Hans", "es-419".
 */
final class Locales
{
    /** Language, optional script, optional region (letters or UN M.49 digits). */
    public const PATTERN = '/^[a-z]{2,3}(-[A-Z][a-z]{3})?(-([A-Z]{2}|\d{3}))?$/';

    /**
     * Fix the casing people commonly type: "pt_br" → "pt-BR", "ZH-hans" → "zh-Hans".
     */
    public static function normalize(string $tag): string
    {
        $parts = explode('-', str_replace('_', '-', trim($tag)));
        $parts[0] = strtolower($parts[0]);

        foreach (array_slice($parts, 1, null, true) as $i => $part) {
            $parts[$i] = strlen($part) === 4 ? ucfirst(strtolower($part)) : strtoupper($part);
        }

        return implode('-', $parts);
    }

    public static function isValid(string $tag): bool
    {
        return (bool) preg_match(self::PATTERN, $tag);
    }
}
