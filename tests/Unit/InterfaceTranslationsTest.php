<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * AGENTS.md rule 12: every interface string written with t() or __() has its line in lang/pt_BR.json.
 * Strings built at runtime (t(LABELS[x])) are not seen here; their literals are checked where they are declared.
 */
class InterfaceTranslationsTest extends TestCase
{
    public function test_every_literal_interface_string_has_a_portuguese_translation()
    {
        $root = dirname(__DIR__, 2);
        $portuguese = json_decode(file_get_contents("$root/lang/pt_BR.json"), true, flags: JSON_THROW_ON_ERROR);
        $missing = [];

        $sources = [
            'resources/js' => ['/\bt\(\s*([\'"])((?:(?!\1)[^\\\\]|\\\\.)*)\1/s', ['tsx', 'ts']],
            'app' => ['/\b__\(\s*([\'"])((?:(?!\1)[^\\\\]|\\\\.)*)\1/s', ['php']],
            'resources/views' => ['/\b__\(\s*([\'"])((?:(?!\1)[^\\\\]|\\\\.)*)\1/s', ['php']],
        ];

        foreach ($sources as $folder => [$pattern, $extensions]) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$folder")) as $file) {
                // Wayfinder output is generated and ignored by git.
                if (! in_array($file->getExtension(), $extensions, true) || preg_match('#resources/js/(routes|actions|wayfinder)/#', $file->getPathname())) {
                    continue;
                }

                preg_match_all($pattern, file_get_contents($file->getPathname()), $matches);

                foreach ($matches[2] as $text) {
                    $text = stripslashes($text);

                    // Keys of lang/pt_BR/*.php files, such as auth.failed, are not sentences.
                    if (preg_match('/^[a-z_]+\.[a-z_.]+$/', $text)) {
                        continue;
                    }

                    if (! array_key_exists($text, $portuguese)) {
                        $missing[] = str_replace("$root/", '', $file->getPathname()).": $text";
                    }
                }
            }
        }

        $this->assertSame([], array_values(array_unique($missing)), 'Add these strings to lang/pt_BR.json.');
    }
}
