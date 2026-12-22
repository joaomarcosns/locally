<?php

namespace Tests\Feature\Projects;

use App\Actions\Projects\CreateProject;
use App\Actions\Screenshots\RemoveKeyScreenshot;
use App\Actions\Translations\CreateKey;
use App\Actions\Translations\DeleteKey;
use App\Actions\Translations\RestoreKey;
use App\Audit\Actor;
use App\Enums\TeamRole;
use App\Models\AuditEvent;
use App\Models\KeyScreenshot;
use App\Models\Project;
use App\Models\TranslationKey;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\RefreshMongoDatabase;
use Tests\TestCase;

class KeyScreenshotTest extends TestCase
{
    use RefreshMongoDatabase;

    private User $owner;

    private Project $project;

    private TranslationKey $key;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->owner = User::factory()->create();
        $this->project = app(CreateProject::class)->handle($this->owner->currentTeam, 'Checkout', 'en', ['pt-BR'], Actor::user($this->owner));
        $this->key = app(CreateKey::class)->handle($this->project, 'checkout', 'pay', null, 'Pay', Actor::user($this->owner));
    }

    /** @return array{current_team: string, project: string, key: string} */
    private function params(): array
    {
        return ['current_team' => $this->owner->currentTeam->slug, 'project' => $this->project->slug, 'key' => $this->key->id];
    }

    private function upload(UploadedFile $file, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->owner)->post(route('keys.screenshots.store', $this->params()), ['screenshot' => $file]);
    }

    public function test_owners_add_and_remove_screenshots_that_every_member_can_see()
    {
        $member = User::factory()->create();
        $this->owner->currentTeam->addMember($member, TeamRole::Member);

        $this->upload(UploadedFile::fake()->image('cart.png'), $member)->assertForbidden();
        $this->upload(UploadedFile::fake()->create('logo.svg', 1, 'image/svg+xml'))->assertSessionHasErrors('screenshot');
        $this->upload(UploadedFile::fake()->image('huge.png')->size(KeyScreenshot::MAX_KB + 1))->assertSessionHasErrors('screenshot');
        $this->withHeader('Accept-Language', 'pt-BR')->upload(UploadedFile::fake()->image('huge.png')->size(KeyScreenshot::MAX_KB + 1))
            ->assertSessionHasErrors(['screenshot' => 'O campo screenshot não pode ter mais de 5120 kilobytes.']);
        $this->withHeader('Accept-Language', 'en');
        $this->upload(UploadedFile::fake()->image('cart.png'))->assertSessionHasNoErrors();

        $screenshot = KeyScreenshot::sole();
        Storage::disk('local')->assertExists($screenshot->path);
        $this->assertSame(['key.screenshot_added', ['screenshot' => ['before' => null, 'after' => 'cart.png']]], [AuditEvent::where('action', 'key.screenshot_added')->sole()->action, AuditEvent::where('action', 'key.screenshot_added')->sole()->changes]);

        $this->actingAs($member)->getJson(route('keys.screenshots.index', $this->params()))
            ->assertOk()->assertJsonPath('screenshots.0.name', 'cart.png');
        $this->actingAs($member)->get(route('keys.screenshots.show', [...$this->params(), 'screenshot' => $screenshot->id]))
            ->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Content-Security-Policy', "sandbox; default-src 'none'");
        $this->actingAs(User::factory()->create())->get(route('keys.screenshots.show', [...$this->params(), 'screenshot' => $screenshot->id]))->assertForbidden();

        $this->actingAs($member)->delete(route('keys.screenshots.destroy', [...$this->params(), 'screenshot' => $screenshot->id]))->assertForbidden();
        $this->actingAs($this->owner)->delete(route('keys.screenshots.destroy', [...$this->params(), 'screenshot' => $screenshot->id]))->assertSessionHasNoErrors();

        $this->assertSame(0, KeyScreenshot::count());
        Storage::disk('local')->assertMissing($screenshot->path);
        $this->assertSame(1, AuditEvent::where('action', 'key.screenshot_removed')->count());

        // A second removal of the same screenshot (two clicks at once) is not recorded twice.
        app(RemoveKeyScreenshot::class)->handle($this->project, $this->key, $screenshot, Actor::user($this->owner));
        $this->assertSame(1, AuditEvent::where('action', 'key.screenshot_removed')->count());
    }

    public function test_a_key_has_at_most_ten_screenshots_and_keeps_them_through_delete_and_restore()
    {
        foreach (range(1, KeyScreenshot::MAX_PER_KEY) as $n) {
            $this->upload(UploadedFile::fake()->image("$n.png"))->assertSessionHasNoErrors();
        }
        $this->upload(UploadedFile::fake()->image('extra.png'))->assertSessionHasErrors('screenshot');

        app(DeleteKey::class)->handle($this->project, $this->key, Actor::user($this->owner));
        app(RestoreKey::class)->handle($this->project, AuditEvent::where('action', 'key.deleted')->sole(), Actor::user($this->owner));

        $this->actingAs($this->owner)->getJson(route('keys.screenshots.index', $this->params()))
            ->assertJsonCount(KeyScreenshot::MAX_PER_KEY, 'screenshots');
    }

    public function test_another_team_cannot_reach_a_screenshot_and_file_names_are_cleaned()
    {
        $this->upload(UploadedFile::fake()->image("tab\tname.png"))->assertSessionHasNoErrors();
        $screenshot = KeyScreenshot::sole();
        $this->assertSame('tabname.png', $screenshot->name);

        // An owner of another team, using their own team in the URL with this project's ids.
        $other = User::factory()->create();
        $this->actingAs($other)->get(route('keys.screenshots.show', [
            'current_team' => $other->currentTeam->slug, 'project' => $this->project->slug, 'key' => $this->key->id, 'screenshot' => $screenshot->id,
        ]))->assertNotFound();
        $this->actingAs($other)->delete(route('keys.screenshots.destroy', [...$this->params(), 'screenshot' => $screenshot->id]))->assertForbidden();
        $this->assertSame(1, KeyScreenshot::count());
    }
}
