<?php

namespace App\Jobs;

use App\Actions\Translations\ExportTranslations;
use App\Models\Project;
use App\Models\User;
use App\Notifications\ExportArchiveReady;
use App\Support\TranslationFile;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\URL;

/**
 * Builds the ZIP of every project language in one format and e-mails the requester a 24-hour signed link.
 * Retries rebuild the whole archive under the same id, so a retry overwrites, never duplicates.
 */
class BuildExportArchive implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public int $timeout = 600;

    public function __construct(public string $projectId, public string $userId, public string $format, public string $archiveId) {}

    public function handle(ExportTranslations $export): void
    {
        $project = Project::find($this->projectId);
        $user = User::find($this->userId);

        // The project is gone or the person lost access while the job waited: nothing to build or send.
        if (! $project || ! $user || ! $user->can('view', $project)) {
            return;
        }

        $violations = $export->archive($project, $this->format, $this->archiveId);

        $url = URL::temporarySignedRoute('archives.download', now()->addDay(), [
            'current_team' => $project->team->slug,
            'project' => $project->slug,
            'archive' => $this->archiveId,
            'format' => $this->format,
        ]);

        $user->notify(new ExportArchiveReady(
            $project->name, $this->format, TranslationFile::fileName("{$project->slug}-{$this->format}", 'zip'), $url, $violations,
        ));
    }

    /** After the last try: remove anything stored, so no archive stays without a link pointing to it. */
    public function failed(): void
    {
        if ($project = Project::find($this->projectId)) {
            ExportTranslations::archiveDisk()->delete(ExportTranslations::archivePath($project, $this->archiveId));
        }
    }
}
