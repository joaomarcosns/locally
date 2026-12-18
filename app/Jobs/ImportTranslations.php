<?php

namespace App\Jobs;

use App\Actions\Translations\ImportTranslations as Importer;
use App\Audit\Actor;
use App\Models\Import;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Runs one queued import. Imports are not retried: a second run would report already-imported keys as skipped.
 */
class ImportTranslations implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public string $importId, public Actor $actor) {}

    public function handle(Importer $importer): void
    {
        $importer->run(Import::findOrFail($this->importId), $this->actor);
    }

    public function failed(): void
    {
        if ($import = Import::find($this->importId)) {
            app(Importer::class)->fail($import);
        }
    }
}
