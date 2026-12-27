<?php

namespace Tests\Feature\Projects;

use App\Actions\Projects\CreateProject;
use App\Actions\Teams\RenameTeam;
use App\Actions\Translations\CreateKey;
use App\Actions\Translations\SaveTranslation;
use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Enums\TeamRole;
use App\Http\Controllers\Projects\ActivityController;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\RefreshMongoDatabase;
use Tests\TestCase;

class ActivityTest extends TestCase
{
    use RefreshMongoDatabase;

    private User $owner;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create(['name' => 'Ana']);
        $this->project = app(CreateProject::class)->handle(
            $this->owner->currentTeam, 'Checkout', 'en', ['pt-BR'], Actor::user($this->owner),
        );
        $key = app(CreateKey::class)->handle($this->project, 'checkout', 'button.pay', null, 'Pay', Actor::user($this->owner));
        app(SaveTranslation::class)->handle($this->project, $key, 'pt-BR', 'Pagar', null, Actor::user($this->owner));
    }

    /**
     * @param  array<string, string>  $query
     */
    private function feed(array $query = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->owner)->get(route('projects.activity', [
            'current_team' => $this->owner->currentTeam->slug,
            'project' => $this->project->slug,
            ...$query,
        ]));
    }

    public function test_the_feed_lists_the_projects_events_newest_first_without_request_details()
    {
        $this->feed()->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('projects/activity')
            ->has('events.data', 3)
            ->where('events.data.0.action', 'translation.updated')
            ->where('events.data.0.subject', ['type' => 'translation_key', 'label' => 'checkout:button.pay', 'locale' => 'pt-BR'])
            ->where('events.data.0.changes.value.after', 'Pagar')
            ->missing('events.data.0.context')
            ->where('events.data.2.action', 'project.created')
            ->where('actors', ['Ana']));
    }

    public function test_filters_narrow_the_feed()
    {
        $this->feed(['action' => 'key.created'])->assertInertia(fn (Assert $page) => $page->has('events.data', 1));
        $this->feed(['locale' => 'pt-BR'])->assertInertia(fn (Assert $page) => $page->has('events.data', 1));
        $this->feed(['actor' => 'Someone else'])->assertInertia(fn (Assert $page) => $page->has('events.data', 0));
        $this->feed(['since' => now()->addDay()->format('Y-m-d')])->assertInertia(fn (Assert $page) => $page->has('events.data', 0));
        $this->feed(['until' => now()->format('Y-m-d')])->assertInertia(fn (Assert $page) => $page->has('events.data', 3));
    }

    public function test_team_members_can_read_it_and_outsiders_cannot()
    {
        $member = User::factory()->create();
        $this->owner->currentTeam->addMember($member, TeamRole::Member);
        $this->feed(as: $member)->assertOk();

        $this->feed(as: User::factory()->create())->assertForbidden();
    }

    /**
     * @param  array<string, string>  $query
     */
    private function teamFeed(array $query = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->owner)->get(route('team.activity', [
            'current_team' => $this->owner->currentTeam->slug,
            ...$query,
        ]));
    }

    /** Records a projectless team event; the slug changes with the name, so the owner is reloaded. */
    private function renameTeam(): Team
    {
        app(RenameTeam::class)->handle($this->owner->currentTeam, 'Renamed', Actor::user($this->owner));
        $this->owner->refresh();

        return $this->owner->currentTeam;
    }

    public function test_the_team_feed_lists_project_and_team_events_newest_first()
    {
        $team = $this->renameTeam();
        $other = app(CreateProject::class)->handle($team, 'Mobile', 'en', ['es'], Actor::user($this->owner));

        $this->teamFeed()->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('projects/activity')
            ->where('project', null)
            ->has('events.data', 5)
            ->where('events.data.0.action', 'project.created')
            ->where('events.data.0.project_id', $other->id)
            ->where('events.data.1.action', 'team.updated')
            ->where('events.data.1.project_id', null)
            ->missing('events.data.0.context')
            ->where('projects', [['id' => $this->project->id, 'name' => 'Checkout'], ['id' => $other->id, 'name' => 'Mobile']])
            ->where('locales', ['pt-BR'])
            ->where('actors', ['Ana'])
            ->where('canRestoreKeys', false));
    }

    public function test_team_feed_filters_combine_and_survive_pagination()
    {
        $team = $this->renameTeam();
        $other = app(CreateProject::class)->handle($team, 'Mobile', 'en', ['es'], Actor::user($this->owner));
        $recorder = app(AuditRecorder::class);
        foreach (range(1, 55) as $i) {
            $recorder->record('translation.updated', Actor::user($this->owner), ['type' => 'translation_key', 'id' => "k{$i}", 'label' => "k{$i}", 'locale' => 'es'], [], $team->id, $other->id);
        }
        $recorder->record('translation.updated', Actor::system(), ['type' => 'translation_key', 'id' => 'x', 'label' => 'x', 'locale' => 'es'], [], $team->id, $other->id);

        // Without a project filter, projectless team events are included.
        $this->teamFeed(['action' => 'team.updated'])->assertInertia(fn (Assert $page) => $page->has('events.data', 1));
        $this->teamFeed(['project' => $other->id, 'action' => 'team.updated'])->assertInertia(fn (Assert $page) => $page->has('events.data', 0));
        $this->teamFeed(['project' => $this->project->id])->assertInertia(fn (Assert $page) => $page->has('events.data', 3));
        $this->teamFeed(['locale' => 'pt-BR'])->assertInertia(fn (Assert $page) => $page->has('events.data', 1));
        $this->teamFeed(['since' => now()->addDay()->format('Y-m-d')])->assertInertia(fn (Assert $page) => $page->has('events.data', 0));

        $filters = ['project' => $other->id, 'action' => 'translation.updated', 'actor' => 'Ana', 'locale' => 'es', 'since' => now()->format('Y-m-d'), 'until' => now()->format('Y-m-d')];
        $this->teamFeed($filters)->assertInertia(fn (Assert $page) => $page
            ->has('events.data', 50)
            ->where('events.total', 55)
            ->where('filters', $filters)
            ->where('events.next_page_url', fn (string $url) => str_contains($url, 'actor=Ana') && str_contains($url, 'project='.$other->id) && str_contains($url, 'page=2')));
        $this->teamFeed([...$filters, 'page' => '2'])->assertInertia(fn (Assert $page) => $page
            ->has('events.data', 5)
            ->where('events.data.4.subject.label', 'k1'));
    }

    public function test_the_team_feed_never_shows_another_teams_events()
    {
        $stranger = User::factory()->create(['name' => 'Bruno']);
        $foreign = app(CreateProject::class)->handle($stranger->currentTeam, 'Secret', 'en', ['fr'], Actor::user($stranger));

        $this->teamFeed(['project' => $foreign->id])->assertOk()->assertInertia(fn (Assert $page) => $page->has('events.data', 0));
        $this->teamFeed()->assertInertia(fn (Assert $page) => $page
            ->has('events.data', 3)
            ->where('actors', ['Ana'])
            ->where('projects', [['id' => $this->project->id, 'name' => 'Checkout']]));
    }

    public function test_the_team_feed_keeps_events_of_removed_projects()
    {
        $id = $this->project->id;
        $this->project->delete();

        $this->teamFeed(['project' => $id])->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('events.data', 3)
            ->where('projects', [['id' => $id, 'name' => 'Checkout']]));
    }

    public function test_only_owners_and_admins_can_open_the_team_feed()
    {
        $admin = User::factory()->create();
        $member = User::factory()->create();
        $this->owner->currentTeam->addMember($admin, TeamRole::Admin);
        $this->owner->currentTeam->addMember($member, TeamRole::Member);

        $this->teamFeed(as: $admin)->assertOk();
        $this->teamFeed(as: $member)->assertForbidden();
        $this->teamFeed(as: User::factory()->create())->assertForbidden();
    }

    public function test_the_project_feed_is_unchanged_by_team_events()
    {
        $this->renameTeam();

        $this->feed()->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('events.data', 3)
            ->missing('projects')
            ->where('filters', ['action' => null, 'locale' => null, 'actor' => null, 'since' => null, 'until' => null])
            ->where('actions', ActivityController::ACTIONS));
    }
}
