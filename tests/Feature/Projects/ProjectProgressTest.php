<?php

namespace Tests\Feature\Projects;

use App\Actions\Projects\CreateProject;
use App\Actions\Projects\UpdateProject;
use App\Actions\Translations\ApproveTranslation;
use App\Actions\Translations\CreateKey;
use App\Actions\Translations\DeleteKey;
use App\Actions\Translations\MarkReviewed;
use App\Actions\Translations\RestoreKey;
use App\Actions\Translations\SaveTranslation;
use App\Audit\Actor;
use App\Enums\TeamRole;
use App\Models\AuditEvent;
use App\Models\Project;
use App\Models\TranslationKey;
use App\Models\User;
use App\Support\ProjectProgress;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\RefreshMongoDatabase;
use Tests\TestCase;

class ProjectProgressTest extends TestCase
{
    use RefreshMongoDatabase;

    public function test_dashboard_and_projects_list_count_keys_per_state_and_language()
    {
        $owner = User::factory()->create();
        $actor = Actor::user($owner);
        $project = app(CreateProject::class)->handle($owner->currentTeam, 'Checkout', 'en', ['pt-BR', 'es'], $actor);
        $pay = app(CreateKey::class)->handle($project, 'checkout', 'pay', null, 'Pay', $actor);
        app(CreateKey::class)->handle($project, 'checkout', 'back', null, 'Back', $actor);
        app(CreateKey::class)->handle($project, 'checkout', 'next', null, 'Next', $actor, ['pt-BR' => 'Próximo']);
        $pay = app(SaveTranslation::class)->handle($project, $pay, 'pt-BR', 'Pagar', null, $actor);
        app(ApproveTranslation::class)->handle($project, $pay, 'pt-BR', 1, null, $actor);

        $expected = [
            'total' => 3,
            'locales' => [
                'en' => ['approved' => 3, 'reviewed' => 0, 'draft' => 0, 'outdated' => 0, 'missing' => 0],
                'pt-BR' => ['approved' => 1, 'reviewed' => 0, 'draft' => 1, 'outdated' => 0, 'missing' => 1],
                'es' => ['approved' => 0, 'reviewed' => 0, 'draft' => 0, 'outdated' => 0, 'missing' => 3],
            ],
        ];

        $this->actingAs($owner)->get(route('dashboard', ['current_team' => $owner->currentTeam->slug]))
            ->assertInertia(fn (Assert $page) => $page->where("progress.{$project->id}", $expected));
        $this->actingAs($owner)->get(route('projects.index', ['current_team' => $owner->currentTeam->slug]))
            ->assertInertia(fn (Assert $page) => $page->where("progress.{$project->id}", $expected));
    }

    /** Monday 00:00 UTC of the fixture's first week. */
    private const WEEK0 = '2026-11-02';

    private function at(int $week, string $dayTime = 'monday 10:00'): void
    {
        $this->travelTo(CarbonImmutable::parse(self::WEEK0, 'UTC')->addWeeks($week)->modify($dayTime));
    }

    /**
     * @param  array<string, string>  $query
     */
    private function progress(User $as, Project $project, array $query = [])
    {
        return $this->actingAs($as)->get(route('projects.progress', [
            'current_team' => $project->team->slug,
            'project' => $project->slug,
            ...$query,
        ]));
    }

    /**
     * Six weeks of history: edits, a repeat edit, approvals, a reversal by a base edit, an empty week, a deletion and
     * a restore. Returns [owner, translator, project].
     *
     * @return array{User, User, Project}
     */
    private function fixture(): array
    {
        $owner = User::factory()->create(['name' => 'Ana']);
        $maria = User::factory()->create(['name' => 'Maria']);
        $owner->currentTeam->addMember($maria, TeamRole::Member);
        $ana = Actor::user($owner);

        // Week 0: the project and two keys with base text.
        $this->at(0);
        $project = app(CreateProject::class)->handle($owner->currentTeam, 'Checkout', 'en', ['pt-BR', 'es'], $ana);
        $pay = app(CreateKey::class)->handle($project, 'checkout', 'pay', null, 'Pay', $ana);
        $back = app(CreateKey::class)->handle($project, 'checkout', 'back', null, 'Back', $ana);

        // Week 1: a draft, a repeat edit of it, its approval, more drafts; the last one a second before the week ends.
        $this->at(1, 'tuesday 09:00');
        $pay = app(SaveTranslation::class)->handle($project, $pay, 'pt-BR', 'Pagar', null, $ana);
        $pay = app(SaveTranslation::class)->handle($project, $pay, 'pt-BR', 'Pagar agora', 1, $ana);
        $pay = app(ApproveTranslation::class)->handle($project, $pay, 'pt-BR', 2, null, $ana);
        app(SaveTranslation::class)->handle($project, $back, 'pt-BR', 'Voltar', null, $ana);
        app(SaveTranslation::class)->handle($project, $back, 'es', 'Atrás', null, Actor::user($maria));
        $this->at(1, 'sunday 23:59:59');
        $pay = app(SaveTranslation::class)->handle($project, $pay->fresh(), 'es', 'Pagar', null, Actor::user($maria));

        // Week 2, on the boundary: a base edit reverses the pt-BR approval (it becomes outdated).
        $this->at(2, 'monday 00:00:00');
        app(SaveTranslation::class)->handle($project, $pay->fresh(), 'en', 'Pay now', 1, $ana);

        // Week 3 is empty. Week 4 deletes a key, week 5 restores it.
        $this->at(4);
        app(DeleteKey::class)->handle($project, $back->fresh(), $ana);
        $this->at(5);
        app(RestoreKey::class)->handle($project, AuditEvent::where('action', 'key.deleted')->firstOrFail(), $ana);

        return [$owner, $maria, $project->fresh()];
    }

    /**
     * @return array<string, array{translated: int, approved: int}>
     */
    private static function totals(int $en, int $enApproved, int $pt, int $ptApproved, int $es, int $esApproved): array
    {
        return [
            'en' => ['translated' => $en, 'approved' => $enApproved],
            'pt-BR' => ['translated' => $pt, 'approved' => $ptApproved],
            'es' => ['translated' => $es, 'approved' => $esApproved],
        ];
    }

    public function test_history_rebuilds_weekly_totals_with_an_opening_balance()
    {
        [$owner, , $project] = $this->fixture();

        $history = $this->progress($owner, $project, ['from' => '2026-11-11', 'until' => '2026-12-07'])
            ->assertOk()->inertiaProps('history');

        $this->assertSame('UTC', $history['time_zone']);
        $this->assertSame(['2026-11-09', '2026-12-13'], [$history['from'], $history['until']]);
        $this->assertTrue($history['complete']);
        $this->assertSame([], $history['gaps']);
        $this->assertSame(self::totals(2, 2, 0, 0, 0, 0), $history['opening']);
        $this->assertSame([
            ['week' => '2026-11-09', 'locales' => self::totals(2, 2, 2, 1, 2, 0)],
            ['week' => '2026-11-16', 'locales' => self::totals(2, 2, 2, 0, 2, 0)],
            ['week' => '2026-11-23', 'locales' => self::totals(2, 2, 2, 0, 2, 0)],
            ['week' => '2026-11-30', 'locales' => self::totals(1, 1, 1, 0, 1, 0)],
            ['week' => '2026-12-07', 'locales' => self::totals(2, 2, 2, 0, 2, 0)],
        ], $history['weeks']);
    }

    public function test_the_replayed_history_of_a_complete_fixture_ends_on_the_current_totals()
    {
        [$owner, , $project] = $this->fixture();

        $history = ProjectProgress::history($project, CarbonImmutable::now(), CarbonImmutable::now());
        $current = ProjectProgress::for([$project])[$project->id]['locales'];

        $this->assertTrue($history['complete']);
        foreach ($current as $locale => $counts) {
            $this->assertSame(
                ['translated' => $counts['approved'] + $counts['reviewed'] + $counts['draft'] + $counts['outdated'], 'approved' => $counts['approved']],
                $history['weeks'][0]['locales'][$locale],
            );
        }
    }

    public function test_contributors_are_counted_inside_the_requested_period()
    {
        [$owner, , $project] = $this->fixture();

        $all = $this->progress($owner, $project, ['from' => '2026-11-09', 'until' => '2026-12-07'])->inertiaProps('history.contributors');
        $this->assertSame(2, $all['count']);
        // Ana: 3 saves, 1 approval, the base edit and its outdated state change, delete, restore. Maria: 2 saves.
        $this->assertSame([
            ['name' => 'Ana', 'type' => 'user', 'events' => 8],
            ['name' => 'Maria', 'type' => 'user', 'events' => 2],
        ], $all['top']);

        $boundaryWeek = $this->progress($owner, $project, ['from' => '2026-11-16', 'until' => '2026-11-22'])->inertiaProps('history.contributors');
        $this->assertSame(['count' => 1, 'top' => [['name' => 'Ana', 'type' => 'user', 'events' => 2]]], $boundaryWeek);

        $emptyWeek = $this->progress($owner, $project, ['from' => '2026-11-23', 'until' => '2026-11-29'])->inertiaProps('history');
        $this->assertSame(['count' => 0, 'top' => []], $emptyWeek['contributors']);
        $this->assertSame([['week' => '2026-11-23', 'locales' => self::totals(2, 2, 2, 0, 2, 0)]], $emptyWeek['weeks']);
    }

    public function test_an_empty_project_has_zero_totals_and_a_default_period_of_twelve_weeks()
    {
        $owner = User::factory()->create();
        $this->at(0, 'wednesday 12:00');
        $project = app(CreateProject::class)->handle($owner->currentTeam, 'Empty', 'en', ['de'], Actor::user($owner));

        $history = $this->progress($owner, $project)->assertOk()->inertiaProps('history');

        $this->assertTrue($history['complete']);
        $this->assertCount(12, $history['weeks']);
        $this->assertSame('2026-11-02', $history['weeks'][11]['week']);
        $zero = ['translated' => 0, 'approved' => 0];
        $this->assertSame(['en' => $zero, 'de' => $zero], $history['opening']);
        $this->assertSame(['en' => $zero, 'de' => $zero], $history['weeks'][11]['locales']);
    }

    public function test_a_removed_language_stops_counting_and_comes_back_when_re_added()
    {
        [$owner, , $project] = $this->fixture();
        $update = function (array $locales) use ($project, $owner): Project {
            $fresh = $project->fresh();

            return app(UpdateProject::class)->handle($fresh, 'Checkout', 'en', $locales, true, $fresh->version, Actor::user($owner));
        };

        $this->at(6);
        $update(['en', 'pt-BR']);
        $this->at(7);
        $project = $update(['en', 'pt-BR', 'es']);

        $weeks = ProjectProgress::history($project, CarbonImmutable::parse('2026-12-14'), CarbonImmutable::parse('2026-12-21'));

        $this->assertTrue($weeks['complete']);
        $this->assertSame(['translated' => 0, 'approved' => 0], $weeks['weeks'][0]['locales']['es']);
        $this->assertSame(['translated' => 2, 'approved' => 0], $weeks['weeks'][1]['locales']['es']);
    }

    public function test_history_that_cannot_be_rebuilt_is_marked_incomplete()
    {
        $owner = User::factory()->create();
        $this->at(0);
        $project = app(CreateProject::class)->handle($owner->currentTeam, 'Checkout', 'en', ['pt-BR'], Actor::user($owner));
        // A key written before the audit log existed: no event explains it.
        TranslationKey::create([
            'project_id' => $project->id, 'namespace' => 'legacy', 'key' => 'title', 'version' => 1,
            'translations' => (object) ['en' => ['value' => 'Title', 'state' => 'approved', 'version' => 1]],
        ]);

        $history = $this->progress($owner, $project)->inertiaProps('history');
        $this->assertFalse($history['complete']);
        $this->assertSame(['totals_mismatch'], $history['gaps']);

        // A project without its project.created event, whose key events refer to unknown keys.
        $legacy = Project::create(['team_id' => $owner->currentTeam->id, 'name' => 'Legacy', 'slug' => 'legacy', 'base_locale' => 'en', 'locales' => ['en', 'pt-BR'], 'settings' => ['require_review' => true], 'version' => 1]);
        $key = TranslationKey::create(['project_id' => $legacy->id, 'namespace' => 'app', 'key' => 'ok', 'version' => 1, 'translations' => (object) []]);
        app(SaveTranslation::class)->handle($legacy, $key->fresh(), 'pt-BR', 'Certo', null, Actor::user($owner));

        $this->assertSame(['missing_start', 'unknown_key', 'totals_mismatch'], $this->progress($owner, $legacy)->inertiaProps('history.gaps'));
    }

    public function test_history_is_isolated_per_project_and_only_for_people_who_can_open_it()
    {
        [$owner, $maria, $project] = $this->fixture();
        $other = User::factory()->create();
        $otherProject = app(CreateProject::class)->handle($other->currentTeam, 'Checkout', 'en', ['pt-BR'], Actor::user($other));
        app(CreateKey::class)->handle($otherProject, 'checkout', 'pay', null, 'Pay', Actor::user($other), ['pt-BR' => 'Pagar']);

        $this->progress($maria, $project)->assertOk()->assertInertia(fn (Assert $page) => $page->component('projects/progress')
            ->where('history.weeks.11.locales', self::totals(2, 2, 2, 0, 2, 0))
            ->where('history.complete', true));
        $this->progress($other, $project)->assertForbidden();
        $this->progress($owner, $otherProject)->assertForbidden();
        $this->progress($other, $otherProject)->assertInertia(fn (Assert $page) => $page
            ->where('history.weeks.11.locales', ['en' => ['translated' => 1, 'approved' => 1], 'pt-BR' => ['translated' => 1, 'approved' => 0]])
            ->where('history.contributors.count', 1));
    }

    public function test_reading_the_history_writes_nothing()
    {
        [$owner, , $project] = $this->fixture();
        $snapshot = fn () => [AuditEvent::count(), TranslationKey::all()->toJson(), Project::all()->toJson()];
        $before = $snapshot();

        $this->progress($owner, $project, ['from' => '2026-11-01', 'until' => '2026-12-31'])->assertOk();

        $this->assertSame($before, $snapshot());
    }

    public function test_the_period_is_validated()
    {
        [$owner, , $project] = $this->fixture();

        $this->progress($owner, $project, ['from' => '2026-12-01', 'until' => '2026-11-01'])->assertSessionHasErrors('from');
        $this->progress($owner, $project, ['from' => '2024-01-01', 'until' => '2026-12-31'])->assertSessionHasErrors('from');
        $this->progress($owner, $project, ['from' => 'yesterday'])->assertSessionHasErrors('from');
    }

    public function test_reviewed_texts_count_as_translated_and_a_re_edit_reverses_an_approval()
    {
        $owner = User::factory()->create();
        $actor = Actor::user($owner);
        $this->at(0);
        $project = app(CreateProject::class)->handle($owner->currentTeam, 'Checkout', 'en', ['pt-BR'], $actor);
        $pay = app(CreateKey::class)->handle($project, 'checkout', 'pay', null, 'Pay', $actor, ['pt-BR' => 'Pagar']);
        $back = app(CreateKey::class)->handle($project, 'checkout', 'back', null, 'Back', $actor, ['pt-BR' => 'Voltar']);

        $this->at(1);
        app(MarkReviewed::class)->handle($project, $back, 'pt-BR', 1, $actor);
        $pay = app(ApproveTranslation::class)->handle($project, $pay, 'pt-BR', 1, null, $actor);

        $this->at(2);
        app(SaveTranslation::class)->handle($project, $pay, 'pt-BR', 'Pagar já', 2, $actor);

        $history = ProjectProgress::history($project, CarbonImmutable::parse('2026-11-09'), CarbonImmutable::parse('2026-11-16'));

        $this->assertTrue($history['complete']);
        $this->assertSame(['translated' => 2, 'approved' => 0], $history['opening']['pt-BR']);
        $this->assertSame(['translated' => 2, 'approved' => 1], $history['weeks'][0]['locales']['pt-BR']);
        $this->assertSame(['translated' => 2, 'approved' => 0], $history['weeks'][1]['locales']['pt-BR']);
    }
}
