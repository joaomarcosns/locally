<?php

namespace App\Support;

use Illuminate\Support\Str;
use League\CommonMark\Extension\HeadingPermalink\HeadingPermalinkExtension;

/**
 * The developer docs served at /docs, rendered from the Markdown files in docs/. See docs/architecture/frontend.md.
 */
final class DeveloperDocs
{
    public const REPOSITORY = 'https://github.com/joaomarcosns/locally';

    /** Slug => [title, section, file relative to the repository root]. Order is the sidebar order. */
    public const PAGES = [
        'introduction' => ['Getting started', 'Start here', 'docs/guides/getting-started.md'],
        'errors' => ['Errors', 'Start here', 'docs/guides/errors.md'],
        'reference' => ['API reference', 'Start here', 'docs/api/README.md'],
        'laravel' => ['Laravel', 'Guides', 'docs/guides/laravel.md'],
        'javascript' => ['React, Next.js and Node', 'Guides', 'docs/guides/javascript.md'],
        'flutter' => ['Flutter', 'Guides', 'docs/guides/flutter.md'],
        'android' => ['Android', 'Guides', 'docs/guides/android.md'],
        'ios' => ['iOS and macOS', 'Guides', 'docs/guides/ios.md'],
        'ci' => ['CI/CD', 'Guides', 'docs/guides/ci.md'],
    ];

    /**
     * @return array{html: string, toc: list<array{id: string, title: string}>}
     */
    public static function render(string $slug): array
    {
        $file = self::PAGES[$slug][2];
        $markdown = self::rewriteLinks((string) file_get_contents(base_path($file)), dirname($file));

        $html = Str::markdown($markdown, [
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
            'heading_permalink' => [
                'id_prefix' => '',
                'fragment_prefix' => '',
                'apply_id_to_heading' => true,
                'html_class' => 'heading-anchor',
                'symbol' => '#',
                'insert' => 'after',
                'min_heading_level' => 2,
                'max_heading_level' => 3,
                'aria_hidden' => true,
            ],
        ], [new HeadingPermalinkExtension]);

        // GitHub alerts (> [!NOTE]) are not CommonMark: turn them into styled callouts.
        $html = (string) preg_replace_callback(
            '#<blockquote>\s*<p>\[!(NOTE|TIP|WARNING|IMPORTANT|CAUTION)\]\s*#',
            fn (array $match) => '<blockquote class="callout callout-'.strtolower($match[1]).'"><p>',
            $html,
        );

        preg_match_all('#<h2 id="([^"]+)"[^>]*>(.*?)</h2>#s', $html, $headings, PREG_SET_ORDER);

        return [
            'html' => $html,
            'toc' => array_map(fn (array $heading) => [
                'id' => $heading[1],
                'title' => trim(html_entity_decode(strip_tags((string) preg_replace('#<a [^>]*class="heading-anchor"[^>]*>.*?</a>#s', '', $heading[2])))),
            ], $headings),
        ];
    }

    /** Links between the docs open the docs page; links to other repository files open GitHub. */
    private static function rewriteLinks(string $markdown, string $directory): string
    {
        $slugs = array_flip(array_map(fn (array $page) => $page[2], self::PAGES));

        return (string) preg_replace_callback('~\]\((?!https?:|mailto:|#)([^)\s#]+)(#[^)\s]*)?\)~', function (array $match) use ($slugs, $directory) {
            $path = self::normalize($directory.'/'.$match[1]);
            $fragment = $match[2] ?? '';

            return isset($slugs[$path])
                ? ']('.route('docs.show', ['page' => $slugs[$path]], false).$fragment.')'
                : ']('.self::REPOSITORY.'/blob/main/'.$path.$fragment.')';
        }, $markdown);
    }

    private static function normalize(string $path): string
    {
        $parts = [];

        foreach (explode('/', $path) as $part) {
            match ($part) {
                '', '.' => null,
                '..' => array_pop($parts),
                default => $parts[] = $part,
            };
        }

        return implode('/', $parts);
    }
}
