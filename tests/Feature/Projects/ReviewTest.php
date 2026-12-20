<?php

namespace Tests\Feature\Projects;

use App\Actions\Projects\CreateProject;
use App\Actions\Translations\CreateKey;
use App\Actions\Translations\MarkReviewed;
use App\Actions\Translations\SaveTranslation;
use App\Audit\Actor;
use App\Enums\TeamRole;
use App\Models\AuditEvent;
use App\Models\Project;
use App\Models\TranslationKey;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\RefreshMongoDatabase;
use Tests\TestCase;

class ReviewTest extends TestCase
{
    use RefreshMongoDatabase;

    private User $owner;

    private User $member;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->member = User::factory()->create(['name' => 'Ana Tradutora']);
        $this->owner->currentTeam->addMember($this->member, TeamRole::Member);
        $this->project = app(CreateProject::class)->handle(
            $this->owner->currentTeam, 'Checkout', 'en', ['pt-BR', 'es'], Actor::user($this->owner),
        );
    }

    private function translated(string $name, string $base, string $locale, string $value): TranslationKey
    {
        $key = app(CreateKey::class)->handle($this->project, 'common', $name, null, $base, Actor::user($this->owner));

        return app(SaveTranslation::class)->handle($this->project, $key, $locale, $value, null, Actor::user($this->member));
    }

    private function approve(TranslationKey $key, string $locale, int $version, ?string $value = null, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->owner)->post(route('translations.approve', [
            'current_team' => $this->owner->currentTeam->slug,
            'project' => $this->project->slug,
            'key' => $key->id,
            'locale' => $locale,
        ]), ['version' => $version, 'value' => $value]);
    }

    private function queue(?string $locale = null, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->owner)->get(route('projects.review', [
            'current_team' => $this->owner->currentTeam->slug,
            'project' => $this->project->slug,
            'locale' => $locale,
        ]));
    }

    public function test_the_queue_opens_on_the_language_with_most_waiting_and_names_the_translator()
    {
        $this->translated('a', 'A', 'es', 'A es');
        $this->translated('b', 'B', 'es', 'B es');
        $this->translated('c', 'C', 'pt-BR', 'C pt');

        $this->queue()->assertInertia(fn (Assert $page) => $page
            ->component('projects/review')
            ->where('targetLocale', 'es')
            ->where('counts', ['pt-BR' => 1, 'es' => 2])
            ->has('keys.data', 2)
            ->where('keys.data.0.translated_by', 'Ana Tradutora')
            ->where('canReview', true));

        $this->queue('pt-BR', $this->member)->assertInertia(fn (Assert $page) => $page
            ->has('keys.data', 1)
            ->where('canReview', false));
    }

    public function test_owners_approve_and_the_translation_leaves_the_queue()
    {
        $key = $this->translated('pay', 'Pay', 'pt-BR', 'Pagar');

        $this->approve($key, 'pt-BR', 1)->assertSessionHasNoErrors();

        $translation = $key->fresh()->translation('pt-BR');
        $this->assertSame('approved', $translation['state']);
        $this->assertSame(2, $translation['version']);
        $this->assertSame($this->owner->id, $translation['reviewed_by']);
        $this->assertSame(['before' => 'draft', 'after' => 'approved'], AuditEvent::where('action', 'translation.state_changed')->sole()->changes['state']);

        $this->queue('pt-BR')->assertInertia(fn (Assert $page) => $page->has('keys.data', 0)->where('counts.pt-BR', 0));
    }

    public function test_reviewed_translations_wait_in_the_queue_and_are_approved_from_there()
    {
        $key = $this->translated('pay', 'Pay', 'pt-BR', 'Pagar');
        $key = app(MarkReviewed::class)->handle($this->project, $key, 'pt-BR', 1, Actor::user($this->member));

        $this->queue('pt-BR')->assertInertia(fn (Assert $page) => $page->has('keys.data', 1)->where('counts.pt-BR', 1));
        $this->approve($key, 'pt-BR', 2)->assertSessionHasNoErrors();
        $this->assertSame('approved', $key->fresh()->translation('pt-BR')['state']);
    }

    public function test_a_reviewer_can_correct_the_text_while_approving()
    {
        $key = $this->translated('greet', 'Hello {name}', 'pt-BR', 'Olá {nome}');

        $this->approve($key, 'pt-BR', 1, 'Olá {name}')->assertSessionHasNoErrors();
        $this->approve($key, 'pt-BR', 2, 'Olá {name')->assertSessionHasErrors('value');

        $translation = $key->fresh()->translation('pt-BR');
        $this->assertSame(['Olá {name}', 'approved'], [$translation['value'], $translation['state']]);
        $event = AuditEvent::where('subject.locale', 'pt-BR')->where('action', 'translation.updated')->get()->last();
        $this->assertSame(['before' => 'Olá {nome}', 'after' => 'Olá {name}'], $event->changes['value']);
    }

    public function test_members_cannot_approve()
    {
        $key = $this->translated('pay', 'Pay', 'pt-BR', 'Pagar');

        $this->approve($key, 'pt-BR', 1, as: $this->member)->assertForbidden();

        $this->assertSame('draft', $key->fresh()->translation('pt-BR')['state']);
    }

    public function test_a_translation_changed_after_the_queue_was_opened_is_not_approved()
    {
        $key = $this->translated('pay', 'Pay', 'pt-BR', 'Pagar');
        app(SaveTranslation::class)->handle($this->project, $key, 'pt-BR', 'Pagar já', 1, Actor::user($this->member));

        $this->approve($key, 'pt-BR', 1)->assertSessionHasErrors('version');
        $this->assertSame('draft', $key->fresh()->translation('pt-BR')['state']);

        // Approving twice is also a conflict: it is no longer pending.
        $this->approve($key, 'pt-BR', 2)->assertSessionHasNoErrors();
        $this->approve($key, 'pt-BR', 3)->assertSessionHasErrors('version');
    }

    public function test_outdated_translations_return_to_the_queue()
    {
        $key = $this->translated('pay', 'Pay', 'pt-BR', 'Pagar');
        $this->approve($key, 'pt-BR', 1);
        app(SaveTranslation::class)->handle($this->project, $key->fresh(), 'en', 'Pay now', 1, Actor::user($this->owner));

        $this->queue('pt-BR')->assertInertia(fn (Assert $page) => $page
            ->has('keys.data', 1)
            ->where('keys.data.0.target.state', 'outdated'));

        $this->approve($key, 'pt-BR', 3)->assertSessionHasNoErrors();
        $this->assertSame('approved', $key->fresh()->translation('pt-BR')['state']);
    }

    public function test_the_base_language_is_never_reviewed()
    {
        $key = $this->translated('pay', 'Pay', 'pt-BR', 'Pagar');

        $this->approve($key, 'en', 1)->assertSessionHasErrors('value');
    }
}
