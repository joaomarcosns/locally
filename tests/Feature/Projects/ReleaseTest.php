<?php

namespace Tests\Feature\Projects;

use App\Actions\Projects\CreateProject;
use App\Actions\Projects\SetDelivery;
use App\Actions\Translations\ApproveTranslation;
use App\Actions\Translations\CreateKey;
use App\Actions\Translations\SaveTranslation;
use App\Audit\Actor;
use App\Enums\TeamRole;
use App\Models\AuditEvent;
use App\Models\Project;
use App\Models\Release;
use App\Models\ReleaseFile;
use App\Models\User;
use Tests\RefreshMongoDatabase;
use Tests\TestCase;

class ReleaseTest extends TestCase
{
    use RefreshMongoDatabase;

    private User $owner;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->project = app(CreateProject::class)->handle($this->owner->currentTeam, 'Checkout', 'en', ['pt-BR'], Actor::user($this->owner));
        app(SetDelivery::class)->handle($this->project, true, $this->project->version, Actor::user($this->owner));
        $this->project->refresh();
    }

    /** @return array{current_team: string, project: string} */
    private function params(): array
    {
        return ['current_team' => $this->owner->currentTeam->slug, 'project' => $this->project->slug];
    }

    private function freeze(string $name, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->owner)->post(route('releases.store', $this->params()), ['name' => $name]);
    }

    public function test_a_frozen_version_keeps_serving_the_texts_it_had()
    {
        $actor = Actor::user($this->owner);
        $pay = app(CreateKey::class)->handle($this->project, 'checkout', 'pay', null, 'Pay', $actor, ['pt-BR' => 'Pagar']);
        $pay = app(ApproveTranslation::class)->handle($this->project, $pay, 'pt-BR', $pay->translation('pt-BR')['version'], null, $actor);

        $member = User::factory()->create();
        $this->owner->currentTeam->addMember($member, TeamRole::Member);
        $this->freeze('v1', $member)->assertForbidden();
        $this->freeze('bad name')->assertSessionHasErrors('name');
        $this->freeze('v1')->assertSessionHasNoErrors();
        $this->freeze('v1')->assertSessionHasErrors('name');

        $this->assertSame(['locales' => ['before' => null, 'after' => ['en', 'pt-BR']], 'keys' => ['before' => null, 'after' => 1]], AuditEvent::where('action', 'release.created')->sole()->changes);

        // The text changes and is approved again: the live link follows, v1 does not.
        $pay = app(SaveTranslation::class)->handle($this->project, $pay, 'pt-BR', 'Pagar agora', $pay->translation('pt-BR')['version'], $actor);
        app(ApproveTranslation::class)->handle($this->project, $pay, 'pt-BR', $pay->translation('pt-BR')['version'], null, $actor);
        $key = $this->project->delivery_key;

        $this->get("/api/v1/delivery/{$key}/pt-BR")->assertJsonPath('checkout.pay', 'Pagar agora');
        $frozen = $this->get("/api/v1/delivery/{$key}/pt-BR?release=v1")
            ->assertOk()
            ->assertHeader('Cache-Control', 'max-age=300, public')
            ->assertJsonPath('checkout.pay', 'Pagar');
        $this->get("/api/v1/delivery/{$key}/pt-BR?release=v1", ['If-None-Match' => $frozen->headers->get('ETag')])->assertStatus(304);
        $this->get("/api/v1/delivery/{$key}/pt-BR?release=v1", ['If-None-Match' => 'W/'.$frozen->headers->get('ETag')])->assertStatus(304);
        $this->get("/api/v1/delivery/{$key}/pt-BR?release=v9")->assertNotFound();
        $this->get("/api/v1/delivery/{$key}/pt-BR?release[]=v1")->assertNotFound();
        $this->get("/api/v1/delivery/{$key}/pt-BR?release[\$ne]=x")->assertNotFound();

        $this->actingAs($this->owner)->get(route('projects.settings', $this->params()))
            ->assertInertia(fn ($page) => $page->where('releases.0.name', 'v1')->where('releases.0.keys', 1));

        $release = Release::sole();
        $this->actingAs($member)->delete(route('releases.destroy', [...$this->params(), 'release' => $release->id]))->assertForbidden();
        $this->actingAs($this->owner)->delete(route('releases.destroy', [...$this->params(), 'release' => $release->id]))->assertSessionHasNoErrors();

        $this->assertSame([0, 0], [Release::count(), ReleaseFile::count()]);
        $this->assertSame(1, AuditEvent::where('action', 'release.deleted')->count());
        $this->get("/api/v1/delivery/{$key}/pt-BR?release=v1")->assertNotFound();
    }

    public function test_another_project_cannot_read_or_delete_a_release()
    {
        $this->freeze('v1')->assertSessionHasNoErrors();
        $other = User::factory()->create();
        $theirs = app(CreateProject::class)->handle($other->currentTeam, 'Other', 'en', ['de'], Actor::user($other));
        app(SetDelivery::class)->handle($theirs, true, $theirs->version, Actor::user($other));

        $this->get("/api/v1/delivery/{$theirs->fresh()->delivery_key}/en?release=v1")->assertNotFound();
        $this->actingAs($other)->delete(route('releases.destroy', [
            'current_team' => $other->currentTeam->slug, 'project' => $theirs->slug, 'release' => Release::sole()->id,
        ]))->assertNotFound();
    }
}
