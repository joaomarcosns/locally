<?php

namespace Tests\Feature\Api\V1;

use App\Actions\ApiTokens\CreateApiToken;
use App\Actions\Notifications\SendReviewDigests;
use App\Actions\Projects\CreateProject;
use App\Actions\Projects\SetDelivery;
use App\Actions\Translations\ApproveTranslation;
use App\Actions\Translations\CreateKey;
use App\Actions\Webhooks\CreateWebhook;
use App\Audit\Actor;
use App\Models\AuditEvent;
use App\Models\ImportBaseline;
use App\Models\Project;
use App\Models\TranslationKey;
use App\Models\User;
use App\Support\ProjectProgress;
use App\Support\TranslationMemory;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use MongoDB\Driver\Exception\ServerException;
use Tests\RefreshMongoDatabase;
use Tests\TestCase;

/**
 * Translation branches (RF-11, data-model.md#branches): a key on a branch lives apart from main and from other
 * branches, and nothing that reads main by default (export, delivery, review, memory, search, webhooks) sees it.
 */
class BranchApiTest extends TestCase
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
        app(CreateKey::class)->handle($this->project, 'checkout', 'pay', null, 'Pay', Actor::user($this->owner), ['pt-BR' => 'Pagar']);
    }

    /**
     * @param  list<string>  $scopes
     * @return array<string, string>
     */
    private function auth(array $scopes = ['translations:read', 'translations:write']): array
    {
        [, $plain] = app(CreateApiToken::class)->handle($this->project, 'CI', $scopes, Actor::user($this->owner));

        return ['Authorization' => "Bearer {$plain}", 'Accept' => 'application/json'];
    }

    private function url(string $path = ''): string
    {
        return "/api/v1/projects/{$this->project->slug}{$path}";
    }

    private function keyUrl(string $branch, string $suffix = ''): string
    {
        return $this->url('/keys/'.rawurlencode('checkout:pay').$suffix).'?branch='.rawurlencode($branch);
    }

    /** @param  array<string, string>  $headers */
    private function createOn(string $branch, string $base, array $headers): void
    {
        $this->postJson($this->url('/keys'), [
            'branch' => $branch, 'namespace' => 'checkout', 'key' => 'pay', 'translations' => ['en' => $base, 'pt-BR' => "{$base} (pt)"],
        ], $headers)->assertCreated()->assertJsonPath('data.branch', $branch);
    }

    public function test_the_same_key_lives_apart_on_main_and_two_branches()
    {
        $headers = $this->auth();
        $this->createOn('feature/login', 'Pay with login', $headers);
        $this->createOn('feature/cart', 'Pay for cart', $headers);

        // The name is unique per branch, not per project.
        $this->postJson($this->url('/keys'), ['branch' => 'feature/login', 'namespace' => 'checkout', 'key' => 'pay'], $headers)
            ->assertStatus(409)->assertJsonPath('type', url('/docs/errors#key-exists'));
        $this->assertSame(3, TranslationKey::onBranch('feature/login')->count() + TranslationKey::onBranch('feature/cart')->count() + TranslationKey::count());

        $this->getJson($this->keyUrl('feature/login'), $headers)->assertOk()->assertJsonPath('data.translations.en.value', 'Pay with login');
        $this->getJson($this->keyUrl('feature/cart'), $headers)->assertOk()->assertJsonPath('data.translations.en.value', 'Pay for cart');
        $this->getJson($this->keyUrl('main'), $headers)->assertOk()->assertJsonPath('data.translations.en.value', 'Pay')->assertJsonPath('data.branch', 'main');

        $list = $this->getJson($this->url('/keys?branch=feature/cart'), $headers)->assertOk()->json('data');
        $this->assertSame([['checkout:pay', 'feature/cart', 'Pay for cart']], array_map(fn ($key) => [$key['id'], $key['branch'], $key['translations']['en']['value']], $list));

        // A write on one branch touches only that branch's document.
        $this->patchJson($this->keyUrl('feature/login'), ['tags' => ['auth'], 'expected_version' => 1], $headers)->assertOk();
        $this->putJson($this->keyUrl('feature/login', '/translations/pt-BR'), ['value' => 'Pagar com login', 'expected_version' => 1], $headers)
            ->assertOk()->assertJsonPath('data.translations.pt-BR.value', 'Pagar com login');
        $this->postJson($this->keyUrl('feature/login', '/translations/pt-BR/state'), ['state' => 'reviewed', 'expected_version' => 2], $headers)->assertOk();

        $main = TranslationKey::sole();
        $this->assertSame('Pagar', $main->translation('pt-BR')['value']);
        $this->assertSame([], $main->tags);
        $this->assertSame('Pay for cart (pt)', TranslationKey::onBranch('feature/cart')->sole()->translation('pt-BR')['value']);

        $event = AuditEvent::where('action', 'translation.updated')->where('subject.locale', 'pt-BR')->orderByDesc('occurred_at')->orderByDesc('_id')->first();
        $this->assertSame('feature/login', $event->subject['branch']);
        $this->assertSame('feature/login', AuditEvent::where('action', 'key.updated')->sole()->subject['branch']);
        $this->assertArrayNotHasKey('branch', AuditEvent::where('action', 'key.created')->where('actor.type', 'user')->sole()->subject);
    }

    public function test_a_key_on_another_branch_is_not_found()
    {
        $headers = $this->auth(['translations:read', 'translations:write', 'keys:delete']);
        $this->postJson($this->url('/keys'), ['branch' => 'feature/login', 'namespace' => 'auth', 'key' => 'title', 'translations' => ['en' => 'Sign in']], $headers)->assertCreated();
        $url = fn (string $branch, string $suffix = '') => $this->url('/keys/'.rawurlencode('auth:title').$suffix).'?branch='.rawurlencode($branch);

        // Main (with or without ?branch=main) and another branch do not see it, for reads and writes alike.
        $this->getJson($this->url('/keys/'.rawurlencode('auth:title')), $headers)->assertNotFound();
        $this->getJson($url('main'), $headers)->assertNotFound();
        $this->getJson($url('feature/cart'), $headers)->assertNotFound();
        $this->putJson($url('feature/cart', '/translations/en'), ['value' => 'Hijack', 'expected_version' => 1], $headers)->assertNotFound();
        $this->patchJson($url('feature/cart'), ['description' => 'Hijack', 'expected_version' => 1], $headers)->assertNotFound();
        $this->deleteJson($url('feature/cart'), [], $headers)->assertNotFound();
        $this->assertSame([], $this->getJson($this->url('/keys?branch=feature/cart'), $headers)->json('data'));
        $this->assertSame('Sign in', TranslationKey::onBranch('feature/login')->sole()->translation('en')['value']);

        $this->getJson($this->url('/keys?branch='.rawurlencode('../main')), $headers)->assertStatus(422)->assertJsonValidationErrors('branch');
        $this->getJson($this->url('/keys?branch=-x'), $headers)->assertStatus(422);

        // Delete and restore stay on the key's own branch.
        $this->deleteJson($url('feature/login'), [], $headers)->assertNoContent();
        $this->postJson($url('main', '/restore'), [], $headers)->assertNotFound();
        $this->postJson($url('feature/login', '/restore'), [], $headers)->assertCreated()->assertJsonPath('data.branch', 'feature/login');
        $this->assertSame(1, TranslationKey::onBranch('feature/login')->count());
        $this->assertFalse(TranslationKey::where('key', 'title')->exists());
    }

    public function test_old_clients_keep_working_on_main()
    {
        $headers = $this->auth();
        $this->createOn('feature/login', 'Pay with login', $headers);

        // No branch field anywhere: the requests of clients written before branches.
        $this->getJson($this->url('/keys'), $headers)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.translations.en.value', 'Pay');
        $this->putJson($this->url('/keys/'.rawurlencode('checkout:pay').'/translations/pt-BR'), ['value' => 'Pagar já', 'expected_version' => 1], $headers)
            ->assertOk()->assertJsonPath('data.branch', 'main');
        $this->postJson($this->url('/keys'), ['namespace' => 'checkout', 'key' => 'pay'], $headers)->assertStatus(409);
        $this->postJson($this->url('/keys'), ['namespace' => 'checkout', 'key' => 'back', 'translations' => ['en' => 'Back']], $headers)->assertCreated();

        $this->assertSame(2, TranslationKey::count());
        $this->assertSame('Pay with login (pt)', TranslationKey::onBranch('feature/login')->sole()->translation('pt-BR')['value']);
    }

    public function test_branch_keys_stay_out_of_export_delivery_review_memory_search_and_webhooks()
    {
        $actor = Actor::user($this->owner);
        app(SetDelivery::class)->handle($this->project, true, $this->project->fresh()->version, $actor);
        app(ApproveTranslation::class)->handle($this->project, TranslationKey::sole(), 'pt-BR', 1, null, $actor);
        $from = CarbonImmutable::now()->subWeek();
        $until = CarbonImmutable::now();
        $history = ProjectProgress::history($this->project, $from, $until);
        Http::fake();
        app(CreateWebhook::class)->handle($this->project, 'https://example.com/hook', ['key', 'translation'], $actor);

        $headers = $this->auth();
        $this->createOn('feature/login', 'Pay with login', $headers);
        $this->postJson($this->url('/keys'), ['branch' => 'feature/login', 'namespace' => 'branchonly', 'key' => 'hello', 'translations' => ['en' => 'Pay', 'pt-BR' => 'Olá']], $headers)->assertCreated();
        $branchKey = TranslationKey::onBranch('feature/login')->where('namespace', 'branchonly')->sole();
        app(ApproveTranslation::class)->handle($this->project, $branchKey, 'pt-BR', 1, null, $actor);

        Http::assertNothingSent();
        $this->assertSame(0, app(SendReviewDigests::class)->handle());

        $export = $this->get($this->url('/locales/pt-BR/translations'), $headers)->assertOk()->json();
        $this->assertSame(['checkout' => ['pay' => 'Pagar']], $export);
        $this->get('/api/v1/delivery/'.$this->project->fresh()->delivery_key.'/pt-BR')->assertOk()->assertExactJson(['checkout' => ['pay' => 'Pagar']]);

        $team = $this->owner->currentTeam->slug;
        $review = $this->actingAs($this->owner)->get(route('projects.review', ['current_team' => $team, 'project' => $this->project->slug]))
            ->assertOk()->viewData('page')['props'];
        $this->assertSame(['pt-BR' => 0], (array) $review['counts']);

        $editor = $this->actingAs($this->owner)->get(route('projects.show', ['current_team' => $team, 'project' => $this->project->slug, 'search' => 'Pay']))
            ->assertOk()->viewData('page')['props'];
        $this->assertSame(['checkout:pay'], array_map(fn ($row) => $row['namespace'].':'.$row['key'], $editor['keys']['data']));
        $this->assertSame(['checkout'], TranslationKey::namespacesIn($this->project->id));

        $memory = TranslationMemory::find(TranslationMemory::projectsFor($this->project), 'en', 'pt-BR', 'Pay', null);
        $this->assertSame(['checkout:pay'], array_column($memory, 'key'));

        $this->assertSame(1, ProjectProgress::for([$this->project])[$this->project->id]['total']);
        $this->assertSame($history, ProjectProgress::history($this->project, $from, $until));
    }

    public function test_a_branch_import_reads_and_writes_only_that_branch_and_its_baselines()
    {
        Storage::fake('local');
        $headers = $this->auth();
        $import = fn (string $content, ?string $branch) => $this->post($this->url('/imports'), array_filter([
            'file' => UploadedFile::fake()->createWithContent('en.json', $content),
            'locale' => 'en',
            'format' => 'json',
            'namespace' => 'checkout',
            'mode' => 'overwrite',
            'branch' => $branch,
        ]), $headers)->assertStatus(202);

        $import(json_encode(['pay' => 'Pay on branch', 'login' => 'Sign in']), 'feature/login')
            ->assertJsonPath('data.branch', 'feature/login')
            ->assertJsonPath('data.counts.created', 2);

        $this->assertSame('Pay', TranslationKey::sole()->translation('en')['value']);
        $this->assertSame(['checkout:login', 'checkout:pay'], TranslationKey::onBranch('feature/login')->orderBy('key')->get()->map->label()->all());
        $this->assertSame(['checkout:login' => 'Sign in', 'checkout:pay' => 'Pay on branch'], collect(ImportBaseline::valuesFor($this->project->id, 'en.json', 'en', 'feature/login'))->sortKeys()->all());
        $this->assertSame([], ImportBaseline::valuesFor($this->project->id, 'en.json', 'en'));

        // The same file on main compares with main only: the branch's baselines do not make a conflict here.
        $import(json_encode(['pay' => 'Pay now']), null)->assertJsonPath('data.branch', 'main')->assertJsonPath('data.counts.updated', 1);
        $this->assertSame('Pay now', TranslationKey::sole()->translation('en')['value']);
        $this->assertSame('Pay on branch', TranslationKey::onBranch('feature/login')->where('key', 'pay')->sole()->translation('en')['value']);
        $this->assertSame(['checkout:pay' => 'Pay now'], ImportBaseline::valuesFor($this->project->id, 'en.json', 'en'));
        $this->assertSame('feature/login', AuditEvent::where('action', 'import.completed')->orderBy('occurred_at')->orderBy('_id')->first()->subject['branch']);
    }

    public function test_the_migration_keeps_existing_keys_on_main_and_can_run_again()
    {
        $collection = DB::connection('mongodb')->getCollection('translation_keys');
        // A key written before branches: no branch field at all.
        $collection->insertOne(['project_id' => $this->project->id, 'namespace' => 'legacy', 'key' => 'title', 'translations' => (object) [], 'version' => 1]);
        $migration = require database_path('migrations/2027_01_02_000001_scope_keys_by_branch.php');

        // Interrupted after the new index, then run again; then run once more.
        DB::connection('mongodb')->getCollection('import_baselines')->createIndex(['project_id' => 1, 'source' => 1, 'locale' => 1, 'key' => 1], ['unique' => true]);
        $collection->createIndex(['project_id' => 1, 'namespace' => 1, 'key' => 1], ['unique' => true]);
        $migration->up();
        $migration->up();

        $indexes = fn (string $name) => array_map(fn ($index) => $index->getName(), iterator_to_array(DB::connection('mongodb')->getCollection($name)->listIndexes()));
        $this->assertContains('project_id_1_branch_1_namespace_1_key_1', $indexes('translation_keys'));
        $this->assertNotContains('project_id_1_namespace_1_key_1', $indexes('translation_keys'));
        $this->assertContains('project_id_1_branch_1_source_1_locale_1_key_1', $indexes('import_baselines'));
        $this->assertNotContains('project_id_1_source_1_locale_1_key_1', $indexes('import_baselines'));

        $headers = $this->auth();
        $this->getJson($this->url('/keys/'.rawurlencode('legacy:title')), $headers)->assertOk()->assertJsonPath('data.branch', 'main');
        $this->postJson($this->url('/keys'), ['namespace' => 'legacy', 'key' => 'title'], $headers)->assertStatus(409);
        $this->postJson($this->url('/keys'), ['branch' => 'next', 'namespace' => 'legacy', 'key' => 'title'], $headers)->assertCreated();

        // The unique index itself refuses a second main copy, whatever the application checks.
        $this->expectException(ServerException::class);
        $collection->insertOne(['project_id' => $this->project->id, 'branch' => null, 'namespace' => 'legacy', 'key' => 'title']);
    }
}
