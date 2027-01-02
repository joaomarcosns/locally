<?php

namespace Tests\Feature\Projects;

use App\Actions\ApiTokens\CreateApiToken;
use App\Actions\Projects\CreateProject;
use App\Actions\Translations\CreateKey;
use App\Actions\Translations\MergeBranch;
use App\Actions\Translations\SaveTranslation;
use App\Actions\Webhooks\CreateWebhook;
use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Enums\TeamRole;
use App\Models\AuditEvent;
use App\Models\ImportBaseline;
use App\Models\Project;
use App\Models\TranslationKey;
use App\Models\User;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\RefreshMongoDatabase;
use Tests\TestCase;

/**
 * Switching, merging and deleting translation branches (RF-11, data-model.md#branch-merge), through the API the
 * CLI calls and through the editor. Both run MergeBranch and DeleteBranch, so they agree.
 */
class BranchMergeTest extends TestCase
{
    use RefreshMongoDatabase;

    private const BRANCH = 'feature/login';

    private User $owner;

    private Project $project;

    private Actor $actor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->actor = Actor::user($this->owner);
        $this->project = app(CreateProject::class)->handle(
            $this->owner->currentTeam, 'Checkout', 'en', ['pt-BR'], $this->actor,
        );
        // Main: checkout:pay, en v1 and pt-BR v1.
        app(CreateKey::class)->handle($this->project, 'checkout', 'pay', 'Pay button', 'Pay', $this->actor, ['pt-BR' => 'Pagar']);
    }

    /**
     * @param  list<string>  $scopes
     * @return array<string, string>
     */
    private function auth(array $scopes = ['translations:read', 'translations:write']): array
    {
        [, $plain] = app(CreateApiToken::class)->handle($this->project, 'CI', $scopes, $this->actor);

        return ['Authorization' => "Bearer {$plain}", 'Accept' => 'application/json'];
    }

    private function url(string $path): string
    {
        return "/api/v1/projects/{$this->project->slug}{$path}";
    }

    private function onBranch(string $namespace, string $key, string $base, string $pt, string $branch = self::BRANCH): TranslationKey
    {
        return app(CreateKey::class)->handle($this->project, $namespace, $key, null, $base, $this->actor, ['pt-BR' => $pt], branch: $branch);
    }

    private function main(string $label = 'checkout:pay'): TranslationKey
    {
        [$namespace, $key] = explode(':', $label);

        return TranslationKey::where('project_id', $this->project->id)->where('namespace', $namespace)->where('key', $key)->sole();
    }

    /** @return array<string, string> */
    private function web(array $extra = []): array
    {
        return ['current_team' => $this->owner->currentTeam->slug, 'project' => $this->project->slug, ...$extra];
    }

    public function test_a_clean_merge_publishes_new_and_updated_keys_into_main_and_audits_each()
    {
        Http::fake();
        app(CreateWebhook::class)->handle($this->project, 'https://example.com/hook', ['key'], $this->actor);
        $this->onBranch('auth', 'title', 'Sign in', 'Entrar');
        $branchPay = $this->onBranch('checkout', 'pay', 'Pay now', 'Pagar agora');
        $this->assertSame(['en' => 1, 'pt-BR' => 1], $branchPay->base_versions);
        Http::assertNothingSent();
        $headers = $this->auth();

        $preview = $this->getJson($this->url('/branches/merge?branch='.rawurlencode(self::BRANCH)), $headers)->assertOk()->json('data');
        $this->assertSame(['created' => 1, 'updated' => 1, 'unchanged' => 0, 'conflict' => 0], $preview['counts']);
        $this->assertSame(['auth:title', 'checkout:pay'], array_column($preview['keys'], 'key'));
        $this->assertSame(['updated', 'updated'], array_column($preview['keys'][1]['translations'], 'change'));

        $this->postJson($this->url('/branches/merge'), ['branch' => self::BRANCH], $headers)
            ->assertOk()
            ->assertJsonPath('data.merged', ['auth:title', 'checkout:pay'])
            ->assertJsonPath('data.conflicts', []);

        $this->assertSame(0, TranslationKey::onBranch(self::BRANCH)->count());
        $title = $this->main('auth:title');
        $this->assertSame(['Sign in', 'approved'], [$title->translation('en')['value'], $title->translation('en')['state']]);
        $this->assertSame(['Entrar', 'draft'], [$title->translation('pt-BR')['value'], $title->translation('pt-BR')['state']]);
        $pay = $this->main();
        $this->assertSame(['Pay now', 2], [$pay->translation('en')['value'], $pay->translation('en')['version']]);
        $this->assertSame(['Pagar agora', 2], [$pay->translation('pt-BR')['value'], $pay->translation('pt-BR')['version']]);
        $this->assertSame('Pay button', $pay->description);

        $merged = AuditEvent::where('action', 'key.merged')->orderBy('subject.label')->get();
        $this->assertSame(['auth:title', 'checkout:pay'], $merged->pluck('subject.label')->all());
        $this->assertSame([$title->id, $pay->id], $merged->pluck('subject.id')->all());
        $this->assertArrayNotHasKey('branch', $merged[1]->subject);
        $this->assertSame(['before' => null, 'after' => self::BRANCH], $merged[1]->changes['branch']);
        $this->assertSame(['en', 'pt-BR'], $merged[0]->changes['merged']['after']);
        // The main writes are ordinary main events, and now reach webhooks.
        $this->assertSame(1, AuditEvent::where('action', 'key.created')->where('subject.label', 'auth:title')->whereNull('subject.branch')->count());
        Http::assertSent(fn (HttpRequest $request) => $request['action'] === 'key.merged');
    }

    public function test_a_text_changed_on_main_since_the_branch_took_it_needs_a_choice_against_the_current_version()
    {
        $this->onBranch('checkout', 'pay', 'Pay now', 'Pagar agora');
        app(SaveTranslation::class)->handle($this->project, $this->main(), 'en', 'Pay today', 1, $this->actor);
        $headers = $this->auth();

        $row = $this->getJson($this->url('/branches/merge?branch='.rawurlencode(self::BRANCH)), $headers)->assertOk()->json('data.keys.0');
        $this->assertSame('conflict', $row['change']);
        $this->assertSame(
            [['locale' => 'en', 'change' => 'conflict', 'branch' => 'Pay now', 'main' => 'Pay today', 'version' => 2],
                ['locale' => 'pt-BR', 'change' => 'updated', 'branch' => 'Pagar agora', 'main' => 'Pagar', 'version' => 1]],
            $row['translations'],
        );

        // No choice, or a choice made against an older main text: nothing is merged.
        foreach ([[], [['key' => 'checkout:pay', 'locale' => 'en', 'choice' => 'branch', 'version' => 1]]] as $choices) {
            $this->postJson($this->url('/branches/merge'), ['branch' => self::BRANCH, 'choices' => $choices], $headers)
                ->assertStatus(409)
                ->assertJsonPath('type', url('/docs/errors#merge-conflict'))
                ->assertJsonPath('conflicts.0.key', 'checkout:pay')
                ->assertJsonPath('conflicts.0.main', 'Pay today')
                ->assertJsonPath('conflicts.0.version', 2);
        }

        $this->assertSame(1, TranslationKey::onBranch(self::BRANCH)->count());
        $this->assertSame('Pagar', $this->main()->translation('pt-BR')['value']);
        $this->assertSame(0, AuditEvent::where('action', 'key.merged')->count());

        // Keep main's English, take the branch's Portuguese.
        $this->postJson($this->url('/branches/merge'), ['branch' => self::BRANCH, 'choices' => [
            ['key' => 'checkout:pay', 'locale' => 'en', 'choice' => 'main', 'version' => 2],
        ]], $headers)->assertOk()->assertJsonPath('data.merged', ['checkout:pay']);

        $pay = $this->main();
        $this->assertSame('Pay today', $pay->translation('en')['value']);
        $this->assertSame('Pagar agora', $pay->translation('pt-BR')['value']);
        $event = AuditEvent::where('action', 'key.merged')->sole();
        $this->assertSame(['pt-BR'], $event->changes['merged']['after']);
        $this->assertSame(['en'], $event->changes['kept']['after']);
    }

    public function test_choosing_the_branch_text_overwrites_main()
    {
        $this->onBranch('checkout', 'pay', 'Pay now', 'Pagar');
        app(SaveTranslation::class)->handle($this->project, $this->main(), 'en', 'Pay today', 1, $this->actor);

        app(MergeBranch::class)->handle($this->project, self::BRANCH, null, [
            ['key' => 'checkout:pay', 'locale' => 'en', 'choice' => 'branch', 'version' => 2],
        ], $this->actor);

        $pay = $this->main();
        $this->assertSame(['Pay now', 3], [$pay->translation('en')['value'], $pay->translation('en')['version']]);
        // pt-BR was the same on both sides: untouched.
        $this->assertSame(['Pagar', 1], [$pay->translation('pt-BR')['value'], $pay->translation('pt-BR')['version']]);
    }

    public function test_only_the_selected_keys_are_merged()
    {
        $this->onBranch('auth', 'title', 'Sign in', 'Entrar');
        $this->onBranch('auth', 'logout', 'Sign out', 'Sair');
        $headers = $this->auth();

        $this->postJson($this->url('/branches/merge'), ['branch' => self::BRANCH, 'keys' => ['auth:title']], $headers)
            ->assertOk()->assertJsonPath('data.merged', ['auth:title']);
        $this->assertSame(['auth:logout'], TranslationKey::onBranch(self::BRANCH)->get()->map->label()->all());
        $this->assertFalse(TranslationKey::where('key', 'logout')->exists());

        $this->postJson($this->url('/branches/merge'), ['branch' => self::BRANCH, 'keys' => ['auth:nope']], $headers)
            ->assertStatus(422)->assertJsonValidationErrors('branch');
        $this->assertSame(1, TranslationKey::onBranch(self::BRANCH)->count());
    }

    public function test_an_interrupted_merge_finishes_when_run_again()
    {
        $this->onBranch('checkout', 'pay', 'Pay now', 'Pagar agora');
        $real = app(SaveTranslation::class);
        // The worker dies after writing Portuguese, before the base text and before the branch key is removed.
        app()->instance(SaveTranslation::class, new class(app(AuditRecorder::class)) extends SaveTranslation
        {
            public function handle(Project $project, TranslationKey $key, string $locale, string $value, ?int $expectedVersion, Actor $actor): TranslationKey
            {
                if ($locale === 'en') {
                    throw new RuntimeException('Worker stopped.');
                }

                return parent::handle($project, $key, $locale, $value, $expectedVersion, $actor);
            }
        });

        try {
            app(MergeBranch::class)->handle($this->project, self::BRANCH, null, [], $this->actor);
            $this->fail('The merge should have stopped.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Worker stopped.', $exception->getMessage());
        }

        $this->assertSame('Pagar agora', $this->main()->translation('pt-BR')['value']);
        $this->assertSame('Pay', $this->main()->translation('en')['value']);
        $this->assertSame(1, TranslationKey::onBranch(self::BRANCH)->count());
        $this->assertSame(0, AuditEvent::where('action', 'key.merged')->count());

        app()->instance(SaveTranslation::class, $real);
        $preview = app(MergeBranch::class)->preview($this->project, self::BRANCH);
        $this->assertSame(['updated', 'unchanged'], array_column($preview['keys'][0]['translations'], 'change'));

        $result = app(MergeBranch::class)->handle($this->project, self::BRANCH, null, [], $this->actor);

        $this->assertSame(['checkout:pay'], $result['merged']);
        $pay = $this->main();
        $this->assertSame(['Pay now', 2], [$pay->translation('en')['value'], $pay->translation('en')['version']]);
        $this->assertSame(['Pagar agora', 2], [$pay->translation('pt-BR')['value'], $pay->translation('pt-BR')['version']]);
        $this->assertSame(0, TranslationKey::onBranch(self::BRANCH)->count());
        $this->assertSame(['en'], AuditEvent::where('action', 'key.merged')->sole()->changes['merged']['after']);
        $this->assertSame(1, TranslationKey::where('key', 'pay')->count());
    }

    public function test_a_key_already_on_main_with_the_same_texts_only_leaves_the_branch()
    {
        $this->onBranch('auth', 'title', 'Sign in', 'Entrar');
        // Someone published the same texts on main meanwhile.
        app(CreateKey::class)->handle($this->project, 'auth', 'title', null, 'Sign in', $this->actor, ['pt-BR' => 'Entrar']);

        $this->assertSame('unchanged', app(MergeBranch::class)->preview($this->project, self::BRANCH)['keys'][0]['change']);
        app(MergeBranch::class)->handle($this->project, self::BRANCH, null, [], $this->actor);

        $this->assertSame(1, $this->main('auth:title')->translation('en')['version']);
        $this->assertSame(0, TranslationKey::onBranch(self::BRANCH)->count());
        $this->assertArrayNotHasKey('merged', AuditEvent::where('action', 'key.merged')->sole()->changes);
    }

    public function test_deleting_a_branch_discards_only_its_keys_and_baselines()
    {
        Http::fake();
        app(CreateWebhook::class)->handle($this->project, 'https://example.com/hook', ['key', 'project'], $this->actor);
        $this->onBranch('checkout', 'pay', 'Pay now', 'Pagar agora');
        $this->onBranch('auth', 'title', 'Sign in', 'Entrar');
        $this->onBranch('cart', 'empty', 'Empty', 'Vazio', 'feature/cart');
        ImportBaseline::advance($this->project->id, 'en.json', 'en', 'checkout:pay', 'Pay now', self::BRANCH);
        ImportBaseline::advance($this->project->id, 'en.json', 'en', 'checkout:pay', 'Pay');

        $this->deleteJson($this->url('/branches?branch='.rawurlencode(self::BRANCH)), [], $this->auth())->assertForbidden();
        $headers = $this->auth(['translations:read', 'keys:delete']);
        $this->deleteJson($this->url('/branches?branch='.rawurlencode(self::BRANCH)), [], $headers)
            ->assertOk()->assertJsonPath('data.deleted', 2);

        $this->assertSame(0, TranslationKey::onBranch(self::BRANCH)->count());
        $this->assertSame(1, TranslationKey::onBranch('feature/cart')->count());
        $pay = $this->main();
        $this->assertSame(['Pay', 'Pagar'], [$pay->translation('en')['value'], $pay->translation('pt-BR')['value']]);
        $this->assertSame(['Pay'], ImportBaseline::where('project_id', $this->project->id)->get()->pluck('value')->all());

        $event = AuditEvent::where('action', 'branch.deleted')->sole();
        $this->assertSame(self::BRANCH, $event->subject['branch']);
        $this->assertSame(['auth:title', 'checkout:pay'], $event->changes['keys']['before']);
        Http::assertNothingSent();

        $this->deleteJson($this->url('/branches?branch='.rawurlencode(self::BRANCH)), [], $headers)->assertNotFound();
        $this->assertSame(['feature/cart'], array_column($this->getJson($this->url('/branches'), $headers)->json('data'), 'name'));
    }

    public function test_main_can_be_neither_merged_nor_deleted()
    {
        $headers = $this->auth(['translations:read', 'translations:write', 'keys:delete']);

        foreach (['main', ''] as $branch) {
            $this->getJson($this->url('/branches/merge?branch='.$branch), $headers)->assertStatus(422)->assertJsonValidationErrors('branch');
            $this->postJson($this->url('/branches/merge'), ['branch' => $branch], $headers)->assertStatus(422)->assertJsonValidationErrors('branch');
            $this->deleteJson($this->url('/branches?branch='.$branch), [], $headers)->assertStatus(422)->assertJsonValidationErrors('branch');
        }

        $this->actingAs($this->owner)->delete(route('branches.destroy', $this->web(['branch' => 'main'])))->assertSessionHasErrors('branch');
        $this->assertSame(1, TranslationKey::count());
        $this->assertSame(0, AuditEvent::where('action', 'branch.deleted')->count());
    }

    public function test_the_editor_switches_to_a_branch_and_edits_only_its_keys()
    {
        $branchPay = $this->onBranch('checkout', 'pay', 'Pay now', 'Pagar agora');
        $this->onBranch('cart', 'empty', 'Empty', 'Vazio', 'feature/cart');

        $this->actingAs($this->owner)->get(route('projects.show', $this->web(['branch' => self::BRANCH])))
            ->assertInertia(fn (Assert $page) => $page
                ->where('branch', self::BRANCH)
                ->where('branches', [['name' => 'feature/cart', 'keys' => 1], ['name' => self::BRANCH, 'keys' => 1]])
                ->has('keys.data', 1)
                ->where('keys.data.0.id', $branchPay->id)
                ->where('namespaces', ['checkout']));

        $this->get(route('projects.show', $this->web()))
            ->assertInertia(fn (Assert $page) => $page->where('branch', 'main')->has('keys.data', 1)->where('keys.data.0.id', $this->main()->id));

        // A save on a branch row changes that branch's key, not main's.
        $this->put(route('translations.update', $this->web(['key' => $branchPay->id, 'locale' => 'pt-BR'])), ['value' => 'Pagar já', 'version' => 1])
            ->assertSessionHasNoErrors();
        $this->assertSame('Pagar já', $branchPay->fresh()->translation('pt-BR')['value']);
        $this->assertSame('Pagar', $this->main()->translation('pt-BR')['value']);

        // A key added while the editor shows a branch goes on that branch.
        $this->post(route('keys.store', $this->web()), ['namespace' => 'auth', 'key' => 'title', 'value' => 'Sign in', 'branch' => self::BRANCH])
            ->assertSessionHasNoErrors();
        $this->assertSame(1, TranslationKey::onBranch(self::BRANCH)->where('key', 'title')->count());
        $this->assertFalse(TranslationKey::where('key', 'title')->exists());
    }

    public function test_the_editor_and_the_api_preview_and_merge_the_same_way()
    {
        $this->onBranch('auth', 'title', 'Sign in', 'Entrar');
        $this->onBranch('checkout', 'pay', 'Pay now', 'Pagar agora');
        app(SaveTranslation::class)->handle($this->project, $this->main(), 'en', 'Pay today', 1, $this->actor);

        $api = $this->getJson($this->url('/branches/merge?branch='.rawurlencode(self::BRANCH)), $this->auth())->assertOk()->json('data');
        $web = $this->actingAs($this->owner)->getJson(route('branches.preview', $this->web(['branch' => self::BRANCH])))->assertOk()->json();
        $this->assertSame($api, $web);

        $this->post(route('branches.merge', $this->web()), ['branch' => self::BRANCH, 'keys' => ['auth:title', 'checkout:pay'], 'choices' => []])
            ->assertSessionHasErrors('choices');
        $this->assertSame(2, TranslationKey::onBranch(self::BRANCH)->count());

        $this->post(route('branches.merge', $this->web()), ['branch' => self::BRANCH, 'keys' => ['auth:title', 'checkout:pay'], 'choices' => [
            ['key' => 'checkout:pay', 'locale' => 'en', 'choice' => 'branch', 'version' => 2],
        ]])->assertRedirect(route('projects.show', $this->web()));

        $this->assertSame(0, TranslationKey::onBranch(self::BRANCH)->count());
        $this->assertSame('Pay now', $this->main()->translation('en')['value']);
        $this->assertSame(2, AuditEvent::where('action', 'key.merged')->where('context.channel', 'web')->count());
    }

    public function test_only_people_who_can_change_the_project_merge_or_delete_a_branch()
    {
        $member = User::factory()->create();
        $this->owner->currentTeam->addMember($member, TeamRole::Member);
        $this->onBranch('auth', 'title', 'Sign in', 'Entrar');

        $this->actingAs($member)->getJson(route('branches.preview', $this->web(['branch' => self::BRANCH])))->assertForbidden();
        $this->post(route('branches.merge', $this->web()), ['branch' => self::BRANCH, 'keys' => ['auth:title']])->assertForbidden();
        $this->delete(route('branches.destroy', $this->web(['branch' => self::BRANCH])))->assertForbidden();
        $this->assertSame(1, TranslationKey::onBranch(self::BRANCH)->count());

        $this->actingAs($this->owner)->delete(route('branches.destroy', $this->web(['branch' => self::BRANCH])))
            ->assertRedirect(route('projects.show', $this->web()));
        $this->assertSame(0, TranslationKey::onBranch(self::BRANCH)->count());
        $this->assertSame(1, TranslationKey::count());
    }
}
