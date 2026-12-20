<?php

namespace Tests\Feature\Projects;

use App\Actions\Projects\CreateProject;
use App\Audit\Actor;
use App\Enums\TeamRole;
use App\Models\AuditEvent;
use App\Models\Import;
use App\Models\Project;
use App\Models\TranslationKey;
use App\Models\User;
use App\Support\TranslationFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\RefreshMongoDatabase;
use Tests\TestCase;

class ImportTest extends TestCase
{
    use RefreshMongoDatabase;

    private User $owner;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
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

    /**
     * @param  array<string, mixed>  $fields
     */
    private function import(string $contents, array $fields = [], string $name = 'en.json', ?User $as = null)
    {
        return $this->actingAs($as ?? $this->owner)->post(route('imports.store', $this->params()), [
            'file' => UploadedFile::fake()->createWithContent($name, $contents),
            'locale' => 'en',
            'format' => 'json',
            'mode' => 'add_missing',
            ...$fields,
        ]);
    }

    public function test_an_apps_own_json_file_is_imported_into_a_namespace()
    {
        $this->import(json_encode(['button' => ['pay' => 'Pay {amount}', 'cancel' => 'Cancel'], 'title' => 'Checkout']), ['namespace' => 'checkout'])
            ->assertSessionHasNoErrors();

        $keys = TranslationKey::orderBy('key')->get();
        $this->assertSame(['checkout:button.cancel', 'checkout:button.pay', 'checkout:title'], $keys->map->label()->all());
        $this->assertSame('approved', $keys[1]->translation('en')['state']);

        $import = Import::sole();
        $this->assertSame('completed', $import->status);
        $this->assertSame(['created' => 3, 'updated' => 0, 'skipped' => 0, 'rejected' => 0], $import->counts);
        Storage::disk('local')->assertMissing($import->path);

        $event = AuditEvent::where('action', 'import.completed')->sole();
        $this->assertSame(3, $event->changes['created']['after']);
        $this->assertSame(3, AuditEvent::where('action', 'key.created')->count());
    }

    public function test_without_a_namespace_the_top_level_names_the_namespaces()
    {
        $this->import(json_encode(['checkout' => ['button' => ['pay' => 'Pay']], 'welcome' => 'Hi']));

        $this->assertEqualsCanonicalizing(['checkout:button.pay', 'common:welcome'], TranslationKey::get()->map->label()->all());
    }

    public function test_add_missing_keeps_existing_texts_and_overwrite_replaces_them()
    {
        $this->import(json_encode(['common' => ['a' => 'One', 'b' => 'Two']]));

        $this->import(json_encode(['common' => ['a' => 'Changed', 'c' => 'Three']]));
        $this->assertSame('One', TranslationKey::where('key', 'a')->sole()->translation('en')['value']);
        $this->assertSame(['created' => 1, 'updated' => 0, 'skipped' => 1, 'rejected' => 0], Import::orderByDesc('created_at')->first()->counts);

        $this->import(json_encode(['common' => ['a' => 'Changed', 'b' => 'Two']]), ['mode' => 'overwrite']);
        $this->assertSame('Changed', TranslationKey::where('key', 'a')->sole()->translation('en')['value']);
        $this->assertSame(['created' => 0, 'updated' => 1, 'skipped' => 1, 'rejected' => 0], Import::orderByDesc('created_at')->first()->counts);
    }

    public function test_a_target_language_file_saves_drafts_for_review()
    {
        $this->import(json_encode(['common' => ['pay' => 'Pay']]));
        $this->import(json_encode(['common' => ['pay' => 'Pagar', 'new' => 'Novo']]), ['locale' => 'pt-BR'], 'pt-BR.json');

        $pay = TranslationKey::where('key', 'pay')->sole();
        $this->assertSame(['Pagar', 'draft'], [$pay->translation('pt-BR')['value'], $pay->translation('pt-BR')['state']]);
        $this->assertNull(TranslationKey::where('key', 'new')->sole()->translation('en'));
    }

    public function test_bad_rows_are_rejected_one_by_one()
    {
        $this->import(json_encode(['common' => ['ok' => 'Fine', 'bad key' => 'x', 'broken' => '{unclosed', 'list' => [1, 2]]]));

        $import = Import::sole();
        $this->assertSame(1, $import->counts['created']);
        $this->assertSame(4, $import->counts['rejected']);
        $this->assertContains('common:bad key', array_column($import->rejected_rows, 'key'));
    }

    public function test_a_file_in_the_wrong_format_is_refused_at_once()
    {
        $this->import('not json')->assertSessionHasErrors('file');
        $this->assertSame(0, Import::count());
    }

    public function test_only_owners_and_admins_import()
    {
        $member = User::factory()->create();
        $this->owner->currentTeam->addMember($member, TeamRole::Member);

        $this->import(json_encode(['common' => ['a' => 'A']]), as: $member)->assertForbidden();
        $this->actingAs($member)->get(route('projects.import', $this->params()))->assertOk();
    }

    public function test_export_downloads_approved_texts_with_the_base_as_fallback()
    {
        $this->import(json_encode(['common' => ['pay' => 'Pay', 'cancel' => 'Cancel']]));
        $this->import(json_encode(['common' => ['pay' => 'Pagar']]), ['locale' => 'pt-BR'], 'pt-BR.json');

        // The pt-BR text is a draft and the project requires review, so the base text stands in for it.
        $response = $this->actingAs($this->owner)->get(route('projects.export', [...$this->params(), 'locale' => 'pt-BR', 'format' => 'json-flat']));
        $response->assertOk()->assertDownload('checkout-pt-BR.json');
        $this->assertSame(['common:cancel' => 'Cancel', 'common:pay' => 'Pay'], json_decode($response->streamedContent(), true));
    }

    public function test_every_format_reads_back_what_it_writes()
    {
        $entries = ['checkout:button.pay' => "Pay {amount} — it's \"now\"\nreally", 'common:title' => 'Checkout & more'];

        foreach (array_keys(TranslationFile::FORMATS) as $format) {
            $file = TranslationFile::render($entries, $format, 'pt-BR', $entries, 'en');
            $this->assertSame($entries, TranslationFile::parse($file, $format), $format);
        }
    }

    public function test_the_preview_shows_what_the_file_would_change_and_saves_nothing()
    {
        $this->import(json_encode(['checkout' => ['pay' => 'Pay', 'back' => 'Back']]));
        $file = json_encode(['checkout' => ['pay' => 'Pay now', 'back' => 'Back', 'title' => 'Checkout', 'bad' => '{broken']]);
        $preview = fn (string $mode, ?User $as = null) => $this->actingAs($as ?? $this->owner)->postJson(route('imports.preview', $this->params()), [
            'file' => UploadedFile::fake()->createWithContent('en.json', $file),
            'locale' => 'en',
            'format' => 'json',
            'mode' => $mode,
        ]);

        $preview('add_missing')->assertOk()->assertJsonPath('counts', ['created' => 1, 'updated' => 0, 'skipped' => 2, 'rejected' => 1]);
        $preview('overwrite')
            ->assertOk()
            ->assertJsonPath('counts', ['created' => 1, 'updated' => 1, 'skipped' => 1, 'rejected' => 1])
            ->assertJsonPath('rows.0', ['key' => 'checkout:pay', 'change' => 'updated', 'before' => 'Pay', 'after' => 'Pay now'])
            ->assertJsonPath('rows.1.change', 'created')
            ->assertJsonPath('rows.2.change', 'rejected');

        $this->assertSame(2, TranslationKey::count());
        $this->assertSame(1, Import::count());

        $member = User::factory()->create();
        $this->owner->currentTeam->addMember($member, TeamRole::Member);
        $preview('overwrite', $member)->assertForbidden();
    }
}
