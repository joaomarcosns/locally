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

    /**
     * @param  list<array{key: string, locale: string, version: int}>  $rows
     */
    private function reviewSelected(string $decision, array $rows, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->owner)->post(route('translations.review-selected', [
            'current_team' => $this->owner->currentTeam->slug,
            'project' => $this->project->slug,
        ]), ['decision' => $decision, 'rows' => $rows]);
    }

    /**
     * @return array<string, string>
     */
    private function statuses($response): array
    {
        $all = $response->getSession()->get('inertia.flash_data')['reviewResults'] ?? [];
        // A duplicate shares its key and locale with the row that was applied; it is asserted on its own.
        $results = array_values(array_filter($all, fn (array $result) => $result['status'] !== 'duplicate'));

        return array_combine(
            array_map(fn (array $result) => $result['key'].'|'.$result['locale'], $results),
            array_column($results, 'status'),
        ) + ['count' => (string) count($all)];
    }

    public function test_selected_rows_are_approved_with_a_result_per_row()
    {
        $valid = $this->translated('pay', 'Pay', 'pt-BR', 'Pagar');
        $stale = $this->translated('cancel', 'Cancel', 'pt-BR', 'Cancelar');
        app(SaveTranslation::class)->handle($this->project, $stale, 'pt-BR', 'Cancelar já', 1, Actor::user($this->member));
        $other = app(CreateProject::class)->handle($this->owner->currentTeam, 'Other', 'en', ['pt-BR'], Actor::user($this->owner));
        $foreign = app(CreateKey::class)->handle($other, 'common', 'foreign', null, 'Foreign', Actor::user($this->owner));
        $foreign = app(SaveTranslation::class)->handle($other, $foreign, 'pt-BR', 'Estrangeiro', null, Actor::user($this->owner));
        $events = AuditEvent::count();

        $response = $this->reviewSelected('approve', [
            ['key' => $valid->id, 'locale' => 'pt-BR', 'version' => 1],
            ['key' => $stale->id, 'locale' => 'pt-BR', 'version' => 1],
            ['key' => $valid->id, 'locale' => 'pt-BR', 'version' => 1],
            ['key' => $foreign->id, 'locale' => 'pt-BR', 'version' => 1],
            ['key' => $valid->id, 'locale' => 'en', 'version' => 1],
        ])->assertSessionHasNoErrors();

        $this->assertSame([
            $valid->id.'|pt-BR' => 'approved',
            $stale->id.'|pt-BR' => 'conflict',
            $foreign->id.'|pt-BR' => 'not_found',
            $valid->id.'|en' => 'invalid',
            'count' => '5',
        ], $this->statuses($response));
        $this->assertContains('duplicate', array_column($response->getSession()->get('inertia.flash_data')['reviewResults'], 'status'));

        // The valid row changed once, with one event; the others did not change.
        $this->assertSame(['approved', 2], [$valid->fresh()->translation('pt-BR')['state'], $valid->fresh()->translation('pt-BR')['version']]);
        $this->assertSame(['draft', 2], [$stale->fresh()->translation('pt-BR')['state'], $stale->fresh()->translation('pt-BR')['version']]);
        $this->assertSame('draft', $foreign->fresh()->translation('pt-BR')['state']);
        $this->assertSame($events + 1, AuditEvent::count());
        $this->assertSame(1, AuditEvent::where('subject.id', $valid->id)->where('action', 'translation.state_changed')->count());

        // Retrying the failed row with its current version works.
        $this->assertSame('approved', $this->statuses($this->reviewSelected('approve', [
            ['key' => $stale->id, 'locale' => 'pt-BR', 'version' => 2],
        ]))[$stale->id.'|pt-BR']);
    }

    public function test_returned_rows_keep_their_text_and_leave_the_queue_until_edited()
    {
        $draft = $this->translated('pay', 'Pay', 'pt-BR', 'Pagar');
        $reviewed = app(MarkReviewed::class)->handle($this->project, $this->translated('go', 'Go', 'pt-BR', 'Ir'), 'pt-BR', 1, Actor::user($this->member));

        $response = $this->reviewSelected('return', [
            ['key' => $draft->id, 'locale' => 'pt-BR', 'version' => 1],
            ['key' => $reviewed->id, 'locale' => 'pt-BR', 'version' => 2],
        ])->assertSessionHasNoErrors();

        $this->assertSame([$draft->id.'|pt-BR' => 'returned', $reviewed->id.'|pt-BR' => 'returned', 'count' => '2'], $this->statuses($response));
        $translation = $reviewed->fresh()->translation('pt-BR');
        $this->assertSame(['Ir', 'draft', 3, $this->owner->id], [$translation['value'], $translation['state'], $translation['version'], $translation['returned_by']]);
        $event = AuditEvent::where('subject.id', $reviewed->id)->where('action', 'translation.state_changed')->where('subject_version', 3)->sole();
        $this->assertSame(['state' => ['before' => 'reviewed', 'after' => 'draft'], 'returned' => ['before' => false, 'after' => true]], $event->changes);
        $this->assertSame(1, AuditEvent::where('subject.id', $draft->id)->where('action', 'translation.state_changed')->count());

        $this->queue('pt-BR')->assertInertia(fn (Assert $page) => $page->has('keys.data', 0)->where('counts.pt-BR', 0));

        // Returning again is stale: it already left the queue.
        $this->assertSame('conflict', $this->statuses($this->reviewSelected('return', [
            ['key' => $draft->id, 'locale' => 'pt-BR', 'version' => 2],
        ]))[$draft->id.'|pt-BR']);

        // The translator's correction clears the marker and brings it back.
        app(SaveTranslation::class)->handle($this->project, $draft->fresh(), 'pt-BR', 'Pagar agora', 2, Actor::user($this->member));
        $this->assertArrayNotHasKey('returned_at', $draft->fresh()->translation('pt-BR'));
        $this->queue('pt-BR')->assertInertia(fn (Assert $page) => $page->has('keys.data', 1));
    }

    public function test_an_approval_clears_an_earlier_return()
    {
        $key = $this->translated('pay', 'Pay', 'pt-BR', 'Pagar');
        $this->reviewSelected('return', [['key' => $key->id, 'locale' => 'pt-BR', 'version' => 1]]);

        $this->approve($key, 'pt-BR', 2)->assertSessionHasNoErrors();

        $translation = $key->fresh()->translation('pt-BR');
        $this->assertSame('approved', $translation['state']);
        $this->assertArrayNotHasKey('returned_at', $translation);
    }

    public function test_members_cannot_review_selected_rows()
    {
        $key = $this->translated('pay', 'Pay', 'pt-BR', 'Pagar');

        $this->reviewSelected('approve', [['key' => $key->id, 'locale' => 'pt-BR', 'version' => 1]], $this->member)->assertForbidden();
        $this->reviewSelected('return', [['key' => $key->id, 'locale' => 'pt-BR', 'version' => 1]], $this->member)->assertForbidden();

        $this->assertSame(['draft', 1], [$key->fresh()->translation('pt-BR')['state'], $key->fresh()->translation('pt-BR')['version']]);
    }

    public function test_the_selection_is_validated()
    {
        $this->reviewSelected('publish', [])->assertSessionHasErrors(['decision', 'rows']);
        $this->reviewSelected('approve', [['key' => 'x', 'locale' => 'pt-BR']])->assertSessionHasErrors('rows.0.version');
    }
}
