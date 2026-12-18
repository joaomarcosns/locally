<?php

namespace App\Actions\Translations;

use App\Audit\Actor;
use App\Jobs\ImportTranslations as ImportJob;
use App\Models\Import;
use App\Models\Project;
use App\Support\TranslationFile;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;

class QueueImport
{
    /**
     * Keep the uploaded file and queue the import. The file is read once here, so a file that is not in the
     * chosen format is refused at once instead of failing later in the queue.
     *
     * @throws InvalidArgumentException when the locale is not a project language or the file cannot be read
     */
    public function handle(Project $project, UploadedFile $file, string $locale, string $format, string $mode, ?string $namespace, Actor $actor): Import
    {
        if (! in_array($locale, $project->locales, true)) {
            throw new InvalidArgumentException('The locale is not one of the project languages.');
        }

        TranslationFile::parse((string) $file->get(), $format, $namespace);

        $import = Import::create([
            'project_id' => $project->id,
            'locale' => $locale,
            'format' => $format,
            'mode' => $mode,
            'namespace' => $namespace,
            'file_name' => $file->getClientOriginalName(),
            'path' => $file->store('imports', 'local'),
            'status' => 'queued',
            'rejected_rows' => [],
            'actor' => $actor->toArray(),
        ]);

        ImportJob::dispatch($import->id, $actor);

        return $import;
    }
}
