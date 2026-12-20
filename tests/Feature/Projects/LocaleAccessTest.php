<?php

namespace Tests\Feature\Projects;

use App\Actions\Projects\CreateProject;
use App\Actions\Translations\CreateKey;
use App\Audit\Actor;
use App\Enums\TeamRole;
use App\Models\AuditEvent;
use App\Models\Project;
use App\Models\TranslationKey;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\RefreshMongoDatabase;
use Tests\TestCase;

class LocaleAccessTest extends TestCase
{
    use RefreshMongoDatabase;

    private User $owner;

    private User $member;

    private Project $project;

    private TranslationKey $key;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->member = User::factory()->create(['name' => 'Ana']);
        $this->owner->currentTeam->addMember($this->member, TeamRole::Member);
        $this->project = app(CreateProject::class)->handle(
            $this->owner->currentTeam, 'Checkout', 'en', ['pt-BR', 'es'], Actor::user($this->owner),
        );
        $this->key = app(CreateKey::class)->handle($this->project, 'checkout', 'pay', null, 'Pay', Actor::user($this->owner));
    }

    /** @return array{current_team: string, project: string} */
    private function params(): array
    {
        return ['current_team' => $this->owner->currentTeam->slug, 'project' => $this->project->slug];
    }

    private function limit(array $body, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->owner)->put(
            route('projects.locale-access', [...$this->params(), 'member' => $this->member->id]),
            [...$body, 'version' => $this->project->fresh()->version],
        );
    }

    private function save(string $locale, string $value, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->member)->put(
            route('translations.update', [...$this->params(), 'key' => $this->key->id, 'locale' => $locale]),
            ['value' => $value, 'version' => $this->key->fresh()->translation($locale)['version'] ?? null],
        );
    }

    public function test_a_limited_member_edits_only_their_languages()
    {
        $this->limit(['locales' => ['es']], $this->member)->assertForbidden();
        $this->limit(['locales' => ['es']])->assertSessionHasNoErrors();

        $this->save('pt-BR', 'Pagar')->assertForbidden();
        $this->save('en', 'Pay now')->assertForbidden();
        $this->save('es', 'Pagar')->assertSessionHasNoErrors();
        $this->save('pt-BR', 'Pagar', $this->owner)->assertSessionHasNoErrors();

        $this->actingAs($this->member)->get(route('projects.show', $this->params()))
            ->assertInertia(fn (Assert $page) => $page->where('editableLocales', ['es']));

        $event = AuditEvent::where('action', 'project.locale_access_changed')->sole();
        $this->assertSame(['type' => 'project_member', 'id' => $this->member->id, 'label' => 'Ana'], $event->subject);
        $this->assertSame(['before' => null, 'after' => ['es']], $event->changes['locales']);
    }

    public function test_all_languages_lifts_the_limit_and_the_settings_list_members_only()
    {
        $this->limit(['locales' => ['es']]);
        $this->limit(['all' => true, 'locales' => ['es']])->assertSessionHasNoErrors();
        $this->save('pt-BR', 'Pagar')->assertSessionHasNoErrors();
        $this->limit(['locales' => ['fr']])->assertSessionHasErrors('locales');

        $this->actingAs($this->owner)->get(route('projects.settings', $this->params()))
            ->assertInertia(fn (Assert $page) => $page->where('members', [['id' => $this->member->id, 'name' => 'Ana', 'locales' => null]]));
    }
}
