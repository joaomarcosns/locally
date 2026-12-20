<?php

namespace Tests\Feature\Projects;

use App\Actions\Projects\CreateProject;
use App\Actions\Translations\ApproveTranslation;
use App\Actions\Translations\CreateKey;
use App\Audit\Actor;
use App\Enums\TeamRole;
use App\Models\AuditEvent;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Tests\RefreshMongoDatabase;
use Tests\TestCase;

class DeliveryTest extends TestCase
{
    use RefreshMongoDatabase;

    private User $owner;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->project = app(CreateProject::class)->handle(
            $this->owner->currentTeam, 'Checkout', 'en', ['pt-BR'], Actor::user($this->owner),
        );
    }

    private function turn(bool $enabled, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->owner)->put(
            route('projects.delivery', ['current_team' => $this->owner->currentTeam->slug, 'project' => $this->project->slug]),
            ['enabled' => $enabled, 'version' => $this->project->fresh()->version],
        );
    }

    public function test_the_link_serves_approved_texts_only_without_a_token()
    {
        $actor = Actor::user($this->owner);
        $pay = app(CreateKey::class)->handle($this->project, 'checkout', 'pay', null, 'Pay', $actor, ['pt-BR' => 'Pagar']);
        app(CreateKey::class)->handle($this->project, 'checkout', 'back', null, 'Back', $actor, ['pt-BR' => 'Voltar']);
        app(ApproveTranslation::class)->handle($this->project, $pay, 'pt-BR', $pay->translation('pt-BR')['version'], null, $actor);

        $member = User::factory()->create();
        $this->owner->currentTeam->addMember($member, TeamRole::Member);
        $this->turn(true, $member)->assertForbidden();
        $this->turn(true)->assertSessionHasNoErrors();

        $key = $this->project->fresh()->delivery_key;
        $this->assertStringStartsWith('dlv_', $key);
        $this->assertArrayNotHasKey('key', AuditEvent::where('action', 'project.delivery_changed')->sole()->changes);

        $response = $this->get("/api/v1/delivery/{$key}/pt-BR")
            ->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', '*')
            ->assertJsonPath('checkout.pay', 'Pagar')
            ->assertJsonPath('checkout.back', 'Back');
        $this->get("/api/v1/delivery/{$key}/pt-BR", ['If-None-Match' => $response->headers->get('ETag')])->assertStatus(304);
        $this->get("/api/v1/delivery/{$key}/fr")->assertNotFound();

        // A new link replaces the old one; turning it off kills it.
        $this->turn(true);
        $this->get("/api/v1/delivery/{$key}/pt-BR")->assertNotFound();
        $this->turn(false);
        Cache::flush();
        $this->assertNull($this->project->fresh()->delivery_key);
        $this->assertSame(3, AuditEvent::where('action', 'project.delivery_changed')->count());
    }
}
