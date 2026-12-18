<?php

namespace Tests\Feature\Teams;

use App\Actions\Projects\CreateProject;
use App\Audit\Actor;
use App\Enums\TeamRole;
use App\Models\AuditEvent;
use App\Models\Team;
use App\Models\TeamAiProvider;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\RefreshMongoDatabase;
use Tests\TestCase;

class AiProviderTest extends TestCase
{
    use RefreshMongoDatabase;

    private User $owner;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.anthropic.key' => null, 'services.ollama.allowed' => true]);
        $this->owner = User::factory()->create();
        $this->team = $this->owner->currentTeam;
    }

    /** @param array<string, mixed> $data */
    private function save(string $provider, array $data, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->owner)
            ->put(route('teams.ai.update', ['team' => $this->team->slug, 'provider' => $provider]), $data);
    }

    public function test_the_key_is_stored_encrypted_and_never_shown()
    {
        $this->save('openai', ['key' => 'sk-test-abcd1234', 'active' => true])->assertSessionHasNoErrors();

        $raw = DB::connection('mongodb')->table('team_ai_providers')->first();
        $this->assertNotSame('sk-test-abcd1234', $raw->secret);
        $this->assertSame('sk-test-abcd1234', TeamAiProvider::sole()->secret);
        $this->assertSame('gpt-5-mini', TeamAiProvider::sole()->model);

        $this->actingAs($this->owner)->get(route('teams.edit', $this->team->slug))
            ->assertInertia(fn (Assert $page) => $page
                ->where('aiProviders.1.provider', 'openai')
                ->where('aiProviders.1.key_hint', '…1234')
                ->where('aiProviders.1.active', true)
                ->missing('aiProviders.1.secret'));

        $event = AuditEvent::where('action', 'ai_provider.saved')->sole();
        $this->assertSame('…1234', $event->changes['key']['after']);
        $this->assertStringNotContainsString('sk-test', json_encode($event->changes));
    }

    public function test_a_blank_key_keeps_the_saved_one_and_a_new_provider_needs_one()
    {
        $this->save('mistral', ['active' => true])->assertSessionHasErrors('key');

        $this->save('mistral', ['key' => 'first-key'])->assertSessionHasNoErrors();
        $this->save('mistral', ['key' => '', 'model' => 'mistral-small-latest', 'version' => 1])->assertSessionHasNoErrors();

        $saved = TeamAiProvider::sole();
        $this->assertSame('first-key', $saved->secret);
        $this->assertSame('mistral-small-latest', $saved->model);
        $this->assertSame(2, $saved->version);
    }

    public function test_one_provider_is_active_at_a_time()
    {
        $this->save('openai', ['key' => 'one', 'active' => true]);
        $this->save('gemini', ['key' => 'two', 'active' => true]);

        $this->assertFalse(TeamAiProvider::where('provider', 'openai')->sole()->active);
        $this->assertTrue(TeamAiProvider::where('provider', 'gemini')->sole()->active);
    }

    public function test_a_stale_version_is_a_conflict()
    {
        $this->save('openai', ['key' => 'one']);
        $this->save('openai', ['model' => 'gpt-5', 'version' => 1]);

        $this->save('openai', ['model' => 'gpt-5-nano', 'version' => 1])->assertSessionHasErrors('version');
        $this->assertSame('gpt-5', TeamAiProvider::sole()->model);
    }

    public function test_members_cannot_see_or_change_providers()
    {
        $member = User::factory()->create();
        $this->team->addMember($member, TeamRole::Member);

        $this->save('openai', ['key' => 'one'], $member)->assertForbidden();
        $this->actingAs($member)->get(route('teams.edit', $this->team->slug))
            ->assertInertia(fn (Assert $page) => $page->where('aiProviders', []));
    }

    public function test_removing_a_provider_forgets_the_key_and_is_audited()
    {
        $this->save('openai', ['key' => 'sk-test-abcd1234', 'active' => true]);

        $this->actingAs($this->owner)->delete(route('teams.ai.destroy', ['team' => $this->team->slug, 'provider' => 'openai']))
            ->assertSessionHasNoErrors();

        $this->assertSame(0, TeamAiProvider::count());
        $this->assertSame('…1234', AuditEvent::where('action', 'ai_provider.removed')->sole()->changes['key']['before']);
    }

    public function test_ollama_needs_an_address_and_can_be_turned_off()
    {
        $this->save('ollama', ['active' => true])->assertSessionHasErrors('base_url');
        $this->save('ollama', ['base_url' => 'file:///etc/passwd'])->assertSessionHasErrors('base_url');

        config(['services.ollama.allowed' => false]);
        $this->save('ollama', ['base_url' => 'http://localhost:11434'])->assertNotFound();
    }

    /**
     * @return array<string, array{string, array<string, mixed>, string, array<string, mixed>}>
     */
    public static function providers(): array
    {
        return [
            'openai' => ['openai', ['key' => 'sk-test'], 'api.openai.com/v1/chat/completions', ['choices' => [['message' => ['content' => '{"pt-BR":"Pagar agora"}']]]]],
            'mistral' => ['mistral', ['key' => 'ms-test'], 'api.mistral.ai/v1/chat/completions', ['choices' => [['message' => ['content' => '{"pt-BR":"Pagar agora"}']]]]],
            'gemini' => ['gemini', ['key' => 'g-test'], 'generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent', ['candidates' => [['content' => ['parts' => [['text' => '{"pt-BR":"Pagar agora"}']]]]]]],
            'ollama' => ['ollama', ['base_url' => 'http://ollama.test:11434/'], 'ollama.test:11434/api/chat', ['message' => ['content' => '{"pt-BR":"Pagar agora"}']]],
        ];
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  array<string, mixed>  $answer
     */
    #[DataProvider('providers')]
    public function test_suggestions_use_the_active_provider(string $provider, array $settings, string $url, array $answer)
    {
        $project = app(CreateProject::class)->handle($this->team, 'Checkout', 'en', ['pt-BR'], Actor::user($this->owner));
        $this->save($provider, [...$settings, 'active' => true])->assertSessionHasNoErrors();
        Http::fake(["*$url" => Http::response($answer)]);

        $this->actingAs($this->owner)
            ->postJson(route('keys.suggest', ['current_team' => $this->team->slug, 'project' => $project->slug]), ['key' => 'pay', 'value' => 'Pay now', 'locales' => ['pt-BR']])
            ->assertOk()
            ->assertExactJson(['translations' => ['pt-BR' => 'Pagar agora']]);

        Http::assertSent(function (Request $request) use ($url, $settings) {
            $key = $settings['key'] ?? null;

            return str_contains($request->url(), $url)
                && str_contains(json_encode($request->data()), 'Pay now')
                && ($key === null || $request->hasHeader('Authorization', "Bearer $key") || $request->hasHeader('x-goog-api-key', $key));
        });
    }
}
