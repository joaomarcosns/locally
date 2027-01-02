<?php

namespace Tests\Feature\Api\V1;

use App\Actions\ApiTokens\CreateApiToken;
use App\Actions\Projects\CreateProject;
use App\Actions\Translations\CreateKey;
use App\Audit\Actor;
use App\Models\AuditEvent;
use App\Models\Project;
use App\Models\TranslationKey;
use App\Models\User;
use Tests\RefreshMongoDatabase;
use Tests\TestCase;

class KeyMetadataApiTest extends TestCase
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
        app(CreateKey::class)->handle(
            $this->project, 'checkout', 'button.pay', 'Max 20 characters.', 'Pay now', Actor::user($this->owner),
            maxLength: 20, tags: ['mobile'],
        );
    }

    /**
     * @param  list<string>  $scopes
     * @return array<string, string>
     */
    private function auth(array $scopes = ['translations:read', 'translations:write'], ?Project $project = null): array
    {
        [, $plain] = app(CreateApiToken::class)->handle($project ?? $this->project, 'CI', $scopes, Actor::user($this->owner));

        return ['Authorization' => "Bearer {$plain}"];
    }

    private function url(string $key = 'checkout:button.pay'): string
    {
        return "/api/v1/projects/{$this->project->slug}/keys/".rawurlencode($key);
    }

    private function key(): TranslationKey
    {
        return TranslationKey::where('project_id', $this->project->id)->where('key', 'button.pay')->sole();
    }

    public function test_metadata_is_patched_with_unicode_and_read_back_through_the_encoded_key()
    {
        $headers = $this->auth();
        $description = 'Botão de pagamento — 支払う 🎉';
        $this->assertStringContainsString('%3A', $this->url());

        $this->patchJson($this->url(), ['description' => $description, 'tags' => ['web', 'critical', 'web'], 'expected_version' => 1], $headers)
            ->assertOk()
            ->assertJsonPath('data.id', 'checkout:button.pay')
            ->assertJsonPath('data.description', $description)
            ->assertJsonPath('data.tags', ['web', 'critical'])
            // Omitted fields keep their value.
            ->assertJsonPath('data.max_length', 20)
            ->assertJsonPath('data.version', 2)
            ->assertJsonPath('data.translations.en.value', 'Pay now');

        $this->getJson($this->url(), $headers)
            ->assertOk()
            ->assertJsonPath('data.description', $description)
            ->assertJsonPath('data.tags', ['web', 'critical']);

        $event = AuditEvent::where('action', 'key.updated')->sole();
        $this->assertSame('checkout:button.pay', $event->subject['label']);
        $this->assertSame(['type' => 'api_token', 'display' => 'CI'], array_intersect_key($event->actor, array_flip(['type', 'display'])));
        $this->assertSame('api', $event->context['channel']);
        $this->assertSame((string) $this->project->id, (string) $event->project_id);
        $this->assertSame(['before' => 'Max 20 characters.', 'after' => $description], $event->changes['description']);
        $this->assertSame(['before' => ['mobile'], 'after' => ['web', 'critical']], $event->changes['tags']);
        $this->assertSame(2, $event->subject_version);
        $this->assertArrayNotHasKey('max_length', $event->changes);
    }

    public function test_null_clears_a_field_and_only_sent_fields_change()
    {
        $headers = $this->auth();

        $this->patchJson($this->url(), ['max_length' => null, 'expected_version' => 1], $headers)
            ->assertOk()
            ->assertJsonPath('data.max_length', null)
            ->assertJsonPath('data.description', 'Max 20 characters.')
            ->assertJsonPath('data.tags', ['mobile']);

        $this->patchJson($this->url(), ['description' => null, 'tags' => null, 'expected_version' => 2], $headers)
            ->assertOk()
            ->assertJsonPath('data.description', null)
            ->assertJsonPath('data.tags', [])
            ->assertJsonPath('data.max_length', null);

        $this->assertSame(2, AuditEvent::where('action', 'key.updated')->count());
    }

    public function test_a_stale_version_returns_the_current_key_without_overwriting()
    {
        $headers = $this->auth();
        $this->patchJson($this->url(), ['description' => 'First writer.', 'expected_version' => 1], $headers)->assertOk();

        $this->patchJson($this->url(), ['description' => 'Second writer.', 'tags' => [], 'expected_version' => 1], $headers)
            ->assertStatus(409)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('type', url('/docs/errors#version-conflict'))
            ->assertJsonPath('current.description', 'First writer.')
            ->assertJsonPath('current.version', 2);

        $key = $this->key();
        $this->assertSame('First writer.', $key->description);
        $this->assertSame(['mobile'], $key->tags);
        $this->assertSame(2, $key->version);
        $this->assertSame(1, AuditEvent::where('action', 'key.updated')->count());
    }

    public function test_invalid_metadata_is_rejected_field_by_field()
    {
        $headers = $this->auth();

        $this->patchJson($this->url(), ['description' => 'No version.'], $headers)->assertStatus(422)->assertJsonValidationErrors('expected_version');
        $this->patchJson($this->url(), [
            'description' => str_repeat('a', 1001),
            'max_length' => 0,
            'tags' => ['Not OK'],
            'expected_version' => 1,
        ], $headers)->assertStatus(422)->assertJsonValidationErrors(['description', 'max_length', 'tags.0']);
        $this->patchJson($this->url(), ['tags' => 'mobile', 'expected_version' => 1], $headers)->assertStatus(422)->assertJsonValidationErrors('tags');
        $this->patchJson($this->url(), ['tags' => array_map(fn ($i) => "t{$i}", range(1, 21)), 'expected_version' => 1], $headers)
            ->assertStatus(422)->assertJsonValidationErrors('tags');

        $this->assertSame(1, $this->key()->version);
        $this->assertSame(0, AuditEvent::where('action', 'key.updated')->count());
    }

    public function test_read_only_and_other_project_tokens_cannot_patch()
    {
        $body = ['description' => 'Hijacked.', 'expected_version' => 1];

        $this->patchJson($this->url(), $body)->assertUnauthorized();
        $this->patchJson($this->url(), $body, $this->auth(['translations:read']))->assertForbidden();

        $other = app(CreateProject::class)->handle($this->owner->currentTeam, 'Other', 'en', [], Actor::user($this->owner));
        $this->patchJson($this->url(), $body, $this->auth(project: $other))->assertNotFound();

        $this->patchJson($this->url('checkout:missing'), $body, $this->auth())->assertNotFound();

        $this->assertSame('Max 20 characters.', $this->key()->description);
        $this->assertSame(0, AuditEvent::where('action', 'key.updated')->count());
    }
}
