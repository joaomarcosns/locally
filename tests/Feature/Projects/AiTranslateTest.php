<?php

namespace Tests\Feature\Projects;

use App\Actions\Projects\CreateProject;
use App\Actions\Translations\CreateKey;
use App\Ai\AiClient;
use App\Audit\Actor;
use App\Enums\TeamRole;
use App\Models\AuditEvent;
use App\Models\Project;
use App\Models\TranslationKey;
use App\Models\User;
use Tests\RefreshMongoDatabase;
use Tests\TestCase;

class AiTranslateTest extends TestCase
{
    use RefreshMongoDatabase;

    private User $owner;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.anthropic.key' => 'test-key']);
        $this->owner = User::factory()->create();
        $this->project = app(CreateProject::class)->handle(
            $this->owner->currentTeam, 'Checkout', 'en', ['pt-BR', 'es'], Actor::user($this->owner),
        );
        $actor = Actor::user($this->owner);
        app(CreateKey::class)->handle($this->project, 'checkout', 'back', null, 'Back', $actor, ['pt-BR' => 'Voltar']);
        app(CreateKey::class)->handle($this->project, 'checkout', 'pay', 'The pay button', 'Pay {amount}', $actor);
        app(CreateKey::class)->handle($this->project, 'checkout', 'title', null, 'Checkout', $actor);
    }

    /** @return array{current_team: string, project: string} */
    private function params(): array
    {
        return ['current_team' => $this->owner->currentTeam->slug, 'project' => $this->project->slug];
    }

    public function test_the_estimate_counts_only_missing_texts()
    {
        $this->actingAs($this->owner)->getJson(route('ai-translate.estimate', [...$this->params(), 'locale' => 'pt-BR']))
            ->assertOk()
            ->assertJsonPath('keys', 2)
            ->assertJsonPath('requests', 1);
        $this->actingAs($this->owner)->getJson(route('ai-translate.estimate', [...$this->params(), 'locale' => 'en']))
            ->assertUnprocessable();
    }

    public function test_missing_texts_become_drafts_and_bad_answers_are_skipped()
    {
        $this->mock(AiClient::class, function ($mock) {
            $mock->shouldReceive('json')->once()
                ->withArgs(fn ($provider, string $system, string $prompt, array $fields) => $fields === ['k1', 'k2']
                    && str_contains($prompt, 'Target language: pt-BR') && str_contains($prompt, 'The pay button') && ! str_contains($prompt, 'Back'))
                ->andReturn('{"k1": "Pagar {amount}", "k2": "Finalizar {"}');
        });

        // The queue runs synchronously in tests.
        $this->actingAs($this->owner)->post(route('ai-translate.store', $this->params()), ['locale' => 'pt-BR'])->assertSessionHasNoErrors();

        $pay = TranslationKey::where('key', 'pay')->sole();
        $this->assertSame(['Pagar {amount}', 'draft'], [$pay->translation('pt-BR')['value'], $pay->translation('pt-BR')['state']]);
        $this->assertNull(TranslationKey::where('key', 'title')->sole()->translation('pt-BR'));
        $this->assertSame('Voltar', TranslationKey::where('key', 'back')->sole()->translation('pt-BR')['value']);
        $this->assertSame(['translated' => 1, 'failed' => 1], collect(AuditEvent::where('action', 'translation.ai_batch_completed')->sole()->changes)->map->after->all());
    }

    public function test_members_need_access_to_the_language_and_a_provider_must_exist()
    {
        $member = User::factory()->create();
        $this->owner->currentTeam->addMember($member, TeamRole::Member);
        $this->project->update(['locale_access' => [$member->id => ['es']]]);

        $this->actingAs($member)->post(route('ai-translate.store', $this->params()), ['locale' => 'pt-BR'])->assertForbidden();

        config(['services.anthropic.key' => null]);
        $this->actingAs($this->owner)->getJson(route('ai-translate.estimate', [...$this->params(), 'locale' => 'pt-BR']))->assertNotFound();
    }
}
