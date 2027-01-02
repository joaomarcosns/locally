<?php

namespace Tests\Feature\Projects;

use App\Actions\Projects\CreateProject;
use App\Actions\Translations\ImportTranslations;
use App\Actions\Translations\QueueImport;
use App\Actions\Translations\SaveTranslation;
use App\Audit\Actor;
use App\Enums\TeamRole;
use App\Exceptions\VersionConflict;
use App\Models\AuditEvent;
use App\Models\Import;
use App\Models\ImportBaseline;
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

        $preview('add_missing')->assertOk()->assertJsonPath('counts', ['created' => 1, 'updated' => 0, 'skipped' => 2, 'rejected' => 1, 'conflict' => 0]);
        $preview('overwrite')
            ->assertOk()
            ->assertJsonPath('counts', ['created' => 1, 'updated' => 1, 'skipped' => 1, 'rejected' => 1, 'conflict' => 0])
            ->assertJsonPath('rows.0', ['key' => 'checkout:pay', 'change' => 'updated', 'before' => 'Pay', 'after' => 'Pay now'])
            ->assertJsonPath('rows.1.change', 'created')
            ->assertJsonPath('rows.2.change', 'rejected');

        $this->assertSame(2, TranslationKey::count());
        $this->assertSame(1, Import::count());

        $member = User::factory()->create();
        $this->owner->currentTeam->addMember($member, TeamRole::Member);
        $preview('overwrite', $member)->assertForbidden();
    }

    /**
     * Preview a file as the owner.
     *
     * @param  array<string, mixed>  $fields
     */
    private function previewFile(string $contents, array $fields = [], string $name = 'en.json')
    {
        return $this->actingAs($this->owner)->postJson(route('imports.preview', $this->params()), [
            'file' => UploadedFile::fake()->createWithContent($name, $contents),
            'locale' => 'en',
            'format' => 'json',
            'mode' => 'overwrite',
            ...$fields,
        ]);
    }

    /** Edit a key's English text in Locally, as the editor would. */
    private function editInLocally(string $key, string $value): void
    {
        $translationKey = TranslationKey::where('key', $key)->sole();
        app(SaveTranslation::class)->handle($this->project, $translationKey, 'en', $value, $translationKey->translation('en')['version'], Actor::user($this->owner));
    }

    private function text(string $key): ?string
    {
        return TranslationKey::where('key', $key)->sole()->translation('en')['value'] ?? null;
    }

    /** @return array<string, string> */
    private function baselines(string $source = 'en.json'): array
    {
        return ImportBaseline::valuesFor($this->project->id, $source, 'en');
    }

    private function lastImport(): Import
    {
        return Import::orderByDesc('created_at')->orderByDesc('_id')->first();
    }

    public function test_the_first_import_of_a_file_records_its_values_as_the_baseline()
    {
        $this->import(json_encode(['common' => ['a' => 'One', 'b' => 'Two', 'empty' => '', 'bad' => '{broken']]));

        $this->assertSame(['common:a' => 'One', 'common:b' => 'Two'], $this->baselines());

        // Another file of the project keeps its own baseline.
        $this->import(json_encode(['common' => ['a' => 'Other']]), ['mode' => 'overwrite'], 'app.json');
        $this->assertSame(['common:a' => 'Other'], $this->baselines('app.json'));
        $this->assertSame(['common:a' => 'One', 'common:b' => 'Two'], $this->baselines());
    }

    public function test_a_first_overwrite_without_a_baseline_replaces_the_current_text()
    {
        $this->import(json_encode(['common' => ['a' => 'Local']]), name: 'seed.json');

        $this->import(json_encode(['common' => ['a' => 'File']]), ['mode' => 'overwrite']);

        $this->assertSame('File', $this->text('a'));
        $this->assertSame(['common:a' => 'File'], $this->baselines());
    }

    public function test_equal_edits_on_both_sides_are_not_a_conflict()
    {
        $this->import(json_encode(['common' => ['a' => 'One']]));
        $this->editInLocally('a', 'Same');

        $this->previewFile(json_encode(['common' => ['a' => 'Same']]))->assertJsonPath('counts.conflict', 0)->assertJsonPath('counts.skipped', 1);
        $this->import(json_encode(['common' => ['a' => 'Same']]), ['mode' => 'overwrite'])->assertSessionHasNoErrors();

        $this->assertSame('Same', $this->text('a'));
        $this->assertSame(['created' => 0, 'updated' => 0, 'skipped' => 1, 'rejected' => 0], $this->lastImport()->counts);
        $this->assertSame(['common:a' => 'Same'], $this->baselines());
    }

    public function test_a_change_made_only_in_the_file_is_imported()
    {
        $this->import(json_encode(['common' => ['a' => 'One']]));

        $this->previewFile(json_encode(['common' => ['a' => 'From file']]))
            ->assertJsonPath('rows.0', ['key' => 'common:a', 'change' => 'updated', 'before' => 'One', 'after' => 'From file']);
        $this->import(json_encode(['common' => ['a' => 'From file']]), ['mode' => 'overwrite'])->assertSessionHasNoErrors();

        $this->assertSame('From file', $this->text('a'));
        $this->assertSame(['common:a' => 'From file'], $this->baselines());
    }

    public function test_a_change_made_only_in_locally_is_kept()
    {
        $this->import(json_encode(['common' => ['a' => 'One']]));
        $this->editInLocally('a', 'Edited in Locally');

        $this->previewFile(json_encode(['common' => ['a' => 'One']]))->assertJsonPath('counts.skipped', 1)->assertJsonPath('rows', []);
        $this->import(json_encode(['common' => ['a' => 'One']]), ['mode' => 'overwrite'])->assertSessionHasNoErrors();

        $this->assertSame('Edited in Locally', $this->text('a'));
        $this->assertSame(['common:a' => 'One'], $this->baselines());
    }

    public function test_the_preview_shows_base_file_and_current_values_of_a_conflict()
    {
        $this->import(json_encode(['common' => ['a' => 'One']]));
        $this->editInLocally('a', 'Locally');
        $version = TranslationKey::where('key', 'a')->sole()->translation('en')['version'];

        $this->previewFile(json_encode(['common' => ['a' => 'File']]))
            ->assertOk()
            ->assertJsonPath('counts', ['created' => 0, 'updated' => 0, 'skipped' => 0, 'rejected' => 0, 'conflict' => 1])
            ->assertJsonPath('rows.0', ['key' => 'common:a', 'change' => 'conflict', 'before' => 'Locally', 'after' => 'File', 'base' => 'One', 'version' => $version]);

        // With add_missing nothing is replaced, so nothing conflicts.
        $this->previewFile(json_encode(['common' => ['a' => 'File']]), ['mode' => 'add_missing'])->assertJsonPath('counts.conflict', 0);
    }

    public function test_an_import_with_a_conflict_needs_a_choice()
    {
        $this->import(json_encode(['common' => ['a' => 'One']]));
        $this->editInLocally('a', 'Locally');
        $version = TranslationKey::where('key', 'a')->sole()->translation('en')['version'];
        $file = json_encode(['common' => ['a' => 'File']]);

        $this->import($file, ['mode' => 'overwrite'])->assertSessionHasErrors('resolutions');
        // An entry left without a choice is the same as no entry.
        $this->import($file, ['mode' => 'overwrite', 'resolutions' => [['key' => 'common:a', 'version' => $version]]])->assertSessionHasErrors('resolutions');

        $this->assertSame(1, Import::count());
        $this->assertSame('Locally', $this->text('a'));
        $this->assertSame(['common:a' => 'One'], $this->baselines());
    }

    public function test_choosing_the_file_replaces_the_text_and_advances_the_baseline()
    {
        $this->import(json_encode(['common' => ['a' => 'One']]));
        $this->editInLocally('a', 'Locally');
        $version = TranslationKey::where('key', 'a')->sole()->translation('en')['version'];

        $this->import(json_encode(['common' => ['a' => 'File']]), [
            'mode' => 'overwrite',
            'resolutions' => [['key' => 'common:a', 'choice' => 'file', 'version' => $version]],
        ])->assertSessionHasNoErrors();

        $this->assertSame('File', $this->text('a'));
        $this->assertSame(['created' => 0, 'updated' => 1, 'skipped' => 0, 'rejected' => 0], $this->lastImport()->counts);
        $this->assertSame(['common:a' => 'File'], $this->baselines());
    }

    public function test_choosing_locally_keeps_the_text_and_the_same_file_does_not_ask_again()
    {
        $this->import(json_encode(['common' => ['a' => 'One']]));
        $this->editInLocally('a', 'Locally');
        $version = TranslationKey::where('key', 'a')->sole()->translation('en')['version'];
        $file = json_encode(['common' => ['a' => 'File']]);

        $this->import($file, [
            'mode' => 'overwrite',
            'resolutions' => [['key' => 'common:a', 'choice' => 'current', 'version' => $version]],
        ])->assertSessionHasNoErrors();

        $this->assertSame('Locally', $this->text('a'));
        $this->assertSame(['common:a' => 'File'], $this->baselines());
        $this->previewFile($file)->assertJsonPath('counts.conflict', 0)->assertJsonPath('counts.skipped', 1);
    }

    public function test_a_choice_made_on_a_stale_preview_is_rejected_and_keeps_the_baseline()
    {
        $this->import(json_encode(['common' => ['a' => 'One']]));
        $this->editInLocally('a', 'Locally');
        $seen = TranslationKey::where('key', 'a')->sole()->translation('en')['version'];
        // Someone edits the text after the preview was shown.
        $this->editInLocally('a', 'Newer');

        $this->import(json_encode(['common' => ['a' => 'File']]), [
            'mode' => 'overwrite',
            'resolutions' => [['key' => 'common:a', 'choice' => 'file', 'version' => $seen]],
        ])->assertSessionHasNoErrors();

        $import = $this->lastImport();
        $this->assertSame(1, $import->counts['rejected']);
        $this->assertSame('This text changed after the preview. Preview the file again.', $import->rejected_rows[0]['reason']);
        $this->assertSame('Newer', $this->text('a'));
        $this->assertSame(['common:a' => 'One'], $this->baselines());
    }

    public function test_an_import_without_choices_rejects_conflicting_rows_one_by_one()
    {
        // The API path: it cannot choose, so each conflict is rejected when the import runs.
        $this->import(json_encode(['common' => ['a' => 'One', 'b' => 'Two']]));
        $this->editInLocally('a', 'Locally');

        $file = UploadedFile::fake()->createWithContent('en.json', json_encode(['common' => ['a' => 'File', 'b' => 'Two v2']]));
        $import = app(QueueImport::class)->handle($this->project, $file, 'en', 'json', 'overwrite', null, Actor::user($this->owner))->fresh();

        $this->assertSame(['created' => 0, 'updated' => 1, 'skipped' => 0, 'rejected' => 1], $import->counts);
        $this->assertSame('common:a', $import->rejected_rows[0]['key']);
        $this->assertSame(['Locally', 'Two v2'], [$this->text('a'), $this->text('b')]);
        $this->assertSame(['common:a' => 'One', 'common:b' => 'Two v2'], $this->baselines());
    }

    public function test_running_the_same_import_again_changes_nothing()
    {
        $this->import(json_encode(['common' => ['a' => 'One', 'b' => 'Two']]));
        $this->editInLocally('a', 'Locally');
        $version = TranslationKey::where('key', 'a')->sole()->translation('en')['version'];
        $entries = ['common:a' => 'File', 'common:b' => 'Two v2'];
        $import = Import::create([
            'project_id' => $this->project->id, 'locale' => 'en', 'format' => 'json', 'mode' => 'overwrite', 'file_name' => 'en.json',
            'status' => 'queued', 'rejected_rows' => [], 'resolutions' => [['key' => 'common:a', 'choice' => 'file', 'version' => $version]],
        ]);
        $importer = app(ImportTranslations::class);

        $importer->handle($this->project, $import, $entries, Actor::user($this->owner));
        $this->assertSame(['created' => 0, 'updated' => 2, 'skipped' => 0, 'rejected' => 0], $import->fresh()->counts);
        $events = AuditEvent::where('action', 'translation.updated')->count();

        $importer->handle($this->project, $import->fresh(), $entries, Actor::user($this->owner));
        $this->assertSame(['created' => 0, 'updated' => 0, 'skipped' => 2, 'rejected' => 0], $import->fresh()->counts);
        $this->assertSame($events, AuditEvent::where('action', 'translation.updated')->count());
        $this->assertSame(['File', 'Two v2'], [$this->text('a'), $this->text('b')]);
        $this->assertSame(['common:a' => 'File', 'common:b' => 'Two v2'], $this->baselines());
    }

    public function test_a_failed_write_never_advances_the_baseline()
    {
        $this->import(json_encode(['common' => ['a' => 'One', 'b' => 'Two']]));
        $this->app->instance(SaveTranslation::class, new class extends SaveTranslation
        {
            public function __construct() {}

            public function handle(...$arguments): TranslationKey
            {
                throw new VersionConflict($arguments[1]);
            }
        });

        $this->import(json_encode(['common' => ['a' => 'One v2', 'b' => 'Two']]), ['mode' => 'overwrite'])->assertSessionHasNoErrors();

        $this->assertSame(['created' => 0, 'updated' => 0, 'skipped' => 1, 'rejected' => 1], $this->lastImport()->counts);
        $this->assertSame('One', $this->text('a'));
        $this->assertSame(['common:a' => 'One', 'common:b' => 'Two'], $this->baselines());
    }
}
