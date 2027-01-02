<?php

namespace App\Support;

use App\Models\TranslationKey;
use DOMDocument;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use SimpleXMLElement;

/**
 * Reads and writes translation files. Entries are "namespace:key" => text, the identifiers the API uses.
 * Formats are the ones in docs/api/README.md#export-translations-for-one-locale.
 */
final class TranslationFile
{
    /** Format => file extension. */
    public const FORMATS = [
        'json' => 'json',
        'json-flat' => 'json',
        'android-xml' => 'xml',
        'apple-strings' => 'strings',
        'xliff' => 'xlf',
        'arb' => 'arb',
        'po' => 'po',
    ];

    /**
     * Format => the platform whose length limit applies to it. Other formats (XLIFF, ARB, PO) go to tools or to
     * several platforms, so no single limit applies and their exports report none.
     */
    public const PLATFORMS = [
        'apple-strings' => 'ios',
        'android-xml' => 'android',
        'json' => 'web',
        'json-flat' => 'web',
    ];

    /** Formats that carry the base-language text next to each translation. */
    public const WITH_SOURCES = ['xliff', 'po'];

    /**
     * The entries in a file. With $namespace, every entry goes into it and the file has no namespace level
     * (an app's own en.json); without it, the file's top level names the namespaces, as in Locally's exports.
     * Values are returned as found; the importer rejects ones that are not text.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException when the file cannot be read in this format
     */
    public static function parse(string $contents, string $format, ?string $namespace = null): array
    {
        $entries = match ($format) {
            'json' => self::parseJson($contents, $namespace),
            'json-flat' => self::decodeJson($contents),
            'android-xml' => self::parseAndroid($contents, $namespace),
            'apple-strings' => self::parseApple($contents),
            'xliff' => self::parseXliff($contents),
            'arb' => self::parseArb($contents),
            'po' => self::parsePo($contents),
            default => throw new InvalidArgumentException('Unknown format.'),
        };

        $labelled = [];

        foreach ($entries as $label => $value) {
            $label = (string) $label;
            $labelled[str_contains($label, ':') || $format === 'json' || $format === 'android-xml'
                ? $label
                : ($namespace ?? TranslationKey::DEFAULT_NAMESPACE).':'.$label] = $value;
        }

        return $labelled;
    }

    /**
     * A download's file name: every character that is not a letter, digit, dot, dash or underscore becomes a dash,
     * so no part (a slug, a locale, a format) can add a directory or break the Content-Disposition header.
     */
    public static function fileName(string $name, string $extension): string
    {
        $clean = fn (string $part) => trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $part), '.-') ?: 'file';

        return $clean($name).'.'.$clean($extension);
    }

    /**
     * @param  array<string, string>  $entries  text in $locale by "namespace:key"
     * @param  array<string, string>  $sources  base-locale text by "namespace:key", for XLIFF
     */
    public static function render(array $entries, string $format, string $locale, array $sources = [], ?string $sourceLocale = null): string
    {
        return match ($format) {
            'json' => self::json(self::nest($entries)),
            'json-flat' => self::json((object) $entries),
            'android-xml' => self::renderAndroid($entries),
            'apple-strings' => self::renderApple($entries),
            'xliff' => self::renderXliff($entries, $locale, $sources, $sourceLocale ?? $locale),
            'arb' => self::renderArb($entries, $locale),
            'po' => self::renderPo($entries, $locale, $sources),
            default => throw new InvalidArgumentException('Unknown format.'),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private static function decodeJson(string $contents): array
    {
        $data = json_decode($contents, true);

        if (! is_array($data) || array_is_list($data) && $data !== []) {
            throw new InvalidArgumentException('The file is not a JSON object.');
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private static function parseJson(string $contents, ?string $namespace): array
    {
        $data = self::decodeJson($contents);

        if ($namespace !== null) {
            return self::flatten($data, $namespace);
        }

        $entries = [];

        foreach ($data as $top => $value) {
            // A top-level text has no namespace around it: it goes into the default one.
            $entries += is_array($value)
                ? self::flatten($value, (string) $top)
                : [TranslationKey::DEFAULT_NAMESPACE.':'.$top => $value];
        }

        return $entries;
    }

    /**
     * @param  array<mixed>  $data
     * @return array<string, mixed>
     */
    private static function flatten(array $data, string $namespace): array
    {
        $entries = [];

        foreach (Arr::dot($data) as $key => $value) {
            if ($value !== []) {
                $entries[$namespace.':'.$key] = $value;
            }
        }

        return $entries;
    }

    /**
     * @param  array<string, string>  $entries
     * @return array<string, mixed>
     */
    private static function nest(array $entries): array
    {
        $tree = [];

        foreach ($entries as $label => $value) {
            [$namespace, $key] = explode(':', $label, 2);
            // shortcut: a key that is also the prefix of another ("button" and "button.pay") cannot be nested; json-flat keeps both.
            Arr::set($tree, $namespace.'.'.$key, $value);
        }

        return $tree;
    }

    private static function json(mixed $data): string
    {
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    }

    private static function xml(string $contents): SimpleXMLElement
    {
        $previous = libxml_use_internal_errors(true);
        // LIBXML_NONET: never fetch external entities from an uploaded file.
        $xml = simplexml_load_string($contents, options: LIBXML_NONET);
        libxml_use_internal_errors($previous);

        if ($xml === false) {
            throw new InvalidArgumentException('The file is not valid XML.');
        }

        return $xml;
    }

    /**
     * Android names cannot hold ":", so the namespace is the part before the first dot ("checkout.button.pay").
     *
     * @return array<string, string>
     */
    private static function parseAndroid(string $contents, ?string $namespace): array
    {
        $entries = [];

        foreach (self::xml($contents)->string as $string) {
            $name = (string) $string['name'];
            $label = $namespace !== null || ! str_contains($name, '.')
                ? ($namespace ?? TranslationKey::DEFAULT_NAMESPACE).':'.$name
                : preg_replace('/\./', ':', $name, 1);
            $entries[$label] = preg_replace_callback('/\\\\(.)/s', fn ($match) => $match[1] === 'n' ? "\n" : $match[1], (string) $string);
        }

        return $entries;
    }

    /**
     * @param  array<string, string>  $entries
     */
    private static function renderAndroid(array $entries): string
    {
        $document = new DOMDocument('1.0', 'utf-8');
        $document->formatOutput = true;
        $resources = $document->appendChild($document->createElement('resources'));

        foreach ($entries as $label => $value) {
            $string = $document->createElement('string');
            $string->setAttribute('name', str_replace(':', '.', $label));
            $string->appendChild($document->createTextNode(str_replace(['\\', '\'', '"', "\n", '@', '?'], ['\\\\', '\\\'', '\\"', '\\n', '\\@', '\\?'], $value)));
            $resources->appendChild($string);
        }

        return (string) $document->saveXML();
    }

    /**
     * @return array<string, string>
     */
    private static function parseApple(string $contents): array
    {
        preg_match_all('/^\s*"((?:[^"\\\\]|\\\\.)*)"\s*=\s*"((?:[^"\\\\]|\\\\.)*)"\s*;/m', $contents, $matches, PREG_SET_ORDER);

        if ($matches === [] && trim($contents) !== '') {
            throw new InvalidArgumentException('The file has no "key" = "value"; lines.');
        }

        $entries = [];

        foreach ($matches as [, $key, $value]) {
            $entries[stripcslashes($key)] = stripcslashes($value);
        }

        return $entries;
    }

    /**
     * @param  array<string, string>  $entries
     */
    private static function renderApple(array $entries): string
    {
        $escape = fn (string $text) => addcslashes($text, "\"\\\n\t");
        $lines = array_map(fn ($label, $value) => '"'.$escape($label).'" = "'.$escape($value).'";', array_keys($entries), $entries);

        return implode("\n", $lines)."\n";
    }

    /**
     * XLIFF 1.2: the target text, or the source when the unit has no target (a base-language file).
     *
     * @return array<string, string>
     */
    private static function parseXliff(string $contents): array
    {
        $xml = self::xml($contents);
        $entries = [];

        foreach ($xml->xpath('//*[local-name()="trans-unit"]') ?: [] as $unit) {
            $target = $unit->xpath('*[local-name()="target"]')[0] ?? null;
            $source = $unit->xpath('*[local-name()="source"]')[0] ?? null;
            $entries[(string) $unit['id']] = (string) ($target ?? $source);
        }

        return $entries;
    }

    /**
     * @param  array<string, string>  $entries
     * @param  array<string, string>  $sources
     */
    private static function renderXliff(array $entries, string $locale, array $sources, string $sourceLocale): string
    {
        $document = new DOMDocument('1.0', 'utf-8');
        $document->formatOutput = true;
        $xliff = $document->appendChild($document->createElementNS('urn:oasis:names:tc:xliff:document:1.2', 'xliff'));
        $xliff->setAttribute('version', '1.2');
        $file = $xliff->appendChild($document->createElement('file'));
        $file->setAttribute('original', 'locally');
        $file->setAttribute('datatype', 'plaintext');
        $file->setAttribute('source-language', $sourceLocale);
        $file->setAttribute('target-language', $locale);
        $body = $file->appendChild($document->createElement('body'));

        foreach ($entries as $label => $value) {
            $unit = $body->appendChild($document->createElement('trans-unit'));
            $unit->setAttribute('id', $label);
            $unit->appendChild($document->createElement('source'))->appendChild($document->createTextNode($sources[$label] ?? ''));
            $unit->appendChild($document->createElement('target'))->appendChild($document->createTextNode($value));
        }

        return (string) $document->saveXML();
    }

    /**
     * Flutter ARB: getter-style names (shop:cart.empty becomes shopCartEmpty, as in docs/guides/flutter.md), with the
     * Locally key kept in each entry's metadata so an import maps back to the same key.
     *
     * @param  array<string, string>  $entries
     */
    private static function renderArb(array $entries, string $locale): string
    {
        $arb = ['@@locale' => str_replace('-', '_', $locale)];

        foreach ($entries as $label => $value) {
            $parts = array_values(array_filter(preg_split('/[:._-]/', $label) ?: [], fn (string $part) => $part !== ''));
            $name = $parts[0].implode('', array_map(ucfirst(...), array_slice($parts, 1)));

            // shortcut: two keys that differ only by separators (cart.empty, cart_empty) get a numbered name; rename one if it matters.
            for ($candidate = $name, $n = 2; isset($arb[$candidate]); $n++) {
                $candidate = $name.$n;
            }

            $arb[$candidate] = $value;
            $arb['@'.$candidate] = ['x-locally-key' => $label];
        }

        return self::json((object) $arb);
    }

    /**
     * @return array<string, mixed>
     */
    private static function parseArb(string $contents): array
    {
        $data = self::decodeJson($contents);
        $entries = [];

        foreach ($data as $name => $value) {
            $name = (string) $name;

            if (str_starts_with($name, '@')) {
                continue;
            }

            $label = $data['@'.$name]['x-locally-key'] ?? $name;
            $entries[is_string($label) ? $label : $name] = $value;
        }

        return $entries;
    }

    /**
     * gettext PO: msgctxt is the Locally key, msgid the base-language text, msgstr the translation. Tools like
     * Poedit and Weblate show the base text to translate from.
     *
     * @param  array<string, string>  $entries
     * @param  array<string, string>  $sources
     */
    private static function renderPo(array $entries, string $locale, array $sources): string
    {
        $quote = fn (string $text) => '"'.addcslashes($text, "\"\\\n\t\r").'"';
        $blocks = ["msgid \"\"\nmsgstr \"\"\n\"Language: ".str_replace('-', '_', $locale)."\\n\"\n\"MIME-Version: 1.0\\n\"\n\"Content-Type: text/plain; charset=UTF-8\\n\"\n\"Content-Transfer-Encoding: 8bit\\n\""];

        foreach ($entries as $label => $value) {
            $blocks[] = 'msgctxt '.$quote($label)."\nmsgid ".$quote($sources[$label] ?? $value)."\nmsgstr ".$quote($value);
        }

        return implode("\n\n", $blocks)."\n";
    }

    /**
     * Entries with an empty msgstr are untranslated and skipped. Without msgctxt, the msgid is the key.
     *
     * @return array<string, string>
     */
    private static function parsePo(string $contents): array
    {
        $entries = [];
        /** @var array<string, string> $entry */
        $entry = [];
        $field = null;

        $flush = function () use (&$entries, &$entry) {
            $key = $entry['msgctxt'] ?? $entry['msgid'] ?? '';

            // shortcut: msgid_plural / msgstr[n] are skipped; Locally keeps plurals as ICU inside one text.
            if ($key !== '' && ($entry['msgstr'] ?? '') !== '' && ! isset($entry['msgid_plural'])) {
                $entries[$key] = $entry['msgstr'];
            }

            $entry = [];
        };

        foreach (preg_split('/\R/', $contents) ?: [] as $number => $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if (preg_match('/^(msgctxt|msgid_plural|msgid|msgstr(?:\[\d+\])?)\s+"((?:[^"\\\\]|\\\\.)*)"$/', $line, $match)) {
                // A msgctxt, or a msgid not right after one, starts the next entry.
                if (($match[1] === 'msgctxt' || $match[1] === 'msgid' && $field !== 'msgctxt') && $entry !== []) {
                    $flush();
                }

                $field = $match[1];
                $entry[$field] = stripcslashes($match[2]);
            } elseif ($field !== null && preg_match('/^"((?:[^"\\\\]|\\\\.)*)"$/', $line, $match)) {
                $entry[$field] .= stripcslashes($match[1]);
            } else {
                throw new InvalidArgumentException('Line '.($number + 1).' is not valid PO.');
            }
        }

        $flush();

        return $entries;
    }
}
