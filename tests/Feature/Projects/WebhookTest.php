<?php

namespace Tests\Feature\Projects;

use App\Actions\Notifications\SendReviewDigests;
use App\Actions\Projects\CreateProject;
use App\Actions\Translations\CreateKey;
use App\Actions\Webhooks\CreateWebhook;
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
}
