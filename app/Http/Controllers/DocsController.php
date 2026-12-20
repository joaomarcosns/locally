<?php

namespace App\Http\Controllers;

use App\Support\DeveloperDocs;
use Inertia\Inertia;
use Inertia\Response;

class DocsController extends Controller
{
    public function show(string $page = 'introduction'): Response
    {
        $slugs = array_keys(DeveloperDocs::PAGES);
        $index = (int) array_search($page, $slugs, true);
        $link = fn (?string $slug) => $slug === null ? null : ['slug' => $slug, 'title' => __(DeveloperDocs::PAGES[$slug][0])];

        return Inertia::render('docs/show', [
            'page' => [
                'slug' => $page,
                'title' => __(DeveloperDocs::PAGES[$page][0]),
                'source' => DeveloperDocs::REPOSITORY.'/blob/main/'.DeveloperDocs::PAGES[$page][2],
                ...DeveloperDocs::render($page),
            ],
            'nav' => collect(DeveloperDocs::PAGES)
                ->map(fn (array $doc, string $slug) => ['slug' => $slug, 'title' => __($doc[0]), 'section' => __($doc[1])])
                ->values(),
            'previous' => $link($slugs[$index - 1] ?? null),
            'next' => $link($slugs[$index + 1] ?? null),
        ]);
    }
}
