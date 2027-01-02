<?php

namespace Tests\Feature\Projects;

use App\Actions\Projects\CreateProject;
use App\Actions\Translations\CreateKey;
use App\Audit\Actor;
use App\Enums\TeamRole;
use App\Models\AuditEvent;
use App\Models\KeyComment;
use App\Models\Project;
use App\Models\TranslationKey;
use App\Models\User;
use App\Notifications\MentionedOnKey;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Tests\RefreshMongoDatabase;
use Tests\TestCase;

class KeyCommentTest extends TestCase
{
    use RefreshMongoDatabase;

    private User $owner;

    private User $translator;

    private Project $project;

    private TranslationKey $key;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->owner = User::factory()->create(['name' => 'Ana Dev']);
        $this->translator = User::factory()->create(['name' => 'Bruno Lima']);
        $this->owner->currentTeam->addMember($this->translator, TeamRole::Member);
        $this->project = app(CreateProject::class)->handle($this->owner->currentTeam, 'Checkout', 'en', ['pt-BR'], Actor::user($this->owner));
        $this->key = app(CreateKey::class)->handle($this->project, 'checkout', 'pay', null, 'Pay', Actor::user($this->owner));
    }

    /** @return array{current_team: string, project: string, key: string} */
    private function params(): array
    {
        return ['current_team' => $this->owner->currentTeam->slug, 'project' => $this->project->slug, 'key' => $this->key->id];
    }

    public function test_members_comment_and_mention_teammates_who_get_an_email()
    {
        $outsider = User::factory()->create(['name' => 'Carla Fora']);

        $this->actingAs($this->translator)->post(route('keys.comments.store', $this->params()), [
            'body' => 'Is this a button or a title? @Ana Dev @Carla Fora',
            'mentions' => [$this->owner->id, $outsider->id, $this->translator->id],
        ])->assertSessionHasNoErrors();

        $comment = KeyComment::sole();
        $this->assertSame([$this->owner->id], $comment->mentions);
        Notification::assertSentTo($this->owner, MentionedOnKey::class, fn (MentionedOnKey $notification) => $notification->keyLabel === 'checkout:pay'
            && str_contains($notification->url, 'search=checkout'));
        Notification::assertNotSentTo([$outsider, $this->translator], MentionedOnKey::class);
        $this->assertSame(['comment' => ['before' => null, 'after' => $comment->body]], AuditEvent::where('action', 'key.comment_added')->sole()->changes);

        $this->actingAs($this->owner)->getJson(route('keys.comments.index', $this->params()))
            ->assertOk()
            ->assertJsonPath('comments.0.author', 'Bruno Lima')
            ->assertJsonPath('comments.0.can_remove', true)
            ->assertJsonPath('members', [['id' => $this->translator->id, 'name' => 'Bruno Lima']])
            ->assertJsonMissingPath('members.0.email');

        // A name picked from the list but deleted from the text is not mentioned.
        $this->actingAs($this->translator)->post(route('keys.comments.store', $this->params()), [
            'body' => 'Never mind.', 'mentions' => [$this->owner->id],
        ])->assertSessionHasNoErrors();
        Notification::assertSentToTimes($this->owner, MentionedOnKey::class, 1);

        $this->actingAs($this->translator)->post(route('keys.comments.store', $this->params()), ['body' => '   '])->assertSessionHasErrors('body');

        // "@Ana Developer" is someone else: Ana Dev is not mentioned by a longer name that starts like hers.
        $this->actingAs($this->translator)->post(route('keys.comments.store', $this->params()), [
            'body' => 'Ask @Ana Developer', 'mentions' => [$this->owner->id],
        ])->assertSessionHasNoErrors();
        Notification::assertSentToTimes($this->owner, MentionedOnKey::class, 1);
        $this->actingAs($outsider)->post(route('keys.comments.store', [...$this->params(), 'current_team' => $outsider->currentTeam->slug]), ['body' => 'Hi'])->assertNotFound();
    }

    public function test_authors_and_owners_remove_comments_and_others_cannot()
    {
        $this->actingAs($this->owner)->post(route('keys.comments.store', $this->params()), ['body' => 'Keep it short.']);
        $comment = KeyComment::sole();
        $remove = fn (User $as) => $this->actingAs($as)->delete(route('keys.comments.destroy', [...$this->params(), 'comment' => $comment->id]));

        $remove($this->translator)->assertForbidden();
        $this->actingAs($this->translator)->getJson(route('keys.comments.index', $this->params()))->assertJsonPath('comments.0.can_remove', false);
        $remove($this->owner)->assertSessionHasNoErrors();

        $this->assertSame(0, KeyComment::count());
        $this->assertSame(['comment' => ['before' => 'Keep it short.', 'after' => null]], AuditEvent::where('action', 'key.comment_removed')->sole()->changes);
    }

    private function mentionOwner(string $body = 'Check this, @Ana Dev'): KeyComment
    {
        $this->actingAs($this->translator)->post(route('keys.comments.store', $this->params()), [
            'body' => $body, 'mentions' => [$this->owner->id],
        ])->assertSessionHasNoErrors();

        return KeyComment::where('body', $body)->sole();
    }

    /** @return array<string, mixed> every stored field of the person except the timestamps */
    private function account(User $user): array
    {
        return collect($user->fresh()->getAttributes())->except(['updated_at'])->all();
    }

    public function test_existing_accounts_get_mention_emails_until_they_turn_them_off_and_back_on()
    {
        // An account made before the setting existed has no field at all.
        $this->assertArrayNotHasKey('mention_emails', $this->owner->fresh()->getAttributes());
        $this->actingAs($this->owner)->get(route('profile.edit'))->assertInertia(fn ($page) => $page->where('mentionEmails', true)->where('reviewDigest', true));
        $this->mentionOwner();
        Notification::assertSentToTimes($this->owner, MentionedOnKey::class, 1);

        $this->actingAs($this->owner)->put(route('notifications.update'), ['review_digest' => false])->assertSessionHasNoErrors();
        $before = $this->account($this->owner);
        $translator = $this->account($this->translator);

        $this->actingAs($this->owner)->put(route('notifications.update'), ['mention_emails' => false])->assertSessionHasNoErrors();
        $this->assertEquals([...$before, 'mention_emails' => false], $this->account($this->owner));
        $this->assertEquals($translator, $this->account($this->translator));
        $this->actingAs($this->owner)->get(route('profile.edit'))->assertInertia(fn ($page) => $page->where('mentionEmails', false)->where('reviewDigest', false));

        // No e-mail, but the mention is still recorded and shown in the app.
        $comment = $this->mentionOwner('Still here, @Ana Dev');
        Notification::assertSentToTimes($this->owner, MentionedOnKey::class, 1);
        $this->assertSame([$this->owner->id], $comment->mentions);
        $this->actingAs($this->owner)->getJson(route('keys.comments.index', $this->params()))
            ->assertOk()->assertJsonFragment(['body' => 'Still here, @Ana Dev']);

        $this->actingAs($this->owner)->put(route('notifications.update'), ['mention_emails' => true])->assertSessionHasNoErrors();
        $this->assertEquals([...$before, 'mention_emails' => true], $this->account($this->owner));
        $this->mentionOwner('And again, @Ana Dev');
        Notification::assertSentToTimes($this->owner, MentionedOnKey::class, 2);

        $this->actingAs($this->owner)->put(route('notifications.update'), [])->assertSessionHasErrors(['review_digest', 'mention_emails']);
        $this->actingAs($this->owner)->put(route('notifications.update'), ['mention_emails' => 'maybe'])->assertSessionHasErrors('mention_emails');
    }

    public function test_the_signed_link_turns_off_only_that_persons_mention_emails()
    {
        $this->mentionOwner();
        $mail = null;
        Notification::assertSentTo($this->owner, MentionedOnKey::class, function (MentionedOnKey $notification) use (&$mail) {
            $mail = $notification->toMail($this->owner);

            return true;
        });
        preg_match('/\]\((http[^)]+)\)/', implode("\n", $mail->outroLines), $match);
        $link = $match[1];
        $this->assertStringContainsString('/unsubscribe/mentions/'.$this->owner->id.'?', $link);

        $owner = $this->account($this->owner);
        $translator = $this->account($this->translator);

        $this->get($link)->assertOk()->assertSee('You will no longer get e-mails when someone mentions you.');
        $this->assertEquals([...$owner, 'mention_emails' => false], $this->account($this->owner));
        $this->assertEquals($translator, $this->account($this->translator));

        // Opening it again changes nothing more; after turning e-mails back on, the same link turns them off again.
        $this->get($link)->assertOk();
        $this->assertEquals([...$owner, 'mention_emails' => false], $this->account($this->owner));
        $this->actingAs($this->owner)->put(route('notifications.update'), ['mention_emails' => true]);
        $this->get($link)->assertOk();
        $this->assertFalse($this->owner->fresh()->wantsMentionEmails());

        // The signature is bound to the person and to this preference.
        $this->get(str_replace($this->owner->id, $this->translator->id, $link))->assertForbidden();
        $this->get($link.'x')->assertForbidden();
        $this->get(route('mentions.unsubscribe', ['user' => $this->translator->id]))->assertForbidden();
        $digest = URL::signedRoute('review-digest.unsubscribe', ['user' => $this->translator->id]);
        $this->get(str_replace('review-digest', 'mentions', $digest))->assertForbidden();
        $this->assertEquals($translator, $this->account($this->translator));
        $this->assertTrue($this->owner->fresh()->wantsReviewDigest());
    }

    public function test_turning_mention_emails_off_stops_the_ones_already_queued()
    {
        Notification::swap(new ChannelManager($this->app));
        Queue::fake();
        $carla = User::factory()->create(['name' => 'Carla Dias']);
        $this->owner->currentTeam->addMember($carla, TeamRole::Member);

        $this->actingAs($this->translator)->post(route('keys.comments.store', $this->params()), [
            'body' => '@Ana Dev and @Carla Dias, please check', 'mentions' => [$this->owner->id, $carla->id],
        ])->assertSessionHasNoErrors();
        $jobs = Queue::pushed(SendQueuedNotifications::class);
        $this->assertCount(2, $jobs);

        // The person opts out while the e-mail waits in the queue.
        $this->actingAs($this->owner)->put(route('notifications.update'), ['mention_emails' => false])->assertSessionHasNoErrors();

        $sentTo = [];
        Event::listen(NotificationSent::class, function (NotificationSent $event) use (&$sentTo) {
            $sentTo[] = $event->notifiable->id;
        });
        // Serialized like a real queue, so each job reloads the person when it runs.
        $jobs->each(fn (SendQueuedNotifications $job) => unserialize(serialize($job))->handle(app(ChannelManager::class)));

        $this->assertSame([$carla->id], $sentTo);
        $this->assertEqualsCanonicalizing([$this->owner->id, $carla->id], KeyComment::sole()->mentions);
    }
}
