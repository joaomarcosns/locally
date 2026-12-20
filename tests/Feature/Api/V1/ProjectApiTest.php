<?php

namespace Tests\Feature\Api\V1;

use App\Actions\ApiTokens\CreateApiToken;
use App\Actions\Projects\CreateProject;
use App\Actions\Translations\CreateKey;
use App\Audit\Actor;
use App\Enums\TeamRole;
use App\Models\ApiToken;
use App\Models\AuditEvent;
use App\Models\Project;
use App\Models\TranslationKey;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\RefreshMongoDatabase;
use Tests\TestCase;

class ProjectApiTest extends TestCase
{
    use RefreshMongoDatabase;

    private User $owner;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->project = app(CreateProject::class)->handle(
            $this->owner->currentTeam, 'Checkout', 'en', ['pt-BR'], Actor::user($this->owner),
        );
        app(CreateKey::class)->handle($this->project, 'checkout', 'button.pay', 'Max 20 characters.', 'Pay now', Actor::user($this->owner));
    }

    /**
     * @param  list<string>  $scopes
     * @return array<string, string>
     */
    private function auth(array $scopes = ['translations:read', 'translations:write', 'audit:read'], ?Project $project = null): array
    {
        [, $plain] = app(CreateApiToken::class)->handle($project ?? $this->project, 'CI', $scopes, Actor::user($this->owner));

        return ['Authorization' => "Bearer {$plain}"];
    }

    private function url(string $path = ''): string
    {
        return "/api/v1/projects/{$this->project->slug}{$path}";
    }

    public function test_tokens_need_to_be_valid_scoped_and_for_this_project()
    {
        $this->getJson($this->url())->assertUnauthorized()->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('type', url('/docs/errors#unauthenticated'));
        $this->getJson($this->url(), ['Authorization' => 'Bearer lcl_wrong'])->assertUnauthorized();

        $this->getJson($this->url(), $this->auth(['audit:read']))->assertForbidden()->assertJsonPath('status', 403);

        $other = app(CreateProject::class)->handle($this->owner->currentTeam, 'Other', 'en', [], Actor::user($this->owner));
        $this->getJson($this->url(), $this->auth(project: $other))->assertNotFound();

        $headers = $this->auth(['translations:read']);
        $this->getJson($this->url(), $headers)->assertOk()->assertJsonPath('data', [
            'slug' => 'checkout',
            'name' => 'Checkout',
            'base_locale' => 'en',
            'locales' => ['en', 'pt-BR'],
            'require_review' => true,
            'updated_at' => $this->project->updated_at->toIso8601ZuluString(),
        ]);
        // Only the token that got through was marked as used.
        $this->assertSame(1, ApiToken::whereNotNull('last_used_at')->count());
    }

    public function test_revoked_tokens_stop_working()
    {
        $headers = $this->auth();
        $this->actingAs($this->owner)
            ->delete(route('tokens.destroy', ['current_team' => $this->owner->currentTeam->slug, 'project' => 'checkout', 'token' => ApiToken::sole()->id]))
            ->assertRedirect();

        $this->getJson($this->url(), $headers)->assertUnauthorized();
        $this->assertSame(1, AuditEvent::where('action', 'api_token.revoked')->count());
    }

    public function test_the_tokens_page_creates_a_token_shown_once_and_stores_only_its_hash()
    {
        $params = ['current_team' => $this->owner->currentTeam->slug, 'project' => 'checkout'];

        $response = $this->actingAs($this->owner)
            ->post(route('tokens.store', $params), ['name' => 'GitHub Actions', 'scopes' => ['translations:read']])
            ->assertRedirect();

        $plain = $response->getSession()->get('inertia.flash_data')['newToken'] ?? null;
        $this->assertStringStartsWith('lcl_', $plain);

        $token = ApiToken::sole();
        $this->assertSame(ApiToken::hash($plain), $token->token_hash);
        $this->assertArrayNotHasKey('token_hash', $token->toArray());
        $event = AuditEvent::where('action', 'api_token.created')->sole();
        $this->assertStringNotContainsString($plain, json_encode($event->changes));

        $member = User::factory()->create();
        $this->owner->currentTeam->addMember($member, TeamRole::Member);
        $this->actingAs($member)->get(route('projects.tokens', $params))->assertForbidden();
    }

    public function test_export_returns_files_and_answers_304_for_a_known_etag()
    {
        $headers = $this->auth(['translations:read']);

        $response = $this->get($this->url('/locales/pt-BR/translations'), $headers)->assertOk();
        // No pt-BR text yet: the base text stands in.
        $this->assertSame(['checkout' => ['button' => ['pay' => 'Pay now']]], json_decode($response->getContent(), true));

        $this->get($this->url('/locales/pt-BR/translations?fallback=false&format=json-flat'), $headers)->assertOk()->assertContent("{}\n");
        $this->get($this->url('/locales/pt-BR/translations'), [...$headers, 'If-None-Match' => $response->headers->get('ETag')])->assertStatus(304);
        $this->get($this->url('/locales/fr/translations'), $headers)->assertNotFound();
    }

    public function test_keys_are_listed_with_filters_and_cursor_pages()
    {
        foreach (['a', 'b', 'c'] as $name) {
            app(CreateKey::class)->handle($this->project, 'common', $name, null, strtoupper($name), Actor::user($this->owner));
        }
        $headers = $this->auth(['translations:read']);

        $first = $this->getJson($this->url('/keys?namespace=common&limit=2'), $headers)->assertOk();
        $this->assertSame(['common:a', 'common:b'], array_column($first->json('data'), 'id'));

        $second = $this->getJson($this->url('/keys?namespace=common&limit=2&cursor='.$first->json('next_cursor')), $headers)->assertOk();
        $this->assertSame(['common:c'], array_column($second->json('data'), 'id'));
        $this->assertNull($second->json('next_cursor'));

        $this->getJson($this->url('/keys?q=pay+now'), $headers)->assertJsonCount(1, 'data');
        $this->getJson($this->url('/keys?missing=pt-BR'), $headers)->assertJsonCount(4, 'data');
        $this->getJson($this->url('/keys?cursor=nope'), $headers)->assertStatus(400);

        $this->getJson($this->url('/keys/'.rawurlencode('checkout:button.pay')), $headers)
            ->assertOk()
            ->assertJsonPath('data.description', 'Max 20 characters.')
            ->assertJsonPath('data.translations.en.state', 'approved');
    }

    public function test_keys_are_created_and_translations_updated_with_version_checks()
    {
        $headers = $this->auth(['translations:write', 'translations:read']);

        $this->postJson($this->url('/keys'), ['namespace' => 'checkout', 'key' => 'button.retry', 'max_length' => 20, 'translations' => ['en' => 'Try again', 'pt-BR' => 'Tentar de novo']], $headers)
            ->assertCreated()
            ->assertJsonPath('data.max_length', 20)
            ->assertJsonPath('data.translations.pt-BR.state', 'draft');
        $this->postJson($this->url('/keys'), ['namespace' => 'checkout', 'key' => 'button.retry'], $headers)
            ->assertStatus(409)
            ->assertJsonPath('type', url('/docs/errors#key-exists'));

        $url = $this->url('/keys/'.rawurlencode('checkout:button.pay').'/translations/pt-BR');
        $this->putJson($url, ['value' => 'Pagar agora', 'expected_version' => null], $headers)
            ->assertOk()
            ->assertJsonPath('data.translations.pt-BR.version', 1);

        // A second writer that read before the first write gets the current key back, not an overwrite.
        $this->putJson($url, ['value' => 'Pagar já', 'expected_version' => null], $headers)
            ->assertStatus(409)
            ->assertJsonPath('type', url('/docs/errors#version-conflict'))
            ->assertJsonPath('current.translations.pt-BR.value', 'Pagar agora');

        $this->putJson($url, ['value' => '{broken', 'expected_version' => 1], $headers)->assertStatus(422)->assertJsonValidationErrors('value');
        $this->putJson($url, ['value' => 'Pagar'], $headers)->assertStatus(422);

        $event = AuditEvent::where('action', 'translation.updated')->where('subject.locale', 'pt-BR')->where('subject.label', 'checkout:button.pay')->sole();
        $this->assertSame(['type' => 'api_token', 'display' => 'CI'], array_intersect_key($event->actor, array_flip(['type', 'display'])));
        $this->assertSame('api', $event->context['channel']);
    }

    public function test_imports_run_through_the_api()
    {
        Storage::fake('local');
        $headers = $this->auth(['translations:write']);

        $response = $this->post($this->url('/imports'), [
            'file' => UploadedFile::fake()->createWithContent('en.json', json_encode(['title' => 'Checkout'])),
            'locale' => 'en',
            'format' => 'json',
            'namespace' => 'shop',
        ], [...$headers, 'Accept' => 'application/json'])->assertStatus(202);

        $this->getJson($this->url('/imports/'.$response->json('data.id')), $headers)
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.counts.created', 1);
        $this->assertTrue(TranslationKey::where('namespace', 'shop')->where('key', 'title')->exists());
    }

    public function test_audit_events_are_listed_newest_first_without_ip_addresses()
    {
        $headers = $this->auth(['audit:read']);

        $response = $this->getJson($this->url('/audit-events?limit=1'), $headers)->assertOk();
        $this->assertSame('api_token.created', $response->json('data.0.action'));
        $this->assertArrayNotHasKey('ip', $response->json('data.0.context'));

        $this->getJson($this->url('/audit-events?action=key.created'), $headers)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.subject.label', 'checkout:button.pay');
    }

    public function test_requests_are_rate_limited_per_token()
    {
        config(['services.api.rate_limit' => 2]);
        $headers = $this->auth(['translations:read']);

        $this->getJson($this->url(), $headers)->assertOk();
        $this->getJson($this->url(), $headers)->assertOk();
        $this->getJson($this->url(), $headers)->assertStatus(429)->assertHeader('Retry-After');
    }

    public function test_keys_are_tagged_deleted_and_restored_with_their_own_scope()
    {
        $writer = $this->auth(['translations:write', 'translations:read']);
        $this->postJson($this->url('/keys'), ['namespace' => 'checkout', 'key' => 'button.retry', 'tags' => ['mobile', 'critical'], 'translations' => ['en' => 'Try again']], $writer)
            ->assertCreated()
            ->assertJsonPath('data.tags', ['mobile', 'critical']);
        $this->postJson($this->url('/keys'), ['key' => 'bad', 'tags' => ['Not OK']], $writer)->assertStatus(422);
        $this->getJson($this->url('/keys?tag[]=mobile&tag[]=critical'), $writer)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', 'checkout:button.retry');
        $this->getJson($this->url('/keys?tag[]=mobile&tag[]=web'), $writer)->assertJsonCount(0, 'data');

        $key = rawurlencode('checkout:button.retry');
        $id = TranslationKey::where('key', 'button.retry')->value('_id');
        $this->deleteJson($this->url("/keys/{$key}"), [], $writer)->assertForbidden();

        $deleter = $this->auth(['keys:delete']);
        $this->deleteJson($this->url("/keys/{$key}"), [], $deleter)->assertNoContent();
        $this->assertFalse(TranslationKey::where('key', 'button.retry')->exists());

        $this->postJson($this->url("/keys/{$key}/restore"), [], $deleter)
            ->assertCreated()
            ->assertJsonPath('data.tags', ['mobile', 'critical'])
            ->assertJsonPath('data.translations.en.value', 'Try again');
        $this->assertSame((string) $id, (string) TranslationKey::where('key', 'button.retry')->value('_id'));
        $this->assertSame(1, AuditEvent::where('action', 'key.restored')->count());

        $this->postJson($this->url("/keys/{$key}/restore"), [], $deleter)->assertStatus(409);
        $this->postJson($this->url('/keys/'.rawurlencode('checkout:never').'/restore'), [], $deleter)->assertNotFound();
    }

    public function test_tokens_mark_drafts_reviewed_but_never_approve()
    {
        $headers = $this->auth(['translations:write', 'translations:read']);
        $key = rawurlencode('checkout:button.pay');
        $this->putJson($this->url("/keys/{$key}/translations/pt-BR"), ['value' => 'Pagar agora', 'expected_version' => null], $headers)->assertOk();
        $state = $this->url("/keys/{$key}/translations/pt-BR/state");

        $this->postJson($state, ['state' => 'approved', 'expected_version' => 1], $headers)->assertStatus(422)->assertJsonValidationErrors('state');
        $this->postJson($state, ['state' => 'reviewed', 'expected_version' => 1], $headers)
            ->assertOk()
            ->assertJsonPath('data.translations.pt-BR.state', 'reviewed')
            ->assertJsonPath('data.translations.pt-BR.version', 2);
        $this->postJson($state, ['state' => 'reviewed', 'expected_version' => 2], $headers)->assertStatus(409)->assertJsonPath('current.translations.pt-BR.state', 'reviewed');
        $this->postJson($this->url("/keys/{$key}/translations/en/state"), ['state' => 'reviewed', 'expected_version' => 1], $headers)->assertStatus(422);

        $event = AuditEvent::where('action', 'translation.state_changed')->sole();
        $this->assertSame(['before' => 'draft', 'after' => 'reviewed'], $event->changes['state']);
        $this->getJson($this->url('/keys?state=pt-BR:reviewed'), $headers)->assertJsonCount(1, 'data');

        // A new source text makes the reviewed translation outdated, like an approved one.
        $this->putJson($this->url("/keys/{$key}/translations/en"), ['value' => 'Pay', 'expected_version' => 1], $headers)->assertOk()
            ->assertJsonPath('data.translations.pt-BR.state', 'outdated');
    }
}
