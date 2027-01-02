<?php

namespace Tests\Feature\Projects;

use App\Actions\Projects\CreateProject;
use App\Actions\Teams\RemoveMember;
use App\Actions\Translations\CreateKey;
use App\Actions\Translations\ExportTranslations;
use App\Audit\Actor;
use App\Enums\TeamRole;
use App\Jobs\BuildExportArchive;
use App\Models\Project;
use App\Models\User;
use App\Notifications\ExportArchiveReady;
use App\Support\TranslationFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\RefreshMongoDatabase;
use Tests\TestCase;
use ZipArchive;

class ExportArchiveTest extends TestCase
{
    use RefreshMongoDatabase;

    private User $owner;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Notification::fake();
        $this->owner = User::factory()->create();
        $this->project = app(CreateProject::class)->handle(
            $this->owner->currentTeam, 'Checkout', 'en', ['pt-BR', 'de'], Actor::user($this->owner),
        );

        // Drafts are exported, so pt-BR has its own texts; de has none, so its file comes from the base-language fallback.
        $this->project->update(['settings' => ['require_review' => false]]);
        $create = app(CreateKey::class);
        $create->handle($this->project, 'checkout', 'button.pay', null, 'Pay now, it is "fast"', Actor::user($this->owner), ['pt-BR' => 'Pagar'], 5);
        $create->handle($this->project, 'common', 'title', null, 'Checkout & more', Actor::user($this->owner), ['pt-BR' => 'Finalizar & mais']);
    }

    /** @return array{current_team: string, project: string} */
    private function params(): array
    {
        return ['current_team' => $this->owner->currentTeam->slug, 'project' => $this->project->slug];
    }

    /** Requests the archive (the queue is sync in tests) and returns the link from the e-mail. */
    private function requestArchive(string $format, ?User $as = null): string
    {
        $as ??= $this->owner;
        $this->actingAs($as)->post(route('archives.store', $this->params()), ['format' => $format])
            ->assertSessionHasNoErrors()->assertRedirect();

        $url = null;
        Notification::assertSentTo($as, ExportArchiveReady::class, function (ExportArchiveReady $notification) use (&$url, $format) {
            if ($notification->format !== $format) {
                return false;
            }

            $url = $notification->url;

            return true;
        });

        return (string) $url;
    }

    /** @return array<string, string> entry name => contents */
    private function entries(string $zipContents): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'archive-test-');
        file_put_contents($path, $zipContents);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true);

        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            $entries[$name] = (string) $zip->getFromIndex($i);
        }

        $zip->close();
        unlink($path);
        ksort($entries);

        return $entries;
    }

    public function test_download_all_queues_one_archive_for_the_chosen_format()
    {
        Queue::fake();

        $this->actingAs($this->owner)->post(route('archives.store', $this->params()), ['format' => 'po'])
            ->assertRedirect()->assertInertiaFlash('toast.type', 'success');

        Queue::assertPushed(BuildExportArchive::class, 1);
        Queue::assertPushed(BuildExportArchive::class, fn (BuildExportArchive $job) => $job->format === 'po'
            && $job->projectId === $this->project->id && $job->userId === $this->owner->id && Str::isUuid($job->archiveId));

        $this->actingAs($this->owner)->post(route('archives.store', $this->params()), ['format' => 'exe'])->assertSessionHasErrors('format');
        $this->actingAs(User::factory()->create())->post(route('archives.store', $this->params()), ['format' => 'json'])->assertForbidden();
        Queue::assertPushed(BuildExportArchive::class, 1);
    }

    public function test_every_entry_of_the_archive_is_the_single_export_of_its_language()
    {
        foreach (['json', 'xliff', 'apple-strings'] as $format) {
            $response = $this->actingAs($this->owner)->get($this->requestArchive($format));
            $response->assertOk()->assertDownload("checkout-{$format}.zip");

            $expected = [];
            foreach (['en', 'pt-BR', 'de'] as $locale) {
                $single = $this->actingAs($this->owner)->get(route('projects.export', [...$this->params(), 'locale' => $locale, 'format' => $format]));
                $name = 'checkout-'.$locale.'.'.TranslationFile::FORMATS[$format];
                $single->assertDownload($name);
                $expected[$name] = $single->streamedContent();
            }
            ksort($expected);

            $this->assertSame($expected, $this->entries($response->streamedContent()), $format);
        }

        // The de file uses the base text as its fallback, as the single download does.
        $this->assertStringContainsString('Checkout & more', $expected['checkout-de.strings']);
        $this->assertStringContainsString('Finalizar & mais', $expected['checkout-pt-BR.strings']);
    }

    public function test_the_email_reports_length_violations_and_the_link()
    {
        $this->requestArchive('apple-strings');

        Notification::assertSentTo($this->owner, ExportArchiveReady::class, function (ExportArchiveReady $notification) {
            $mail = $notification->toMail($this->owner);

            // "Pay now, it is "fast"" in en and de passes the 5-character limit; "Pagar" in pt-BR does not.
            return $notification->via($this->owner) === ['mail']
                && $notification->lengthViolations === 2
                && $mail->actionUrl === $notification->url
                && $notification->fileName === 'checkout-apple-strings.zip';
        });
    }

    public function test_links_reject_unsigned_altered_and_expired_requests()
    {
        $url = $this->requestArchive('json');
        $this->actingAs($this->owner)->get($url)->assertOk();

        $archive = Str::between($url, '/archives/', '?');
        $this->actingAs($this->owner)->get(str_replace($archive, (string) Str::uuid(), $url))->assertForbidden();
        $this->actingAs($this->owner)->get(str_replace('format=json', 'format=po', $url))->assertForbidden();
        $this->actingAs($this->owner)->get(route('archives.download', [...$this->params(), 'archive' => $archive, 'format' => 'json']))->assertForbidden();

        $this->travel(25)->hours();
        $this->actingAs($this->owner)->get($url)->assertForbidden();
    }

    public function test_links_stop_working_after_the_person_leaves_the_team()
    {
        $member = User::factory()->create();
        $this->owner->currentTeam->addMember($member, TeamRole::Member);

        $url = $this->requestArchive('json', $member);
        $this->actingAs($member)->get($url)->assertOk();

        // Someone outside the team cannot use a valid link either.
        $this->actingAs(User::factory()->create())->get($url)->assertForbidden();

        app(RemoveMember::class)->handle($this->owner->currentTeam, $member, Actor::user($this->owner));
        $this->actingAs($member->fresh())->get($url)->assertForbidden();
    }

    public function test_the_job_builds_nothing_for_someone_who_lost_access()
    {
        $outsider = User::factory()->create();

        app()->call([new BuildExportArchive($this->project->id, $outsider->id, 'json', (string) Str::uuid()), 'handle']);

        $this->assertSame([], Storage::disk('local')->allFiles('archives'));
        Notification::assertNothingSent();
    }

    public function test_a_failing_language_publishes_nothing_and_a_retry_completes_the_archive()
    {
        $failed = false;
        $this->partialMock(ExportTranslations::class, function ($mock) use (&$failed) {
            $mock->shouldReceive('file')->andReturnUsing(function (Project $project, string $locale, string $format) use (&$failed) {
                if ($locale === 'de' && ! $failed) {
                    $failed = true;

                    throw new RuntimeException('Rendering failed.');
                }

                return (new ExportTranslations)->file($project, $locale, $format);
            });
        });

        $job = new BuildExportArchive($this->project->id, $this->owner->id, 'json', (string) Str::uuid());
        $this->assertSame(3, $job->tries);

        try {
            app()->call([$job, 'handle']);
            $this->fail('The first try should fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Rendering failed.', $exception->getMessage());
        }

        $this->assertSame([], Storage::disk('local')->allFiles('archives'));
        Notification::assertNothingSent();

        // The retry builds the whole archive under the same id.
        app()->call([$job, 'handle']);
        $path = ExportTranslations::archivePath($this->project, $job->archiveId);
        $this->assertSame([$path], Storage::disk('local')->allFiles('archives'));
        $this->assertSame(['checkout-de.json', 'checkout-en.json', 'checkout-pt-BR.json'], array_keys($this->entries((string) Storage::disk('local')->get($path))));
        Notification::assertSentToTimes($this->owner, ExportArchiveReady::class, 1);

        // When every try has failed, whatever was stored is removed.
        $job->failed();
        $this->assertSame([], Storage::disk('local')->allFiles('archives'));
    }

    public function test_cleanup_deletes_only_archives_whose_link_expired()
    {
        $disk = Storage::disk('local');
        $old = ExportTranslations::archivePath($this->project, (string) Str::uuid());
        $fresh = ExportTranslations::archivePath($this->project, (string) Str::uuid());
        $disk->put($old, 'zip');
        $disk->put($fresh, 'zip');
        touch($disk->path($old), now()->subHours(25)->getTimestamp());
        touch($disk->path($fresh), now()->subHours(23)->getTimestamp());

        $this->artisan('locally:prune-archives')->expectsOutput('Deleted 1 expired archives.')->assertSuccessful();

        $this->assertSame([$fresh], $disk->allFiles('archives'));
    }

    public function test_file_names_are_sanitized()
    {
        $this->assertSame('checkout-pt-BR.json', TranslationFile::fileName('checkout-pt-BR', 'json'));
        $this->assertSame('etc-passwd.zip', TranslationFile::fileName('../etc/passwd', 'zip'));
        $this->assertSame('a-b-c.zip', TranslationFile::fileName("a\r\nb\"c", '.zip'));
        $this->assertSame('file.file', TranslationFile::fileName('..', '/'));
    }
}
