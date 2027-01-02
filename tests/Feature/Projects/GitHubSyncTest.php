<?php

namespace Tests\Feature\Projects;

use App\Actions\GitHub\ConnectGitHub;
use App\Actions\GitHub\SyncGitHubPullRequest;
use App\Actions\Projects\CreateProject;
use App\Actions\Translations\ApproveTranslation;
use App\Actions\Translations\CreateKey;
use App\Actions\Translations\SaveTranslation;
use App\Audit\Actor;
use App\Enums\TeamRole;
use App\GitHub\GitHubException;
use App\Jobs\SyncGitHub;
use App\Models\AuditEvent;
use App\Models\GitHubConnection;
use App\Models\Project;
use App\Models\TranslationKey;
use App\Models\User;
use App\Support\TranslationFile;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Tests\RefreshMongoDatabase;
use Tests\Support\FakeGitHub;
use Tests\TestCase;

class GitHubSyncTest extends TestCase
{
    use RefreshMongoDatabase;

    private User $owner;

    private Project $project;

    private FakeGitHub $github;

    protected function setUp(): void
    {
        parent::setUp();

        $this->github = new FakeGitHub;
        $this->owner = User::factory()->create();
        $this->project = app(CreateProject::class)->handle(
            $this->owner->currentTeam, 'Checkout', 'en', ['pt-BR', 'es'], Actor::user($this->owner),
        );
    }

    /** @return array{current_team: string, project: string} */
    private function params(): array
    {
        return ['current_team' => $this->owner->currentTeam->slug, 'project' => $this->project->slug];
    }

    private function connect(string $path = 'lang/{locale}.json', string $format = 'json-flat'): GitHubConnection
    {
        return app(ConnectGitHub::class)->handle($this->project, FakeGitHub::USER_TOKEN, 'acme/app', 'main', $path, $format, Actor::user($this->owner));
    }

    /** A pt-BR text saved as a draft, waiting for review. */
    private function draft(string $name, string $value, string $locale = 'pt-BR'): TranslationKey
    {
        $key = TranslationKey::where('project_id', $this->project->id)->where('key', $name)->first()
            ?? app(CreateKey::class)->handle($this->project, 'common', $name, null, ucfirst($name), Actor::user($this->owner));

        return app(SaveTranslation::class)->handle($this->project, $key, $locale, $value, null, Actor::user($this->owner));
    }

    private function approve(TranslationKey $key, string $locale = 'pt-BR'): TranslationKey
    {
        return app(ApproveTranslation::class)->handle($this->project, $key, $locale, $key->translation($locale)['version'], null, Actor::user($this->owner));
    }

    private function sync(): string
    {
        return app(SyncGitHubPullRequest::class)->handle(GitHubConnection::sole());
    }

    private function assertNoSecret(string $text): void
    {
        foreach ([FakeGitHub::USER_TOKEN, FakeGitHub::INSTALLATION_TOKEN, FakeGitHub::CLIENT_SECRET, FakeGitHub::CODE, 'PRIVATE KEY'] as $secret) {
            $this->assertStringNotContainsString($secret, $text);
        }
    }

    public function test_owners_bind_a_repository_they_reach_through_github_sign_in_and_no_credential_is_kept()
    {
        $member = User::factory()->create();
        $this->owner->currentTeam->addMember($member, TeamRole::Member);
        $body = ['repository' => 'acme/app', 'base_branch' => 'main', 'path' => 'lang/{locale}.json', 'format' => 'json'];

        $this->actingAs($member)->post(route('github.store', $this->params()), $body)->assertForbidden();

        $redirect = $this->actingAs($this->owner)->post(route('github.store', $this->params()), $body);
        $this->assertStringStartsWith('https://github.test/login/oauth/authorize?', $redirect->headers->get('Location'));
        $state = session('github.connect.state');
        $this->assertStringContainsString('state='.$state, $redirect->headers->get('Location'));

        // A forged or replayed callback binds nothing, and uses up the pending connection.
        $this->get(route('github.callback', ['state' => 'forged', 'code' => FakeGitHub::CODE]))->assertForbidden();
        $this->get(route('github.callback', ['state' => $state, 'code' => FakeGitHub::CODE]))->assertForbidden();
        $this->assertSame(0, GitHubConnection::count());

        $this->post(route('github.store', $this->params()), $body);
        $this->get(route('github.callback', ['state' => session('github.connect.state'), 'code' => FakeGitHub::CODE]))
            ->assertRedirect(route('projects.settings', $this->params()))
            ->assertSessionHasNoErrors();

        $connection = GitHubConnection::sole();
        $this->assertSame([FakeGitHub::INSTALLATION, 'acme/app', 'main', 'locally/checkout', 'lang/{locale}.json', 'json', 'active'], [
            $connection->installation_id, $connection->repository, $connection->base_branch, $connection->head_branch, $connection->path, $connection->format, $connection->status,
        ]);

        $event = AuditEvent::where('action', 'github.connected')->sole();
        $this->assertSame(['type' => 'github_connection', 'id' => $connection->id, 'label' => 'acme/app'], $event->subject);
        $this->assertSame(['before' => null, 'after' => 'lang/{locale}.json'], $event->changes['path']);

        $page = $this->get(route('projects.settings', $this->params()))
            ->assertInertia(fn ($page) => $page->where('github.available', true)->where('github.connection.repository', 'acme/app'));
        $this->assertNoSecret($page->getContent());
        $this->assertNoSecret(json_encode(DB::connection('mongodb')->getCollection('github_connections')->findOne()->getArrayCopy()));
        $this->assertNoSecret(json_encode(AuditEvent::all()->toArray()));
        $this->assertNoSecret(json_encode(session()->all()));

        $this->actingAs($member)->get(route('projects.settings', $this->params()))->assertInertia(fn ($page) => $page->where('github', null));

        $this->actingAs($this->owner)->delete(route('github.destroy', $this->params()))->assertSessionHasNoErrors();
        $this->assertSame(0, GitHubConnection::count());
        $this->assertSame(['before' => 'acme/app', 'after' => null], AuditEvent::where('action', 'github.disconnected')->sole()->changes['repository']);
    }

    public function test_a_repository_the_person_cannot_write_to_through_the_app_is_not_bound()
    {
        $form = ['repository' => 'acme/app', 'base_branch' => 'main', 'path' => 'lang/{locale}.json', 'format' => 'json'];
        $this->actingAs($this->owner);

        // Not in their installations, then readable but not writable by them.
        foreach ([['someone-else/private' => true], ['acme/app' => false]] as $repositories) {
            $this->github->userRepositories = $repositories;
            $this->post(route('github.store', $this->params()), $form);
            $this->get(route('github.callback', ['state' => session('github.connect.state'), 'code' => FakeGitHub::CODE]))
                ->assertSessionHasErrors('github');
        }

        $this->assertSame(0, GitHubConnection::count());
        $this->assertSame(0, AuditEvent::where('action', 'like', 'github.%')->count());

        $this->expectException(InvalidArgumentException::class);
        $this->github->userRepositories = ['acme/app' => true];
        app(ConnectGitHub::class)->handle($this->project, FakeGitHub::USER_TOKEN, 'acme/app', 'no-such-branch', 'lang/{locale}.json', 'json', Actor::user($this->owner));
    }

    public function test_file_layouts_that_leave_the_repository_or_the_layout_are_refused()
    {
        $form = ['repository' => 'acme/app', 'base_branch' => 'main', 'path' => 'lang/{locale}.json', 'format' => 'json'];
        $this->actingAs($this->owner);

        // The form refuses them before anyone is sent to GitHub (the route allows 10 tries a minute).
        foreach (['../{locale}.json', '/etc/{locale}.json', 'lang\\{locale}.json'] as $path) {
            $this->post(route('github.store', $this->params()), [...$form, 'path' => $path])->assertSessionHasErrors('path');
        }

        foreach (['../main', 'main.lock'] as $branch) {
            $this->post(route('github.store', $this->params()), [...$form, 'base_branch' => $branch])->assertSessionHasErrors('base_branch');
        }

        $this->post(route('github.store', $this->params()), [...$form, 'repository' => '../acme'])->assertSessionHasErrors('repository');
        $this->assertNull(session('github.connect'));

        // The Action refuses them as well, without calling GitHub.
        $bad = ['../{locale}.json', '/etc/{locale}.json', 'lang/../../{locale}.json', 'lang//{locale}.json', './{locale}.json', '.git/hooks/{locale}',
            'lang\\{locale}.json', 'lang/en.json', '{locale}/{locale}.json', 'lang/{locale}.json?x', 'lang/{other}/{locale}.json', 'lang/%2e%2e/{locale}.json', "lang/{locale}.json\n"];

        foreach ($bad as $path) {
            try {
                $this->connect($path);
                $this->fail("The layout {$path} was accepted.");
            } catch (InvalidArgumentException) {
            }
        }

        foreach (['..', 'a..b', '/main', '-x', 'main.lock', 'a b', 'main/', 'locally/checkout', "main\n"] as $branch) {
            try {
                app(ConnectGitHub::class)->handle($this->project, FakeGitHub::USER_TOKEN, 'acme/app', $branch, 'lang/{locale}.json', 'json', Actor::user($this->owner));
                $this->fail("The branch {$branch} was accepted.");
            } catch (InvalidArgumentException) {
            }
        }

        $this->assertSame([], $this->github->requests);
        $this->assertSame(0, GitHubConnection::count());

        // A locale is checked again where it is put into the path.
        $connection = new GitHubConnection(['path' => 'lang/{locale}.json']);
        $this->assertSame('lang/pt-BR.json', $connection->pathFor('pt-BR'));
        $this->expectException(InvalidArgumentException::class);
        $connection->pathFor('../../etc/passwd');
    }

    public function test_an_approval_opens_one_pull_request_with_approved_texts_only()
    {
        $this->connect();
        $this->draft('checkout', 'Finalizar compra');
        $this->approve($this->draft('cancel', 'Cancelar'));
        // Drafts, reviewed texts and languages with nothing approved stay out; the base file is the developers'.
        $this->draft('checkout', 'Pagar', 'es');

        $this->assertSame([['number' => 1, 'head' => 'locally/checkout', 'base' => 'main', 'state' => 'open', 'title' => 'Update translations from Locally']], $this->github->pulls);
        $files = $this->github->files('locally/checkout');
        $this->assertSame(['common:cancel' => 'Cancelar'], json_decode($files['lang/pt-BR.json'], true));
        $this->assertArrayNotHasKey('lang/es.json', $files);
        $this->assertSame("{}\n", $files['lang/en.json']);
        $this->assertArrayNotHasKey('lang/pt-BR.json', $this->github->files('main'));

        $connection = GitHubConnection::sole();
        $this->assertSame([1, 'https://github.test/acme/app/pull/1'], [$connection->pull_request_number, $connection->pull_request_url]);
        $event = AuditEvent::where('action', 'github.pull_request_opened')->sole();
        $this->assertSame(['pull_request' => ['before' => null, 'after' => 1], 'files' => ['before' => null, 'after' => ['lang/pt-BR.json']]], $event->changes);
        $this->assertSame('system', $event->actor['type']);
        $this->assertNoSecret(json_encode(AuditEvent::all()->toArray()));
    }

    public function test_parallel_approvals_are_batched_into_one_delayed_sync_and_one_commit()
    {
        $this->connect();
        $checkout = $this->draft('checkout', 'Finalizar compra');
        $cancel = $this->draft('cancel', 'Cancelar');
        Queue::fake();

        app(ApproveTranslation::class)->handleMany($this->project, [
            ['key' => $checkout->id, 'locale' => 'pt-BR', 'version' => $checkout->translation('pt-BR')['version']],
            ['key' => $cancel->id, 'locale' => 'pt-BR', 'version' => $cancel->translation('pt-BR')['version']],
        ], true, Actor::user($this->owner));
        $this->approve($this->draft('back', 'Voltar'));

        Queue::assertPushed(SyncGitHub::class, 1);
        Queue::assertPushed(SyncGitHub::class, fn (SyncGitHub $job) => $job->delay !== null && $job->connectionId === GitHubConnection::sole()->id);

        (new SyncGitHub(GitHubConnection::sole()->id))->handle(app(SyncGitHubPullRequest::class));

        $this->assertSame(1, $this->github->count('POST /repos/acme/app/git/commits'));
        $this->assertSame(['common:back' => 'Voltar', 'common:cancel' => 'Cancelar', 'common:checkout' => 'Finalizar compra'], json_decode($this->github->files('locally/checkout')['lang/pt-BR.json'], true));
    }

    public function test_runs_never_overlap_per_connection()
    {
        $connection = $this->connect();
        $job = new SyncGitHub($connection->id);
        $middleware = $job->middleware()[0];
        $this->assertInstanceOf(WithoutOverlapping::class, $middleware);

        $lock = Cache::lock($middleware->getLockKey($job), 600);
        $lock->get();
        $this->approve($this->draft('cancel', 'Cancelar'));
        $this->assertSame([], $this->github->pulls, 'A run started while another held the connection.');

        // The queue runs the released job again once the other run is done.
        $lock->release();
        SyncGitHub::dispatchSync($connection->id);
        $this->assertCount(1, $this->github->pulls);
        $this->assertSame(['common:cancel' => 'Cancelar'], json_decode($this->github->files('locally/checkout')['lang/pt-BR.json'], true));
    }

    public function test_repeated_deliveries_and_no_diff_change_nothing()
    {
        // main already holds exactly what Locally would write.
        $this->github->push('main', ['lang/pt-BR.json' => TranslationFile::render(['common:cancel' => 'Cancelar'], 'json-flat', 'pt-BR')]);
        $this->connect();
        $this->approve($this->draft('cancel', 'Cancelar'));

        $this->assertSame([], $this->github->pulls);
        $this->assertSame(0, $this->github->count('POST /repos/acme/app/git/commits'));
        $this->assertSame(0, AuditEvent::where('action', 'like', 'github.pull_request%')->count());

        $this->approve($this->draft('back', 'Voltar'));
        $this->assertCount(1, $this->github->pulls);
        $events = AuditEvent::count();

        $this->assertSame('unchanged', $this->sync());
        $this->assertSame('unchanged', $this->sync());
        $this->assertSame(1, $this->github->count('POST /repos/acme/app/git/commits'));
        $this->assertCount(1, $this->github->pulls);
        $this->assertSame($events, AuditEvent::count());
    }

    public function test_new_approvals_update_the_open_pull_request_without_losing_pushed_commits()
    {
        $this->connect();
        $this->approve($this->draft('cancel', 'Cancelar'));
        $this->github->push('locally/checkout', ['NOTES.md' => 'reviewer note']);

        $this->approve($this->draft('back', 'Voltar'));

        $this->assertCount(1, $this->github->pulls);
        $files = $this->github->files('locally/checkout');
        $this->assertSame('reviewer note', $files['NOTES.md']);
        $this->assertSame(['common:back' => 'Voltar', 'common:cancel' => 'Cancelar'], json_decode($files['lang/pt-BR.json'], true));
        $event = AuditEvent::where('action', 'github.pull_request_updated')->sole();
        $this->assertSame(['files' => ['before' => null, 'after' => ['lang/pt-BR.json']]], $event->changes);
    }

    public function test_a_merged_pull_request_is_followed_by_a_new_one_for_new_changes()
    {
        $this->connect();
        $this->approve($this->draft('cancel', 'Cancelar'));
        $this->github->merge(1);

        // Nothing new since the merge: no pull request.
        $this->assertSame('unchanged', $this->sync());
        $this->assertSame([], $this->github->openPulls());

        $this->approve($this->draft('back', 'Voltar'));

        $this->assertSame([2], array_column($this->github->openPulls(), 'number'));
        $this->assertSame($this->github->branches['main'], $this->github->commits[$this->github->branches['locally/checkout']]['parents'][0]);
        $this->assertSame(['common:back' => 'Voltar', 'common:cancel' => 'Cancelar'], json_decode($this->github->files('locally/checkout')['lang/pt-BR.json'], true));
        $this->assertSame(2, GitHubConnection::sole()->pull_request_number);
        $this->assertSame(
            [['before' => null, 'after' => 1], ['before' => 1, 'after' => 2]],
            AuditEvent::where('action', 'github.pull_request_opened')->orderBy('_id')->get()->pluck('changes.pull_request')->all(),
        );
    }

    public function test_a_retry_reconciles_with_what_github_already_holds()
    {
        $this->connect();
        $key = $this->draft('cancel', 'Cancelar');
        $this->github->failures['POST /repos/acme/app/pulls'] = 1;

        try {
            $this->approve($key);
            $this->fail('The failed pull request was not reported.');
        } catch (GitHubException $exception) {
            $this->assertSame('Opening the pull request failed: HTTP 500.', $exception->getMessage());
        }

        $this->assertSame('Opening the pull request failed: HTTP 500.', GitHubConnection::sole()->last_error);
        $this->assertSame([], $this->github->pulls);

        // The branch was pushed before the failure: the retry resets it from main and opens the pull request once.
        $this->assertSame('opened', $this->sync());
        $this->assertCount(1, $this->github->pulls);
        $this->assertNull(GitHubConnection::sole()->last_error);

        // A pull request GitHub opened without Locally recording it is adopted, not opened again.
        GitHubConnection::sole()->update(['pull_request_number' => null]);
        $this->assertSame('opened', $this->sync());
        $this->assertCount(1, $this->github->pulls);
        $this->assertSame(1, GitHubConnection::sole()->pull_request_number);
        $this->assertSame(2, $this->github->count('POST /repos/acme/app/pulls'));
    }

    public function test_a_rejected_app_key_is_retried_and_does_not_end_the_connection()
    {
        $this->connect();
        // The token request is signed with an app ID GitHub does not know.
        config(['services.github.app_id' => '9999']);

        try {
            $this->approve($this->draft('cancel', 'Cancelar'));
            $this->fail('The rejected key was not reported.');
        } catch (GitHubException $exception) {
            $this->assertSame('Creating an installation token failed: HTTP 401.', $exception->getMessage());
        }

        $this->assertSame('active', GitHubConnection::sole()->status);
        $this->assertSame(0, AuditEvent::where('action', 'github.revoked')->count());
    }

    public function test_a_revoked_installation_stops_syncing_once_until_someone_reconnects()
    {
        $this->connect();
        $this->approve($this->draft('cancel', 'Cancelar'));
        $this->github->revoked = true;
        $writes = $this->github->count('POST /repos/acme/app/git/commits');

        $this->approve($this->draft('back', 'Voltar'));
        $this->assertSame('revoked', $this->sync());

        $connection = GitHubConnection::sole();
        $this->assertSame('revoked', $connection->status);
        $this->assertSame(1, AuditEvent::where('action', 'github.revoked')->count());
        $this->assertSame($writes, $this->github->count('POST /repos/acme/app/git/commits'));

        Queue::fake();
        $this->approve($this->draft('next', 'Próximo'));
        Queue::assertNotPushed(SyncGitHub::class);

        $this->actingAs($this->owner)->get(route('projects.settings', $this->params()))
            ->assertInertia(fn ($page) => $page->where('github.connection.status', 'revoked'));
        $this->assertNoSecret(json_encode(AuditEvent::all()->toArray()));
    }
}
