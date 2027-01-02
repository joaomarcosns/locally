<?php

namespace Tests\Feature\Projects;

use App\Actions\Notifications\SendReviewDigests;
use App\Actions\Projects\CreateProject;
use App\Actions\Translations\CreateKey;
use App\Actions\Webhooks\ConnectSlack;
use App\Actions\Webhooks\CreateWebhook;
use App\Actions\Webhooks\DeleteWebhook;
use App\Audit\Actor;
use App\Enums\TeamRole;
use App\Jobs\DeliverWebhook;
use App\Models\AuditEvent;
use App\Models\Project;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Notifications\ReviewDigest;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use RuntimeException;
use Tests\RefreshMongoDatabase;
use Tests\TestCase;

class WebhookTest extends TestCase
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

    /** @return array{current_team: string, project: string} */
    private function params(): array
    {
        return ['current_team' => $this->owner->currentTeam->slug, 'project' => $this->project->slug];
    }

    public function test_owners_add_a_webhook_whose_secret_is_shown_once_and_stored_encrypted()
    {
        $member = User::factory()->create();
        $this->owner->currentTeam->addMember($member, TeamRole::Member);
        // An IP literal: the public-address check needs no DNS lookup, so the test runs offline.
        $body = ['url' => 'https://93.184.215.14/hook', 'events' => ['translation', 'key']];

        $this->actingAs($member)->post(route('webhooks.store', $this->params()), $body)->assertForbidden();
        $this->actingAs($this->owner)->post(route('webhooks.store', $this->params()), $body)
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('newSecret');

        $webhook = Webhook::sole();
        $this->assertStringNotContainsString('whsec_', (string) DB::connection('mongodb')->getCollection('webhooks')->findOne()['secret']);
        $this->assertSame(['translation', 'key'], $webhook->events);
        $this->assertSame(['before' => null, 'after' => 'https://93.184.215.14/hook'], AuditEvent::where('action', 'webhook.created')->sole()->changes['url']);

        $this->actingAs($this->owner)->delete(route('webhooks.destroy', [...$this->params(), 'webhook' => $webhook->id]))->assertSessionHasNoErrors();
        $this->assertSame(0, Webhook::count());
        $this->assertSame(1, AuditEvent::where('action', 'webhook.deleted')->count());
    }

    public function test_matching_events_are_delivered_signed_after_the_change_commits()
    {
        Http::fake(['example.com/*' => Http::response()]);
        [$webhook, $secret] = app(CreateWebhook::class)->handle($this->project, 'https://example.com/hook', ['key'], Actor::user($this->owner));

        app(CreateKey::class)->handle($this->project, 'checkout', 'pay', null, 'Pay', Actor::user($this->owner), ['pt-BR' => 'Pagar']);

        // key.created is wanted; the translation.updated of the same save is not.
        Http::assertSentCount(1);
        Http::assertSent(function (HttpRequest $request) use ($secret) {
            [$time, $signature] = sscanf($request->header('Locally-Signature')[0], 't=%d,v1=%s');

            return $request['action'] === 'key.created'
                && $request['subject']['label'] === 'checkout:pay'
                && ! isset($request['context'])
                && hash_equals(hash_hmac('sha256', "{$time}.{$request->body()}", $secret), $signature);
        });
    }

    public function test_reviewers_get_a_digest_only_when_something_waits()
    {
        Notification::fake();
        $member = User::factory()->create();
        $this->owner->currentTeam->addMember($member, TeamRole::Member);

        $this->assertSame(0, app(SendReviewDigests::class)->handle());

        app(CreateKey::class)->handle($this->project, 'checkout', 'pay', null, 'Pay', Actor::user($this->owner), ['pt-BR' => 'Pagar']);
        $this->assertSame(1, app(SendReviewDigests::class)->handle());

        Notification::assertSentTo($this->owner, ReviewDigest::class, fn (ReviewDigest $digest) => $digest->projects[0]['waiting'] === 1);
        Notification::assertNotSentTo($member, ReviewDigest::class);
    }

    public function test_the_job_signs_with_the_documented_format()
    {
        $this->assertSame('t=1,v1='.hash_hmac('sha256', '1.{}', 's'), DeliverWebhook::signature('s', '{}', 1));
    }

    public function test_reviewers_can_turn_the_digest_off_in_settings_or_from_the_email()
    {
        Notification::fake();
        $admin = User::factory()->create();
        $this->owner->currentTeam->addMember($admin, TeamRole::Admin);
        app(CreateKey::class)->handle($this->project, 'checkout', 'pay', null, 'Pay', Actor::user($this->owner), ['pt-BR' => 'Pagar']);

        $this->actingAs($this->owner)->put(route('notifications.update'), ['review_digest' => false])->assertSessionHasNoErrors();
        $this->get(URL::signedRoute('review-digest.unsubscribe', ['user' => $admin->id]))->assertOk();
        $this->get(route('review-digest.unsubscribe', ['user' => $this->owner->id]))->assertForbidden();

        $this->assertSame(0, app(SendReviewDigests::class)->handle());
        $this->assertFalse($admin->fresh()->wantsReviewDigest());
    }

    public function test_every_delivery_attempt_is_logged_and_listed()
    {
        Http::fake(['example.com/ok' => Http::response('', 204), 'example.com/down' => Http::response('', 503)]);
        [$ok] = app(CreateWebhook::class)->handle($this->project, 'https://example.com/ok', ['key'], Actor::user($this->owner));
        [$down] = app(CreateWebhook::class)->handle($this->project, 'https://example.com/down', ['key'], Actor::user($this->owner));

        // The sync queue rethrows the failed delivery after logging it.
        try {
            app(CreateKey::class)->handle($this->project, 'checkout', 'pay', null, 'Pay', Actor::user($this->owner));
        } catch (RequestException) {
        }

        $this->assertSame([true, 204, null], [WebhookDelivery::where('webhook_id', $ok->id)->sole()->succeeded, WebhookDelivery::where('webhook_id', $ok->id)->sole()->response_status, WebhookDelivery::where('webhook_id', $ok->id)->sole()->error]);
        $this->assertSame([false, 503, 'HTTP 503'], [WebhookDelivery::where('webhook_id', $down->id)->sole()->succeeded, WebhookDelivery::where('webhook_id', $down->id)->sole()->response_status, WebhookDelivery::where('webhook_id', $down->id)->sole()->error]);

        $this->actingAs($this->owner)->get(route('projects.webhooks', $this->params()))
            ->assertInertia(fn ($page) => $page->has('webhooks', 2)->where('webhooks.0.deliveries.0.action', 'key.created'));
    }

    public function test_redirects_are_not_followed_and_count_as_failed_deliveries()
    {
        Http::fake([
            'example.com/*' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data']),
            '169.254.169.254/*' => Http::response('secret'),
        ]);
        [$webhook] = app(CreateWebhook::class)->handle($this->project, 'https://example.com/hook', ['key'], Actor::user($this->owner));

        try {
            app(CreateKey::class)->handle($this->project, 'checkout', 'pay', null, 'Pay', Actor::user($this->owner));
        } catch (RequestException) {
        }

        Http::assertSentCount(1);
        Http::assertNotSent(fn (HttpRequest $request) => str_contains($request->url(), '169.254.169.254'));
        $delivery = WebhookDelivery::where('webhook_id', $webhook->id)->sole();
        $this->assertSame([false, 302, 'HTTP 302'], [$delivery->succeeded, $delivery->response_status, $delivery->error]);
    }

    private const SLACK_HOOK = 'https://hooks.slack.com/services/T0001/B0002/s3cr3tT0k3n';

    private function connectSlack(array $events = ['key']): Webhook
    {
        return app(ConnectSlack::class)->handle($this->project, self::SLACK_HOOK, 'translations', $events, Actor::user($this->owner));
    }

    /** @return array<string, mixed> an event as AuditRecorder queues it */
    private function slackPayload(array $overrides = []): array
    {
        return [
            'id' => 'evt-1',
            'action' => 'key.created',
            'occurred_at' => '2027-01-01T08:00:00Z',
            'project_id' => $this->project->id,
            'actor' => ['type' => 'user', 'display' => 'Ana'],
            'subject' => ['type' => 'translation_key', 'id' => 'k1', 'label' => 'checkout:pay'],
            'changes' => (object) [],
            ...$overrides,
        ];
    }

    private function assertNoSlackSecret(string $text): void
    {
        // The credential is the path; the host alone also appears in help text.
        $this->assertStringNotContainsString('T0001/B0002/s3cr3tT0k3n', $text);
        $this->assertStringNotContainsString('s3cr3tT0k3n', $text);
    }

    public function test_owners_connect_a_slack_channel_whose_address_never_reaches_the_page_session_or_audit_log()
    {
        $member = User::factory()->create();
        $this->owner->currentTeam->addMember($member, TeamRole::Member);
        $body = ['type' => 'slack', 'channel' => '#translations', 'slack_url' => self::SLACK_HOOK, 'events' => ['key', 'translation']];

        $this->actingAs($member)->post(route('webhooks.store', $this->params()), $body)->assertForbidden();

        // Only Slack's own incoming webhook host is accepted, and a rejected address is not kept in the session.
        $this->actingAs($this->owner)->post(route('webhooks.store', $this->params()), [...$body, 'slack_url' => 'https://169.254.169.254/services/x'])
            ->assertSessionHasErrors('slack_url');
        $this->assertNull(session()->getOldInput('slack_url'));
        $this->assertSame(0, Webhook::count());

        $this->post(route('webhooks.store', $this->params()), $body)->assertSessionHasNoErrors();

        $webhook = Webhook::sole();
        $this->assertSame(['slack', '#translations', null, ['key', 'translation']], [$webhook->type, $webhook->channel, $webhook->url, $webhook->events]);
        $this->assertSame(self::SLACK_HOOK, $webhook->secret);
        $this->assertNoSlackSecret((string) DB::connection('mongodb')->getCollection('webhooks')->findOne()['secret']);

        $page = $this->get(route('projects.webhooks', $this->params()))
            ->assertInertia(fn ($page) => $page->where('webhooks.0.type', 'slack')->where('webhooks.0.label', 'Slack #translations')->where('webhooks.0.url', null));
        $this->assertNoSlackSecret($page->getContent());

        $this->delete(route('webhooks.destroy', [...$this->params(), 'webhook' => $webhook->id]))->assertSessionHasNoErrors();
        $this->assertSame(0, Webhook::count());

        $audit = AuditEvent::whereIn('action', ['webhook.created', 'webhook.deleted'])->get();
        $this->assertCount(2, $audit);
        $this->assertSame(['Slack #translations', 'Slack #translations'], $audit->pluck('subject.label')->all());
        $this->assertSame(['before' => null, 'after' => '#translations'], $audit->firstWhere('action', 'webhook.created')->changes['channel']);
        $this->assertNoSlackSecret(json_encode($audit->toArray()));
    }

    public function test_slack_gets_a_message_for_selected_groups_only_while_generic_payloads_stay_unchanged()
    {
        Http::fake(['hooks.slack.com/*' => Http::response('ok'), 'example.com/*' => Http::response()]);
        $this->connectSlack(['key']);
        app(CreateWebhook::class)->handle($this->project, 'https://example.com/hook', ['key'], Actor::user($this->owner));

        app(CreateKey::class)->handle($this->project, 'checkout', 'pay', null, 'Pay', Actor::user($this->owner), ['pt-BR' => 'Pagar']);

        // key.created to each; the translation.updated of the same save is a skipped group.
        Http::assertSentCount(2);
        $link = route('projects.show', [...$this->params(), 'search' => 'checkout:pay']);
        Http::assertSent(fn (HttpRequest $request) => $request->url() === self::SLACK_HOOK
            && ! $request->hasHeader('Locally-Signature')
            && $request['text'] === "*Checkout* · `key.created` · <{$link}|checkout:pay> by {$this->owner->name}"
            && $request['unfurl_links'] === false);
        Http::assertSent(fn (HttpRequest $request) => $request->url() === 'https://example.com/hook'
            && array_keys($request->data()) === ['id', 'action', 'occurred_at', 'project_id', 'actor', 'subject', 'changes']
            && $request->hasHeader('Locally-Signature'));
        Http::assertNotSent(fn (HttpRequest $request) => str_contains($request->body(), 'translation.updated'));
    }

    public function test_slack_messages_escape_text_and_link_translations_to_the_review_queue()
    {
        $message = DeliverWebhook::slackMessage($this->slackPayload([
            'action' => 'translation.updated',
            'actor' => ['type' => 'user', 'display' => 'Ana <@here>'],
            'subject' => ['type' => 'translation_key', 'id' => 'k1', 'label' => 'a&b:<!channel>', 'locale' => 'pt-BR'],
        ]), $this->project);

        $review = route('projects.review', [...$this->params(), 'locale' => 'pt-BR']);
        $this->assertSame("*Checkout* · `translation.updated` · <{$review}|a&amp;b:&lt;!channel&gt; (pt-BR)> by Ana &lt;@here&gt;", $message['text']);

        $project = DeliverWebhook::slackMessage($this->slackPayload([
            'action' => 'project.delivery_changed',
            'subject' => ['type' => 'project', 'id' => $this->project->id, 'label' => 'Checkout'],
        ]), $this->project);
        $this->assertStringContainsString('<'.route('projects.show', $this->params()).'|Checkout>', $project['text']);
    }

    public function test_a_retried_slack_delivery_that_already_succeeded_is_not_sent_again()
    {
        Http::fake(['hooks.slack.com/*' => Http::response('ok')]);
        $webhook = $this->connectSlack();

        (new DeliverWebhook($webhook->id, $this->slackPayload()))->handle();
        (new DeliverWebhook($webhook->id, $this->slackPayload()))->handle();

        Http::assertSentCount(1);
        $this->assertSame(1, WebhookDelivery::where('webhook_id', $webhook->id)->count());
    }

    public function test_slack_rate_limits_are_waited_out_as_slack_asks()
    {
        Http::fake(['hooks.slack.com/*' => Http::response('rate_limited', 429, ['Retry-After' => '17'])]);
        $webhook = $this->connectSlack();

        $job = (new DeliverWebhook($webhook->id, $this->slackPayload()))->withFakeQueueInteractions();
        $job->handle();

        $job->assertReleased(17);
        $delivery = WebhookDelivery::where('webhook_id', $webhook->id)->sole();
        $this->assertSame([false, 429, 'HTTP 429'], [$delivery->succeeded, $delivery->response_status, $delivery->error]);
    }

    public function test_a_disconnected_slack_channel_gets_nothing_more()
    {
        Http::fake(['hooks.slack.com/*' => Http::response('no_service', 404)]);
        $webhook = $this->connectSlack();

        // Removed in Slack: failed at once instead of retried four more times.
        $job = (new DeliverWebhook($webhook->id, $this->slackPayload()))->withFakeQueueInteractions();
        $job->handle();
        $job->assertFailed();
        $this->assertNoSlackSecret($job->job->failedWith->getMessage());

        // Disconnected here: a delivery still in the queue sends nothing.
        app(DeleteWebhook::class)->handle($this->project, $webhook, Actor::user($this->owner));
        (new DeliverWebhook($webhook->id, $this->slackPayload(['id' => 'evt-2'])))->handle();

        Http::assertSentCount(1);
    }

    public function test_failed_slack_deliveries_are_retried_and_logged_without_the_address()
    {
        $calls = 0;
        // The default failed-connection message quotes the full address, as Guzzle's does.
        Http::fake(['hooks.slack.com/*' => function (HttpRequest $request) use (&$calls) {
            return ++$calls === 1 ? Http::response('oops', 500) : Http::failedConnection()($request);
        }]);
        $webhook = $this->connectSlack();

        foreach (['evt-1', 'evt-2'] as $id) {
            try {
                (new DeliverWebhook($webhook->id, $this->slackPayload(['id' => $id])))->handle();
                $this->fail('The failed delivery should be retried.');
            } catch (RuntimeException $exception) {
                $this->assertNoSlackSecret($exception->getMessage());
            }
        }

        $deliveries = WebhookDelivery::where('webhook_id', $webhook->id)->orderBy('event_id')->get();
        $this->assertSame([[500, 'HTTP 500'], [null, 'Connection failed']], $deliveries->map(fn ($d) => [$d->response_status, $d->error])->all());
        $this->assertNoSlackSecret(json_encode($deliveries->toArray()));
    }
}
