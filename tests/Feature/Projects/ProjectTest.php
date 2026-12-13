<?php

namespace Tests\Feature\Projects;

use App\Actions\Projects\UpdateProject;
use App\Audit\Actor;
use App\Enums\TeamRole;
use App\Exceptions\VersionConflict;
use App\Models\AuditEvent;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;
use LogicException;
use Tests\RefreshMongoDatabase;
use Tests\TestCase;

class ProjectTest extends TestCase
{
    use RefreshMongoDatabase;

    private function createProject(User $user, array $data = []): Project
    {
        $team = $user->currentTeam;

        $this->actingAs($user)->post(route('projects.store', ['current_team' => $team->slug]), [
            'name' => 'Checkout app',
            'base_locale' => 'en',
            'locales' => ['pt-BR'],
            ...$data,
        ])->assertSessionHasNoErrors();

        return Project::where('team_id', $team->id)->latest()->firstOrFail();
    }

    public function test_owners_create_a_project_and_the_change_is_audited()
    {
        $user = User::factory()->create();

        $project = $this->createProject($user, ['locales' => ['pt_br', 'es']]);

        $this->assertSame('checkout-app', $project->slug);
        $this->assertSame(['en', 'pt-BR', 'es'], $project->locales);
        $this->assertTrue($project->requiresReview());
        $this->assertSame(1, $project->version);

        $event = AuditEvent::where('action', 'project.created')->sole();
        $this->assertSame($user->id, $event->actor['id']);
        $this->assertSame($project->id, $event->project_id);
        $this->assertSame(['before' => null, 'after' => 'Checkout app'], $event->changes['name']);
        $this->assertSame('web', $event->context['channel']);
    }

    public function test_slugs_are_unique_within_a_team()
    {
        $user = User::factory()->create();

        $this->createProject($user);
        $second = $this->createProject($user);

        $this->assertSame('checkout-app-2', $second->slug);
    }

    public function test_members_cannot_create_or_change_projects_but_can_view_them()
    {
        $owner = User::factory()->create();
        $project = $this->createProject($owner);
        $member = User::factory()->create();
        $owner->currentTeam->addMember($member, TeamRole::Member);
        $team = $owner->currentTeam->slug;

        $this->actingAs($member)
            ->post(route('projects.store', ['current_team' => $team]), ['name' => 'X', 'base_locale' => 'en'])
            ->assertForbidden();

        $this->actingAs($member)
            ->get(route('projects.settings', ['current_team' => $team, 'project' => $project->slug]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('canUpdate', false));

        $this->actingAs($member)
            ->patch(route('projects.update', ['current_team' => $team, 'project' => $project->slug]), [
                'name' => 'X', 'base_locale' => 'en', 'locales' => ['en'], 'require_review' => true, 'version' => 1,
            ])
            ->assertForbidden();
    }

    public function test_projects_of_other_teams_are_not_reachable()
    {
        $project = $this->createProject(User::factory()->create());
        $stranger = User::factory()->create();

        $this->actingAs($stranger)
            ->get(route('projects.settings', ['current_team' => $stranger->currentTeam->slug, 'project' => $project->slug]))
            ->assertNotFound();
    }

    public function test_updating_languages_records_one_event_per_change()
    {
        $user = User::factory()->create();
        $project = $this->createProject($user, ['locales' => ['pt-BR', 'es']]);

        $this->actingAs($user)->patch(route('projects.update', ['current_team' => $user->currentTeam->slug, 'project' => $project->slug]), [
            'name' => 'Checkout',
            'base_locale' => 'en',
            'locales' => ['en', 'pt-BR', 'de'],
            'require_review' => false,
            'version' => 1,
        ])->assertSessionHasNoErrors();

        $project->refresh();
        $this->assertSame(['en', 'pt-BR', 'de'], $project->locales);
        $this->assertFalse($project->requiresReview());
        $this->assertSame(2, $project->version);

        $updated = AuditEvent::where('action', 'project.updated')->sole();
        $this->assertSame(['before' => 'Checkout app', 'after' => 'Checkout'], $updated->changes['name']);
        $this->assertSame(['before' => true, 'after' => false], $updated->changes['require_review']);
        $this->assertSame('de', AuditEvent::where('action', 'project.locale_added')->sole()->changes['locale']['after']);
        $this->assertSame('es', AuditEvent::where('action', 'project.locale_removed')->sole()->changes['locale']['before']);
    }

    public function test_a_stale_version_is_rejected_instead_of_overwriting()
    {
        $user = User::factory()->create();
        $project = $this->createProject($user);
        $url = route('projects.update', ['current_team' => $user->currentTeam->slug, 'project' => $project->slug]);
        $payload = ['name' => 'A', 'base_locale' => 'en', 'locales' => ['en'], 'require_review' => true, 'version' => 1];

        $this->actingAs($user)->patch($url, $payload)->assertSessionHasNoErrors();
        $this->actingAs($user)->patch($url, [...$payload, 'name' => 'B'])->assertSessionHasErrors('version');

        $this->assertSame('A', $project->fresh()->name);

        $this->expectException(VersionConflict::class);
        app(UpdateProject::class)->handle($project->fresh(), 'C', 'en', ['en'], true, 1, Actor::user($user));
    }

    public function test_the_base_language_must_stay_in_the_project()
    {
        $user = User::factory()->create();
        $project = $this->createProject($user);

        $this->actingAs($user)->patch(route('projects.update', ['current_team' => $user->currentTeam->slug, 'project' => $project->slug]), [
            'name' => 'A', 'base_locale' => 'en', 'locales' => ['pt-BR'], 'require_review' => true, 'version' => 1,
        ])->assertSessionHasErrors('base_locale');

        $this->actingAs($user)->post(route('projects.store', ['current_team' => $user->currentTeam->slug]), [
            'name' => 'A', 'base_locale' => 'english',
        ])->assertSessionHasErrors('base_locale');
    }

    public function test_audit_events_cannot_be_changed_or_deleted()
    {
        $user = User::factory()->create();
        $this->createProject($user);
        $event = AuditEvent::firstOrFail();

        try {
            $event->update(['action' => 'tampered']);
            $this->fail('Audit events must not be updatable.');
        } catch (LogicException) {
        }

        $this->expectException(LogicException::class);
        $event->delete();
    }

    public function test_the_project_list_shows_the_team_projects()
    {
        $user = User::factory()->create();
        $this->createProject($user);
        Project::create(['team_id' => Team::factory()->create()->id, 'name' => 'Other', 'slug' => 'other', 'base_locale' => 'en', 'locales' => ['en'], 'version' => 1]);

        $this->actingAs($user)->get(route('projects.index', ['current_team' => $user->currentTeam->slug]))
            ->assertInertia(fn (Assert $page) => $page
                ->component('projects/index')
                ->has('projects', 1)
                ->where('projects.0.slug', 'checkout-app')
                ->where('canCreate', true));
    }
}
