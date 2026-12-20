<?php

namespace Tests\Feature\Projects;

use App\Actions\Projects\CreateProject;
use App\Actions\Translations\ApproveTranslation;
use App\Actions\Translations\CreateKey;
use App\Actions\Translations\SaveTranslation;
use App\Audit\Actor;
use App\Models\User;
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
}
