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

/**
 * The API calls the Figma plugin (packages/figma) makes, so a change here that would break it fails a PHP test too.
 */
class FigmaExchangeApiTest extends TestCase
{
    use RefreshMongoDatabase;

    private User $owner;

    private Project $project;

    /** @var array<string, string> */
    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->project = app(CreateProject::class)->handle(
            $this->owner->currentTeam, 'Checkout', 'en', ['pt-BR', 'es'], Actor::user($this->owner),
        );
        [, $plain] = app(CreateApiToken::class)->handle(
            $this->project, 'Figma', ['translations:read', 'translations:write'], Actor::user($this->owner),
        );
        $this->headers = ['Authorization' => "Bearer {$plain}"];
    }

    private function url(string $path = ''): string
    {
        return "/api/v1/projects/{$this->project->slug}{$path}";
    }

    /**
     * @return array<string, mixed>
     */
    private function layer(string $key, string $text): array
    {
        return ['namespace' => 'figma', 'key' => $key, 'tags' => ['figma'], 'translations' => ['en' => $text]];
    }

    public function test_a_rerun_of_the_import_gets_a_conflict_instead_of_a_duplicate_key()
    {
        $this->postJson($this->url('/keys'), $this->layer('cancel', 'Cancel'), $this->headers)
            ->assertCreated()
            ->assertJsonPath('data.id', 'figma:cancel')
            ->assertJsonPath('data.tags', ['figma'])
            ->assertJsonPath('data.translations.en.value', 'Cancel')
            ->assertJsonPath('data.translations.en.state', 'approved');

        $this->postJson($this->url('/keys'), $this->layer('cancel', 'Cancel'), $this->headers)
            ->assertStatus(409)
            ->assertJsonPath('status', 409);

        $this->assertSame(1, TranslationKey::where('project_id', $this->project->id)->where('key', 'cancel')->count());
        $this->assertSame(1, AuditEvent::where('action', 'key.created')->count());
    }

    public function test_an_unknown_key_is_404_so_the_plugin_knows_to_create_it()
    {
        $this->getJson($this->url('/keys/'.rawurlencode('figma:pay_now')), $this->headers)->assertNotFound();
    }

    public function test_a_changed_layer_text_is_version_checked_and_a_stale_one_is_not_written()
    {
        app(CreateKey::class)->handle($this->project, 'figma', 'pay_now', null, 'Pay now', Actor::user($this->owner));
        $url = $this->url('/keys/'.rawurlencode('figma:pay_now').'/translations/en');

        $this->putJson($url, ['value' => 'Pay today', 'expected_version' => 1], $this->headers)
            ->assertOk()
            ->assertJsonPath('data.translations.en.value', 'Pay today')
            ->assertJsonPath('data.translations.en.version', 2);

        // The plugin previewed at version 1; someone saved since.
        $this->putJson($url, ['value' => 'Pay securely', 'expected_version' => 1], $this->headers)
            ->assertStatus(409)
            ->assertJsonPath('current.translations.en.value', 'Pay today');

        $this->assertSame('Pay today', TranslationKey::where('key', 'pay_now')->sole()->translation('en')['value']);
        $this->assertSame(1, AuditEvent::where('action', 'translation.updated')->where('subject.locale', 'en')->count());
    }

    public function test_the_copy_texts_leave_absent_translations_out()
    {
        $actor = Actor::user($this->owner);
        app(CreateKey::class)->handle($this->project, 'figma', 'cancel', null, 'Cancel', $actor, ['pt-BR' => 'Cancelar']);
        app(CreateKey::class)->handle($this->project, 'figma', 'pay_now', null, 'Pay now', $actor);
        $key = TranslationKey::where('key', 'cancel')->sole();
        TranslationKey::where('_id', $key->id)->update(['translations.pt-BR.state' => 'approved']);

        $response = $this->get($this->url('/locales/pt-BR/translations?format=json-flat&fallback=false'), $this->headers)->assertOk();
        $this->assertSame(['figma:cancel' => 'Cancelar'], $response->json());

        // No Spanish text at all: no base text in its place either, so the plugin can report what is missing.
        $response = $this->get($this->url('/locales/es/translations?format=json-flat&fallback=false'), $this->headers)->assertOk();
        $this->assertSame([], (array) $response->json());
    }

    public function test_the_plugin_sandbox_can_call_the_api_across_origins()
    {
        // Figma plugins run with the origin "null" and send the token in a header.
        $this->call('OPTIONS', $this->url('/keys'), server: [
            'HTTP_ORIGIN' => 'null',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'PUT',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization,content-type',
        ])
            ->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', '*');
    }
}
