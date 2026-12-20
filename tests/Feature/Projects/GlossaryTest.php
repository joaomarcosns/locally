<?php

namespace Tests\Feature\Projects;

use App\Actions\Projects\CreateProject;
use App\Actions\Translations\ApproveTranslation;
use App\Actions\Translations\CreateKey;
use App\Ai\AiClient;
use App\Audit\Actor;
use App\Enums\TeamRole;
use App\Models\AuditEvent;
use App\Models\GlossaryTerm;
use App\Models\Project;
use App\Models\TranslationKey;
use App\Models\User;
use Tests\RefreshMongoDatabase;
use Tests\TestCase;

class GlossaryTest extends TestCase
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

    private function addTerm(string $term, array $translations = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->owner)->post(route('glossary.store', $this->params()), ['term' => $term, 'translations' => $translations]);
    }

    public function test_owners_manage_terms_and_each_change_is_audited()
    {
        $member = User::factory()->create();
        $this->owner->currentTeam->addMember($member, TeamRole::Member);

        $this->addTerm('Cart', ['pt-BR' => 'Carrinho'], $member)->assertForbidden();
        $this->addTerm('Cart', ['pt-BR' => 'Carrinho', 'fr' => 'Panier'])->assertSessionHasErrors('term');
        $this->addTerm('Cart', ['pt-BR' => 'Carrinho'])->assertSessionHasNoErrors();
        $this->addTerm('Cart')->assertSessionHasErrors('term');
        $this->actingAs($member)->get(route('projects.glossary', $this->params()))->assertOk();

        $term = GlossaryTerm::sole();
        $this->actingAs($this->owner)->delete(route('glossary.destroy', [...$this->params(), 'term' => $term->id]))->assertSessionHasNoErrors();

        $this->assertSame(0, GlossaryTerm::count());
        $this->assertSame(['glossary.term_added', 'glossary.term_removed'], AuditEvent::where('action', 'like', 'glossary.%')->orderBy('occurred_at')->pluck('action')->all());
    }

    public function test_the_key_panel_gets_matching_terms_and_approved_memory()
    {
        $actor = Actor::user($this->owner);
        $this->addTerm('cart', ['pt-BR' => 'carrinho']);
        $this->addTerm('Locally');
        $other = app(CreateProject::class)->handle($this->owner->currentTeam, 'Shop', 'en', ['pt-BR'], $actor);
        $done = app(CreateKey::class)->handle($other, 'shop', 'empty', null, 'Your cart is empty', $actor, ['pt-BR' => 'Seu carrinho está vazio']);
        app(ApproveTranslation::class)->handle($other, $done, 'pt-BR', 1, null, $actor);
        $near = app(CreateKey::class)->handle($other, 'shop', 'near', null, 'Your cart is empty now', $actor, ['pt-BR' => 'Seu carrinho está vazio agora']);
        app(ApproveTranslation::class)->handle($other, $near, 'pt-BR', 1, null, $actor);
        app(CreateKey::class)->handle($other, 'shop', 'draft', null, 'Your cart is empty', $actor, ['pt-BR' => 'Rascunho']);
        $key = app(CreateKey::class)->handle($this->project, 'checkout', 'empty', null, 'Your cart is empty', $actor);

        $this->actingAs($this->owner)->getJson(route('keys.context', [...$this->params(), 'key' => $key->id, 'locale' => 'pt-BR']))
            ->assertOk()
            ->assertExactJson([
                'glossary' => [['term' => 'cart', 'translation' => 'carrinho', 'note' => null]],
                'memory' => [
                    ['value' => 'Seu carrinho está vazio', 'project' => 'Shop', 'key' => 'shop:empty', 'score' => 100],
                    ['value' => 'Seu carrinho está vazio agora', 'project' => 'Shop', 'key' => 'shop:near', 'score' => 81],
                ],
            ]);
    }

    public function test_ai_prompts_carry_the_glossary()
    {
        config(['services.anthropic.key' => 'test-key']);
        $this->addTerm('cart', ['pt-BR' => 'carrinho']);
        $this->mock(AiClient::class, fn ($mock) => $mock->shouldReceive('json')->once()
            ->withArgs(fn ($provider, string $system, string $prompt) => str_contains($prompt, '"cart" → pt-BR: carrinho'))
            ->andReturn('{"pt-BR": "Ver carrinho"}'));

        $this->actingAs($this->owner)->postJson(route('keys.suggest', $this->params()), ['value' => 'View cart', 'locales' => ['pt-BR']])
            ->assertOk()
            ->assertJsonPath('translations.pt-BR', 'Ver carrinho');
        $this->assertSame(0, TranslationKey::count());
    }

    public function test_terms_are_edited_in_place_with_a_version_check()
    {
        $this->addTerm('Cart', ['pt-BR' => 'Carrinho']);
        $this->addTerm('Card');
        $term = GlossaryTerm::where('term', 'Cart')->sole();
        $edit = fn (array $data, int $version) => $this->actingAs($this->owner)->put(
            route('glossary.update', [...$this->params(), 'term' => $term->id]),
            ['term' => 'Cart', 'translations' => [], 'note' => null, ...$data, 'version' => $version],
        );

        $edit(['term' => 'Basket', 'translations' => ['pt-BR' => 'Cesta'], 'note' => 'UK English'], 1)->assertSessionHasNoErrors();
        $edit(['term' => 'Bag'], 1)->assertSessionHasErrors('term');
        $edit(['term' => 'Card'], 2)->assertSessionHasErrors('term');

        $term->refresh();
        $this->assertSame(['Basket', ['pt-BR' => 'Cesta'], 'UK English', 2], [$term->term, $term->translations, $term->note, $term->version]);
        $this->assertSame(['before' => 'Carrinho', 'after' => 'Cesta'], [
            'before' => AuditEvent::where('action', 'glossary.term_updated')->sole()->changes['translations']['before']['pt-BR'],
            'after' => AuditEvent::where('action', 'glossary.term_updated')->sole()->changes['translations']['after']['pt-BR'],
        ]);
    }
}
