<?php

namespace Tests\Feature\Teams;

use App\Audit\AuditRecorder;
use App\Enums\TeamRole;
use App\Models\AuditEvent;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Notifications\Teams\TeamInvitation as TeamInvitationNotification;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Tests\RefreshMongoDatabase;
use Tests\TestCase;

class TeamAuditTest extends TestCase
{
    use RefreshMongoDatabase;

    private User $owner;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->team = Team::factory()->create(['name' => 'Acme']);
        $this->team->addMember($this->owner, TeamRole::Owner);
    }

    public function test_sending_an_invitation_records_one_event_without_the_code()
    {
        Notification::fake();

        $this->actingAs($this->owner)
            ->post(route('teams.invitations.store', $this->team), ['email' => 'new@example.com', 'role' => 'member'])
            ->assertRedirect();

        $invitation = TeamInvitation::sole();
        $event = $this->soleEvent('invitation.created');

        $this->assertSame(['type' => 'team_invitation', 'id' => $invitation->id, 'label' => 'new@example.com'], $event->subject);
        $this->assertSame([
            'email' => ['before' => null, 'after' => 'new@example.com'],
            'role' => ['before' => null, 'after' => 'member'],
        ], $event->changes);
        $this->assertStringNotContainsString($invitation->code, json_encode($event->toArray()));
        Notification::assertSentOnDemand(TeamInvitationNotification::class);
    }

    public function test_accepting_an_invitation_records_one_event_by_the_invited_user()
    {
        $invited = User::factory()->create(['email' => 'invited@example.com']);
        $invitation = $this->invitation('invited@example.com');

        $this->actingAs($invited)->post(route('invitations.accept', $invitation))->assertRedirect();

        $event = $this->soleEvent('invitation.accepted');

        $this->assertSame($invited->id, $event->actor['id']);
        $this->assertSame(['type' => 'team_invitation', 'id' => $invitation->id, 'label' => 'invited@example.com'], $event->subject);
        $this->assertNull($event->changes['accepted_at']['before']);
        $this->assertNotNull($event->changes['accepted_at']['after']);
        $this->assertStringNotContainsString($invitation->code, json_encode($event->toArray()));
    }

    public function test_cancelling_an_invitation_records_one_event()
    {
        $invitation = $this->invitation('gone@example.com');

        $this->actingAs($this->owner)->delete(route('teams.invitations.destroy', [$this->team, $invitation]))->assertRedirect();

        $event = $this->soleEvent('invitation.cancelled');

        $this->assertSame([
            'email' => ['before' => 'gone@example.com', 'after' => null],
            'role' => ['before' => 'member', 'after' => null],
        ], $event->changes);
        $this->assertStringNotContainsString($invitation->code, json_encode($event->toArray()));
    }

    public function test_changing_a_role_records_one_event_with_the_member()
    {
        $member = $this->member();

        $this->actingAs($this->owner)
            ->patch(route('teams.members.update', [$this->team, $member]), ['role' => 'admin'])
            ->assertRedirect();

        $event = $this->soleEvent('member.role_changed');

        $this->assertSame(['type' => 'team', 'id' => $this->team->id, 'label' => 'Acme'], $event->subject);
        $this->assertSame(['member' => [
            'before' => ['id' => $member->id, 'name' => $member->name, 'role' => 'member'],
            'after' => ['id' => $member->id, 'name' => $member->name, 'role' => 'admin'],
        ]], $event->changes);
    }

    public function test_removing_a_member_records_one_event()
    {
        $member = $this->member();

        $this->actingAs($this->owner)->delete(route('teams.members.destroy', [$this->team, $member]))->assertRedirect();

        $event = $this->soleEvent('member.removed');

        $this->assertSame(['member' => [
            'before' => ['id' => $member->id, 'name' => $member->name, 'role' => 'member'],
            'after' => null,
        ]], $event->changes);
    }

    public function test_renaming_a_team_records_one_event()
    {
        $this->actingAs($this->owner)->patch(route('teams.update', $this->team), ['name' => 'Globex'])->assertRedirect();

        $event = $this->soleEvent('team.updated');

        $this->assertSame(['before' => 'Acme', 'after' => 'Globex'], $event->changes['name']);
        $this->assertSame('Globex', $event->subject['label']);
    }

    public function test_saving_the_same_name_records_no_event()
    {
        $this->actingAs($this->owner)->patch(route('teams.update', $this->team), ['name' => 'Acme'])->assertRedirect();

        $this->assertSame(0, AuditEvent::count());
    }

    public function test_deleting_a_team_records_one_event_and_keeps_it_soft_deleted()
    {
        $this->actingAs($this->owner)->delete(route('teams.destroy', $this->team), ['name' => 'Acme'])->assertRedirect();

        $event = $this->soleEvent('team.deleted');

        $this->assertSame(['before' => 'Acme', 'after' => null], $event->changes['name']);
        $this->assertSoftDeleted($this->team);
    }

    public function test_rejected_requests_record_no_event()
    {
        $member = $this->member();
        $invitation = $this->invitation('x@example.com');

        $this->actingAs($member)->post(route('teams.invitations.store', $this->team), ['email' => 'y@example.com', 'role' => 'member'])->assertForbidden();
        $this->actingAs($member)->delete(route('teams.invitations.destroy', [$this->team, $invitation]))->assertForbidden();
        $this->actingAs($member)->patch(route('teams.members.update', [$this->team, $this->owner]), ['role' => 'admin'])->assertForbidden();
        $this->actingAs($member)->delete(route('teams.members.destroy', [$this->team, $this->owner]))->assertForbidden();
        $this->actingAs($member)->patch(route('teams.update', $this->team), ['name' => 'Nope'])->assertForbidden();
        $this->actingAs($member)->delete(route('teams.destroy', $this->team), ['name' => 'Acme'])->assertForbidden();
        $this->actingAs($member)->post(route('invitations.accept', $invitation))->assertSessionHasErrors('invitation');
        $this->actingAs($this->owner)->delete(route('teams.destroy', $this->team), ['name' => 'Wrong'])->assertSessionHasErrors('name');

        $this->assertSame(0, AuditEvent::count());
    }

    public function test_removing_someone_who_is_not_a_member_is_not_found_and_records_no_event()
    {
        $stranger = User::factory()->create();

        $this->actingAs($this->owner)->delete(route('teams.members.destroy', [$this->team, $stranger]))->assertNotFound();
        $this->actingAs($this->owner)->patch(route('teams.members.update', [$this->team, $stranger]), ['role' => 'admin'])->assertNotFound();

        $this->assertSame(0, AuditEvent::count());
    }

    public function test_a_failing_recorder_leaves_no_partial_writes()
    {
        Notification::fake();
        $this->mock(AuditRecorder::class)->shouldReceive('record')->andThrow(new RuntimeException('audit down'));

        $member = $this->member();
        $invited = User::factory()->create(['email' => 'invited@example.com']);
        $invitation = $this->invitation('invited@example.com');

        $this->actingAs($this->owner)->post(route('teams.invitations.store', $this->team), ['email' => 'new@example.com', 'role' => 'member'])->assertServerError();
        $this->assertSame(1, TeamInvitation::count());
        Notification::assertNothingSent();

        $this->actingAs($invited)->post(route('invitations.accept', $invitation))->assertServerError();
        $this->assertFalse($invited->fresh()->belongsToTeam($this->team));
        $this->assertNull($invitation->fresh()->accepted_at);

        $this->actingAs($this->owner)->delete(route('teams.invitations.destroy', [$this->team, $invitation]))->assertServerError();
        $this->assertNotNull($invitation->fresh());

        $this->actingAs($this->owner)->patch(route('teams.members.update', [$this->team, $member]), ['role' => 'admin'])->assertServerError();
        $this->assertSame(TeamRole::Member, $member->teamRole($this->team));

        $this->actingAs($this->owner)->delete(route('teams.members.destroy', [$this->team, $member]))->assertServerError();
        $this->assertTrue($member->fresh()->belongsToTeam($this->team));

        $this->actingAs($this->owner)->patch(route('teams.update', $this->team), ['name' => 'Globex'])->assertServerError();
        $this->assertSame('Acme', $this->team->fresh()->name);

        $this->actingAs($this->owner)->delete(route('teams.destroy', $this->team), ['name' => 'Acme'])->assertServerError();
        $this->assertNotSoftDeleted($this->team);
        $this->assertSame(2, $this->team->memberships()->count());
        $this->assertSame(1, $this->team->invitations()->count());
    }

    private function soleEvent(string $action): AuditEvent
    {
        $this->assertSame(1, AuditEvent::count(), 'Exactly one audit event is recorded.');

        $event = AuditEvent::where('action', $action)->sole();

        $this->assertSame($this->team->id, $event->team_id);
        $this->assertNull($event->project_id);
        $this->assertNull($event->subject_version);

        return $event;
    }

    private function member(): User
    {
        $member = User::factory()->create();
        $this->team->addMember($member, TeamRole::Member);

        return $member;
    }

    private function invitation(string $email): TeamInvitation
    {
        return TeamInvitation::factory()->create([
            'team_id' => $this->team->id,
            'email' => $email,
            'role' => TeamRole::Member,
            'invited_by' => $this->owner->id,
        ]);
    }
}
