<?php

namespace Tests\Feature;

use App\Support\DeveloperDocs;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DocsTest extends TestCase
{
    public function test_every_docs_page_renders_without_signing_in()
    {
        foreach (array_keys(DeveloperDocs::PAGES) as $slug) {
            $this->get("/docs/{$slug}")
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('docs/show')
                    ->where('page.slug', $slug)
                    ->has('page.toc')
                    ->has('nav', count(DeveloperDocs::PAGES)));
        }

        $this->get('/docs')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('page.slug', 'introduction')
            ->where('previous', null)
            ->where('next.slug', 'errors'));
        $this->get('/docs/nope')->assertNotFound();
    }

    public function test_errors_page_has_a_section_for_every_problem_type()
    {
        $html = DeveloperDocs::render('errors')['html'];

        foreach (['bad-request', 'unauthenticated', 'forbidden', 'not-found', 'method-not-allowed', 'key-exists', 'version-conflict', 'merge-conflict', 'payload-too-large', 'validation-failed', 'too-many-requests', 'server-error'] as $type) {
            $this->assertStringContainsString("id=\"{$type}\"", $html);
        }
    }

    public function test_links_between_docs_stay_on_the_site_and_other_files_open_github()
    {
        $html = DeveloperDocs::render('introduction')['html'];

        $this->assertStringContainsString('href="/docs/errors"', $html);
        $this->assertStringContainsString('href="/docs/laravel"', $html);
        $this->assertStringContainsString('class="callout callout-warning"', $html);
        $this->assertStringContainsString(DeveloperDocs::REPOSITORY.'/blob/main/docs/architecture/audit.md#event-shape', DeveloperDocs::render('reference')['html']);
    }
}
