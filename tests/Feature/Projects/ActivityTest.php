<?php

namespace Tests\Feature\Projects;

use App\Actions\Projects\CreateProject;
use App\Actions\Translations\CreateKey;
use App\Actions\Translations\SaveTranslation;
use App\Audit\Actor;
use App\Enums\TeamRole;
use App\Models\Project;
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
}
