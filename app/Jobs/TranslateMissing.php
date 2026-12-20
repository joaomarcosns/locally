<?php

namespace App\Jobs;

use App\Actions\Translations\TranslateMissing as Translator;
use App\Audit\Actor;
use App\Models\Project;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class TranslateMissing implements ShouldQueue
{
    use Queueable;

    // Not retried: a provider outage would fail again; the person can start a new run, which skips what is done.
    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(public string $projectId, public string $locale, public Actor $actor) {}

    public function handle(Translator $translator): void
    {
        $translator->handle(Project::findOrFail($this->projectId), $this->locale, $this->actor);
    }
}
