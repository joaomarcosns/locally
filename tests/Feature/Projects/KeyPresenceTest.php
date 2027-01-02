<?php

namespace Tests\Feature\Projects;

use App\Actions\Projects\CreateProject;
use App\Actions\Translations\CreateKey;
use App\Audit\Actor;
use App\Enums\TeamRole;
use App\Models\Project;
use App\Models\TranslationKey;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\RefreshMongoDatabase;
use Tests\TestCase;

class KeyPresenceTest extends TestCase
{
    use RefreshMongoDatabase;

    private User $owner;

    private User $translator;

    private Project $project;

    private TranslationKey $key;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.reverb' => ['key' => 'local-key', 'secret' => 'local-secret', 'host' => 'reverb.test', 'port' => 8080, 'scheme' => 'http']]);
        $this->owner = User::factory()->create(['name' => 'Ana Dev']);
        $this->translator = User::factory()->create(['name' => 'Bruno Lima']);
        $this->owner->currentTeam->addMember($this->translator, TeamRole::Member);
        $this->project = app(CreateProject::class)->handle($this->owner->currentTeam, 'Checkout', 'en', ['pt-BR'], Actor::user($this->owner));
        $this->key = app(CreateKey::class)->handle($this->project, 'checkout', 'pay', null, 'Pay', Actor::user($this->owner));
    }

    /** @return array{current_team: string, project: string, key: string} */
    private function params(?TranslationKey $key = null): array
    {
        return ['current_team' => $this->owner->currentTeam->slug, 'project' => $this->project->slug, 'key' => ($key ?? $this->key)->id];
    }

    private function subscribe(User $user, string $socketId = '1234.5678', ?TranslationKey $key = null)
    {
        return $this->actingAs($user)->postJson(route('keys.presence', $this->params($key)), ['socket_id' => $socketId]);
    }

    /** Checks the signature the way Reverb does (Pusher protocol) and returns the signed member. */
    private function assertSigned(array $body, string $socketId): array
    {
        $this->assertSame("presence-project.{$this->project->id}.key.{$this->key->id}", $body['channel']);
        $expected = 'local-key:'.hash_hmac('sha256', "$socketId:{$body['channel']}:{$body['channel_data']}", 'local-secret');
        $this->assertSame($expected, $body['auth']);

        return json_decode($body['channel_data'], true);
    }

    public function test_two_editors_of_a_key_are_signed_into_the_same_channel_as_themselves()
    {
        $ana = $this->assertSigned($this->subscribe($this->owner, '1.1')->assertOk()->json(), '1.1');
        $bruno = $this->assertSigned($this->subscribe($this->translator, '2.2')->assertOk()->json(), '2.2');

        $this->assertSame(['user_id' => (string) $this->owner->id, 'user_info' => ['name' => 'Ana Dev']], $ana);
        $this->assertSame(['user_id' => (string) $this->translator->id, 'user_info' => ['name' => 'Bruno Lima']], $bruno);
    }

    public function test_a_reconnect_or_second_tab_gets_a_signature_for_its_own_connection_as_the_same_member()
    {
        $first = $this->subscribe($this->translator, '10.1')->assertOk()->json();
        $second = $this->subscribe($this->translator, '10.2')->assertOk()->json();

        $this->assertNotSame($first['auth'], $second['auth']);
        $this->assertSame($this->assertSigned($first, '10.1'), $this->assertSigned($second, '10.2'));
    }

    public function test_people_outside_the_team_and_keys_of_other_projects_are_refused()
    {
        $outsider = User::factory()->create();
        $this->subscribe($outsider)->assertForbidden();

        $other = app(CreateProject::class)->handle($outsider->currentTeam, 'Other', 'en', ['pt-BR'], Actor::user($outsider));
        $foreignKey = app(CreateKey::class)->handle($other, 'common', 'title', null, 'Title', Actor::user($outsider));
        $this->subscribe($this->owner, key: $foreignKey)->assertNotFound();
    }

    public function test_the_socket_id_must_look_like_a_reverb_socket_id()
    {
        foreach (['', 'abc', '1.2:presence-other', '1.2.3'] as $socketId) {
            $this->subscribe($this->owner, $socketId)->assertUnprocessable()->assertJsonValidationErrors('socket_id');
        }
    }

    public function test_the_editor_gets_the_connection_only_when_presence_is_on()
    {
        $this->actingAs($this->translator)->get(route('projects.show', ['current_team' => $this->owner->currentTeam->slug, 'project' => $this->project->slug]))
            ->assertInertia(fn (Assert $page) => $page->where('presence', ['key' => 'local-key', 'host' => 'reverb.test', 'port' => 8080, 'scheme' => 'http']));

        config(['services.reverb.key' => null, 'services.reverb.secret' => null]);

        $this->actingAs($this->translator)->get(route('projects.show', ['current_team' => $this->owner->currentTeam->slug, 'project' => $this->project->slug]))
            ->assertInertia(fn (Assert $page) => $page->where('presence', null));
        $this->subscribe($this->translator)->assertNotFound();
    }

    public function test_concurrent_saves_of_a_key_two_editors_have_open_still_conflict()
    {
        $this->subscribe($this->owner, '1.1')->assertOk();
        $this->subscribe($this->translator, '2.2')->assertOk();
        $url = route('translations.update', [...$this->params(), 'locale' => 'pt-BR']);

        $this->actingAs($this->owner)->put($url, ['value' => 'Pagar', 'version' => null])->assertSessionHasNoErrors();
        $this->actingAs($this->translator)->put($url, ['value' => 'Pague', 'version' => null])->assertSessionHasErrors('version');

        $this->assertSame('Pagar', $this->key->fresh()->translation('pt-BR')['value']);
    }
}
