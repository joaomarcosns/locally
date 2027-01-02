<?php

namespace Tests\Feature\Projects;

use App\Actions\ApiTokens\CreateApiToken;
use App\Actions\Projects\CreateProject;
use App\Actions\Translations\CreateKey;
use App\Audit\Actor;
use App\Models\AuditEvent;
use App\Models\Project;
use App\Models\TranslationKey;
use App\Models\User;
use App\Support\TranslationChecks;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\RefreshMongoDatabase;
use Tests\TestCase;

class LengthLimitTest extends TestCase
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
    }

    /** @return array{current_team: string, project: string} */
    private function params(): array
    {
        return ['current_team' => $this->owner->currentTeam->slug, 'project' => $this->project->slug];
    }

    private function addKey(string $base, ?string $target = null, ?int $maxLength = null, string $key = 'button.pay'): TranslationKey
    {
        return app(CreateKey::class)->handle(
            $this->project, 'checkout', $key, null, $base, Actor::user($this->owner),
            $target === null ? [] : ['pt-BR' => $target], $maxLength,
        );
    }

    /** @param array<string, mixed> $body */
    private function patchKey(TranslationKey $key, array $body)
    {
        return $this->actingAs($this->owner)->patch(route('keys.update', [...$this->params(), 'key' => $key->id]), $body);
    }

    /** @return array<string, string> */
    private function apiAuth(): array
    {
        [, $plain] = app(CreateApiToken::class)->handle($this->project, 'CI', ['translations:read', 'translations:write'], Actor::user($this->owner));

        return ['Authorization' => "Bearer {$plain}"];
    }

    /** @param callable(Assert): mixed $assert */
    private function assertEditor(callable $assert): void
    {
        $this->actingAs($this->owner)->get(route('projects.show', [...$this->params(), 'locale' => 'pt-BR']))->assertInertia($assert);
    }

    public function test_owners_set_platform_limits_and_clear_them_with_an_audit_event()
    {
        $key = $this->addKey('Pay', maxLength: 20);

        $this->patchKey($key, ['max_length' => 20, 'length_limits' => ['ios' => '10', 'android' => null, 'web' => 5], 'version' => 1])
            ->assertSessionHasNoErrors();

        $this->assertSame(['ios' => 10, 'web' => 5], (array) $key->fresh()->length_limits);
        $event = AuditEvent::where('action', 'key.updated')->sole();
        $this->assertSame(['before' => null, 'after' => ['ios' => 10, 'web' => 5]], $event->changes['length_limits']);
        $this->assertArrayNotHasKey('max_length', $event->changes);

        // Every platform left empty clears them; the legacy max_length stays.
        $this->patchKey($key, ['max_length' => 20, 'length_limits' => ['ios' => null, 'android' => null, 'web' => null], 'version' => 2])
            ->assertSessionHasNoErrors();

        $key = $key->fresh();
        $this->assertNull($key->length_limits);
        $this->assertSame(20, $key->max_length);
        $this->assertSame(['ios' => 20, 'android' => 20, 'web' => 20], $key->lengthLimits());
        $this->assertSame(
            ['before' => ['ios' => 10, 'web' => 5], 'after' => null],
            AuditEvent::where('action', 'key.updated')->orderByDesc('_id')->first()->changes['length_limits'],
        );
    }

    public function test_limits_must_be_positive_and_name_a_known_platform()
    {
        $key = $this->addKey('Pay');

        $this->patchKey($key, ['length_limits' => ['ios' => 0], 'version' => 1])->assertSessionHasErrors('length_limits.ios');
        $this->patchKey($key, ['length_limits' => ['watch' => 5], 'version' => 1])->assertSessionHasErrors('length_limits');
        $this->assertSame(1, $key->fresh()->version);
    }

    public function test_a_web_save_without_platform_limits_keeps_them()
    {
        $key = $this->addKey('Pay');
        $this->patchKey($key, ['length_limits' => ['android' => 12], 'version' => 1])->assertSessionHasNoErrors();

        $this->patchKey($key, ['description' => 'Payment button.', 'version' => 2])->assertSessionHasNoErrors();

        $key = $key->fresh();
        $this->assertSame(['Payment button.', ['android' => 12]], [$key->description, (array) $key->length_limits]);
    }

    public function test_the_editor_warns_against_the_strictest_limit_naming_every_tied_platform()
    {
        $key = $this->addKey('Pay now.', 'Pagar agora.', maxLength: 20);
        $this->patchKey($key, ['max_length' => 20, 'length_limits' => ['ios' => 8, 'android' => 8], 'version' => 1]);

        $this->assertEditor(fn (Assert $page) => $page
            ->where('keys.data.0.length_limit', ['limit' => 8, 'platforms' => ['ios', 'android']])
            ->where('keys.data.0.length_limits', ['ios' => 8, 'android' => 8, 'web' => null])
            ->where('keys.data.0.checks', ['too_long']));
    }

    public function test_a_legacy_key_applies_max_length_on_every_platform()
    {
        $this->addKey('Pay now.', 'Pagar agora.', maxLength: 5);

        $this->assertEditor(fn (Assert $page) => $page
            ->where('keys.data.0.length_limit', ['limit' => 5, 'platforms' => ['ios', 'android', 'web']])
            ->where('keys.data.0.length_limits', ['ios' => null, 'android' => null, 'web' => null])
            ->where('keys.data.0.checks', ['too_long']));
    }

    public function test_a_key_without_limits_has_no_length_warning()
    {
        $this->addKey('Pay now.', 'Pagar agora.');

        $this->assertEditor(fn (Assert $page) => $page->where('keys.data.0.length_limit', null)->where('keys.data.0.checks', []));
    }

    public function test_length_counts_characters_not_bytes()
    {
        $key = $this->addKey('Pay', 'Ação🎉', maxLength: 5);

        // "Ação🎉" is 5 characters and 10 bytes.
        $this->assertEditor(fn (Assert $page) => $page->where('keys.data.0.checks', []));
        $this->assertFalse(TranslationChecks::exceeds('Ação🎉', 5));
        $this->assertTrue(TranslationChecks::exceeds('Ação🎉!', 5));

        $this->patchKey($key, ['max_length' => 5, 'length_limits' => ['web' => 4], 'version' => 1]);
        $this->assertEditor(fn (Assert $page) => $page
            ->where('keys.data.0.length_limit', ['limit' => 4, 'platforms' => ['web']])
            ->where('keys.data.0.checks', ['too_long']));
    }

    public function test_exports_report_the_target_platform_limit_without_changing_the_text()
    {
        // 11 characters: fits iOS (20), not Android (5) or web (8, from max_length).
        $key = $this->addKey('Pagar agora', maxLength: 8);
        $this->addKey('OK', maxLength: 8, key: 'button.ok');
        $this->patchKey($key, ['max_length' => 8, 'length_limits' => ['ios' => 20, 'android' => 5], 'version' => 1])->assertSessionHasNoErrors();
        $api = $this->apiAuth();

        $expected = [
            'apple-strings' => null,
            'android-xml' => '1',
            'json' => '1',
            'json-flat' => '1',
            'xliff' => null,
            'arb' => null,
            'po' => null,
        ];

        foreach ($expected as $format => $count) {
            $web = $this->actingAs($this->owner)->get(route('projects.export', [...$this->params(), 'locale' => 'en', 'format' => $format]));
            $apiResponse = $this->get("/api/v1/projects/{$this->project->slug}/locales/en/translations?format={$format}", $api);

            foreach ([$web, $apiResponse] as $response) {
                $response->assertOk();
                $this->assertSame($count, $response->headers->get('X-Locally-Length-Violations'), $format);
                $this->assertSame($count === null ? null : 'checkout:button.pay', $response->headers->get('X-Locally-Length-Violation-Keys'), $format);
            }

            // Parity: the same file from both, with the full text.
            $this->assertSame($web->streamedContent(), $apiResponse->getContent(), $format);
            $this->assertStringContainsString('Pagar agora', $apiResponse->getContent(), $format);
        }
    }

    public function test_api_metadata_updates_are_scoped_and_keep_platform_limits()
    {
        $this->addKey('Pay', maxLength: 20);
        $url = "/api/v1/projects/{$this->project->slug}/keys/".rawurlencode('checkout:button.pay');
        $api = $this->apiAuth();

        $this->patchJson($url, ['length_limits' => ['ios' => 12, 'web' => 30], 'expected_version' => 1], $api)
            ->assertOk()
            ->assertJsonPath('data.length_limits', ['ios' => 12, 'web' => 30])
            ->assertJsonPath('data.max_length', 20);

        // A patch that leaves length_limits out keeps them.
        $this->patchJson($url, ['description' => 'Payment button.', 'max_length' => null, 'expected_version' => 2], $api)
            ->assertOk()
            ->assertJsonPath('data.length_limits', ['ios' => 12, 'web' => 30])
            ->assertJsonPath('data.max_length', null);

        $this->patchJson($url, ['length_limits' => ['ios' => -1, 'tv' => 3], 'expected_version' => 3], $api)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['length_limits', 'length_limits.ios']);

        $this->patchJson($url, ['length_limits' => null, 'expected_version' => 3], $api)
            ->assertOk()
            ->assertJsonPath('data.length_limits', [])
            ->assertJsonPath('data.description', 'Payment button.');
    }

    public function test_deleting_and_restoring_a_key_keeps_its_platform_limits()
    {
        $key = $this->addKey('Pay');
        $this->patchKey($key, ['length_limits' => ['android' => 9], 'version' => 1])->assertSessionHasNoErrors();

        $this->actingAs($this->owner)->delete(route('keys.destroy', [...$this->params(), 'key' => $key->id]))->assertSessionHasNoErrors();
        $event = AuditEvent::where('action', 'key.deleted')->sole();
        $this->assertSame(['android' => 9], $event->changes['length_limits']['before']);

        $this->actingAs($this->owner)->post(route('keys.restore', [...$this->params(), 'event' => $event->id]))->assertSessionHasNoErrors();
        $this->assertSame(['android' => 9], (array) TranslationKey::where('key', 'button.pay')->sole()->length_limits);
    }
}
