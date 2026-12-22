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
use Illuminate\Support\Facades\Notification;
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
}
