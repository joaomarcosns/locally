<?php

namespace App\Actions\Translations;

use App\Audit\Actor;
use App\Exceptions\UnresolvedImportConflicts;
use App\Jobs\ImportTranslations as ImportJob;
use App\Models\Import;
use App\Models\Project;
use App\Models\TranslationKey;
use App\Support\TranslationFile;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;

class QueueImport
{
    public function __construct(private ImportTranslations $importTranslations) {}

    /**
     * Keep the uploaded file and queue the import. The file is read once here, so a file that is not in the
     * chosen format is refused at once instead of failing later in the queue.
     *
     * With $resolutions (the web form), every conflict of the preview needs a choice first. Without them (the API),
     * conflicts are rejected row by row when the import runs (data-model.md#import_baselines).
     *
     * @param  list<array{key: string, choice: 'file'|'current', version: int}>|null  $resolutions
     * @param  string|null  $branch  the branch to import into; null (or "main") is main
     *
     * @throws InvalidArgumentException when the locale is not a project language or the file cannot be read
     * @throws UnresolvedImportConflicts when a conflict has no choice
     */
    public function handle(Project $project, UploadedFile $file, string $locale, string $format, string $mode, ?string $namespace, Actor $actor, ?array $resolutions = null, ?string $branch = null): Import
    {
        $branch = TranslationKey::branchName($branch);

        if (! in_array($locale, $project->locales, true)) {
            throw new InvalidArgumentException('The locale is not one of the project languages.');
        }

        $entries = TranslationFile::parse((string) $file->get(), $format, $namespace);

        if ($resolutions !== null) {
            $chosen = array_column($resolutions, 'key');
            $rows = $this->importTranslations->preview($project, $locale, $mode, $entries, $file->getClientOriginalName(), branch: $branch)['rows'];

            foreach ($rows as $row) {
                if ($row['change'] === 'conflict' && ! in_array($row['key'], $chosen, true)) {
                    throw new UnresolvedImportConflicts;
                }
            }
        }

        $import = Import::create([
            'project_id' => $project->id,
            'branch' => $branch,
            'locale' => $locale,
            'format' => $format,
            'mode' => $mode,
            'namespace' => $namespace,
            'file_name' => $file->getClientOriginalName(),
            'path' => $file->store('imports', 'local'),
            'status' => 'queued',
            'rejected_rows' => [],
            'resolutions' => $resolutions ?? [],
            'actor' => $actor->toArray(),
        ]);

        ImportJob::dispatch($import->id, $actor);

        return $import;
    }
}
