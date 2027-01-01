<?php

namespace Tests\Feature\Projects;

use App\Actions\Projects\CreateProject;
use App\Actions\Projects\SetDelivery;
use App\Actions\Projects\SetFallbackLocales;
use App\Actions\Releases\CreateRelease;
use App\Actions\Translations\ApproveTranslation;
use App\Actions\Translations\CreateKey;
use App\Actions\Translations\ExportTranslations;
use App\Audit\Actor;
use App\Enums\TeamRole;
use App\Exceptions\VersionConflict;
use App\Models\AuditEvent;
use App\Models\Project;
use App\Models\ReleaseFile;
use App\Models\TranslationKey;
use App\Models\User;
use App\Support\ProjectProgress;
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

    /**
     * The project of packages/fixtures/fallback.json, which the JS and Flutter SDK tests share, with the delivery link
     * on and no fallback edges yet.
     *
     * @return array<string, mixed> the fixture
     */
    private function fixtureProject(): array
    {
        $fixture = json_decode((string) file_get_contents(base_path('packages/fixtures/fallback.json')), true);
        $actor = Actor::user($this->owner);
        $base = $fixture['project']['base_locale'];
        $this->project = app(CreateProject::class)->handle(
            $this->owner->currentTeam, 'Fallbacks', $base, array_values(array_diff($fixture['project']['locales'], [$base])), $actor,
        );

        foreach ($fixture['project']['keys'] as $label => $texts) {
            [$namespace, $name] = explode(':', $label);
            $targets = array_map(fn (array $text) => $text['value'], array_diff_key($texts, [$base => true]));
            $key = app(CreateKey::class)->handle($this->project, $namespace, $name, null, $texts[$base], $actor, $targets);

            foreach ($targets as $locale => $value) {
                if ($texts[$locale]['state'] === 'approved') {
                    $key = app(ApproveTranslation::class)->handle($this->project, $key, $locale, $key->translation($locale)['version'], null, $actor);
                }
            }
        }

        app(SetDelivery::class)->handle($this->project, true, $this->project->fresh()->version, $actor);
        $this->project->refresh();

        return $fixture;
    }

    private function setFallbacks(array $fallbacks, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->owner)->put(
            route('projects.fallbacks', ['current_team' => $this->owner->currentTeam->slug, 'project' => $this->project->slug]),
            ['fallbacks' => $fallbacks, 'version' => $this->project->fresh()->version],
        );
    }

    public function test_only_owners_and_admins_set_fallbacks_and_bad_edges_are_rejected()
    {
        $fixture = $this->fixtureProject();
        $member = User::factory()->create();
        $this->owner->currentTeam->addMember($member, TeamRole::Member);

        $this->setFallbacks(['pt-PT' => 'pt-BR'], $member)->assertForbidden();

        // Unknown target, unknown source, the base language, a self-link and a cycle.
        foreach ([
            ['pt-PT' => 'fr'],
            ['fr' => 'pt-BR'],
            ['en' => 'pt-BR'],
            ['pt-PT' => 'pt-PT'],
            ['pt-PT' => 'pt-BR', 'pt-BR' => 'pt-AO', 'pt-AO' => 'pt-PT'],
        ] as $edges) {
            $this->setFallbacks($edges)->assertSessionHasErrors('fallbacks');
        }

        $this->assertSame([], $this->project->fresh()->fallbackLocales());
        $this->assertSame(0, AuditEvent::where('action', 'project.fallbacks_changed')->count());

        // An empty choice means "the base language": no edge is stored for it.
        $this->setFallbacks([...$fixture['project']['fallback_locales'], 'pt-BR' => ''])->assertSessionHasNoErrors();
        $this->assertSame(['pt-AO' => 'pt-PT', 'pt-PT' => 'pt-BR'], $this->project->fresh()->fallbackLocales());
        $this->assertSame(
            ['fallback_locales' => ['before' => [], 'after' => ['pt-AO' => 'pt-PT', 'pt-PT' => 'pt-BR']]],
            AuditEvent::where('action', 'project.fallbacks_changed')->sole()->changes,
        );

        // A stale version is a conflict, not an overwrite.
        $this->expectException(VersionConflict::class);
        app(SetFallbackLocales::class)->handle($this->project->fresh(), [], $this->project->fresh()->version - 1, Actor::user($this->owner));
    }

    public function test_the_link_export_and_editor_resolve_fallbacks_without_storing_texts()
    {
        $fixture = $this->fixtureProject();
        $key = $this->project->delivery_key;
        $progress = ProjectProgress::for([$this->project]);

        // Cached before the edges exist: saving them must purge it.
        $this->get("/api/v1/delivery/{$key}/pt-PT")->assertJsonPath('app.bye', 'Bye');
        $this->setFallbacks($fixture['project']['fallback_locales'])->assertSessionHasNoErrors();
        $project = $this->project->fresh();

        // Direct (pt-PT ← pt-BR) and chained (pt-AO ← pt-PT ← pt-BR) fallback, no match (base), explicit text
        // winning, and drafts never exposed, even a fallback language's draft.
        foreach ($fixture['delivery'] as $locale => $expected) {
            $this->assertEquals($expected, $this->get("/api/v1/delivery/{$key}/{$locale}")->assertOk()->json(), $locale);
            $this->assertEquals(
                array_combine(array_map(fn ($name) => "app:$name", array_keys($expected['app'])), $expected['app']),
                app(ExportTranslations::class)->handle($project, $locale, ['approved', 'outdated']),
                $locale,
            );
        }

        // Without fallback the export has the language's own texts only.
        $this->assertSame(['app:cancel' => 'Cancelar já'], app(ExportTranslations::class)->handle($project, 'pt-AO', fallback: false));

        // The editor says where a text comes from, and nothing was written to the target language.
        $rows = collect($this->actingAs($this->owner)
            ->get(route('projects.show', ['current_team' => $this->owner->currentTeam->slug, 'project' => $project->slug, 'locale' => 'pt-AO']))
            ->assertOk()
            ->viewData('page')['props']['keys']['data'])->keyBy('key');

        $this->assertSame(['locale' => 'pt-BR', 'value' => 'Tchau'], $rows['bye']['fallback']);
        $this->assertSame(['locale' => 'pt-PT', 'value' => 'Olá!'], $rows['hello']['fallback']);
        $this->assertSame(['locale' => 'pt-BR', 'value' => 'Pagar'], $rows['pay']['fallback']);
        $this->assertNull($rows['cancel']['fallback']);
        $this->assertNull($rows['only']['fallback']);
        $this->assertNull($rows['bye']['target']);
        $this->assertNull(TranslationKey::where('key', 'bye')->sole()->translation('pt-AO'));
        $this->assertSame($progress, ProjectProgress::for([$project]));
    }

    public function test_old_releases_keep_their_texts_when_fallbacks_change()
    {
        $fixture = $this->fixtureProject();
        $actor = Actor::user($this->owner);
        $old = app(CreateRelease::class)->handle($this->project, 'v1', 'Owner', $actor);
        $body = ReleaseFile::where('release_id', $old->id)->where('locale', 'pt-AO')->sole()->body;

        $this->setFallbacks($fixture['project']['fallback_locales'])->assertSessionHasNoErrors();
        $new = app(CreateRelease::class)->handle($this->project->fresh(), 'v2', 'Owner', $actor);
        $key = $this->project->delivery_key;

        $this->assertSame($body, ReleaseFile::where('release_id', $old->id)->where('locale', 'pt-AO')->sole()->body);
        $this->get("/api/v1/delivery/{$key}/pt-AO?release=v1")->assertJsonPath('app.bye', 'Bye');
        $this->get("/api/v1/delivery/{$key}/pt-AO?release=v2")->assertJsonPath('app.bye', 'Tchau');
        $this->assertEquals($fixture['delivery']['pt-AO'], json_decode(ReleaseFile::where('release_id', $new->id)->where('locale', 'pt-AO')->sole()->body, true));
    }
}
