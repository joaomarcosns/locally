<?php

namespace Tests\Feature\Projects;

use App\Actions\Projects\CreateProject;
use App\Actions\Translations\CreateKey;
use App\Actions\Translations\SaveTranslation;
use App\Audit\Actor;
use App\Models\AuditEvent;
use App\Models\Project;
use App\Models\TranslationKey;
use App\Models\User;
use Tests\RefreshMongoDatabase;
use Tests\TestCase;

class KeyHistoryTest extends TestCase
{
    use RefreshMongoDatabase;

    private User $owner;

    private Project $project;

    private TranslationKey $key;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create(['name' => 'Ana']);
        $this->project = app(CreateProject::class)->handle(
            $this->owner->currentTeam, 'Checkout', 'en', ['pt-BR'], Actor::user($this->owner),
        );
        $this->key = app(CreateKey::class)->handle($this->project, 'checkout', 'button.pay', null, 'Pay', Actor::user($this->owner));
        $this->key = app(SaveTranslation::class)->handle($this->project, $this->key, 'pt-BR', 'Pagar', null, Actor::user($this->owner));
        $this->key = app(SaveTranslation::class)->handle($this->project, $this->key, 'pt-BR', 'Pagar agora', 1, Actor::user($this->owner));
    }

    private function history(?User $as = null)
    {
        return $this->actingAs($as ?? $this->owner)->getJson(route('keys.history', [
            'current_team' => $this->owner->currentTeam->slug,
            'project' => $this->project->slug,
            'key' => $this->key->id,
        ]));
    }

    public function test_the_history_lists_the_keys_changes_newest_first()
    {
        $this->history()
            ->assertOk()
            ->assertJsonCount(3, 'events')
            ->assertJsonPath('events.0.action', 'translation.updated')
            ->assertJsonPath('events.0.changes.value', ['before' => 'Pagar', 'after' => 'Pagar agora'])
            ->assertJsonPath('events.0.actor', ['type' => 'user', 'display' => 'Ana'])
            ->assertJsonPath('events.2.action', 'key.created')
            ->assertJsonMissingPath('events.0.context');
    }

    public function test_restoring_saves_the_older_text_as_a_new_audited_change()
    {
        $this->actingAs($this->owner)->put(route('translations.update', [
            'current_team' => $this->owner->currentTeam->slug,
            'project' => $this->project->slug,
            'key' => $this->key->id,
            'locale' => 'pt-BR',
        ]), ['value' => 'Pagar', 'version' => 2])->assertSessionHasNoErrors();

        $this->assertSame('Pagar', $this->key->fresh()->translation('pt-BR')['value']);
        $this->assertSame(3, AuditEvent::where('subject.id', $this->key->id)->where('action', 'translation.updated')->count());
        $this->history()->assertJsonPath('events.0.changes.value', ['before' => 'Pagar agora', 'after' => 'Pagar']);
    }

    public function test_people_outside_the_team_cannot_read_it()
    {
        $this->history(User::factory()->create())->assertForbidden();
    }
}
