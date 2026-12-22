<?php

namespace App\Actions\Screenshots;

use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Models\KeyScreenshot;
use App\Models\Project;
use App\Models\TranslationKey;
use Illuminate\Support\Facades\DB;

class RemoveKeyScreenshot
{
    public function __construct(private AuditRecorder $audit) {}

    public function handle(Project $project, TranslationKey $key, KeyScreenshot $screenshot, Actor $actor): void
    {
        DB::transaction(function () use ($project, $key, $screenshot, $actor) {
            // Two removals at once: only the one that deleted the document records it.
            if (KeyScreenshot::where('_id', $screenshot->id)->delete() === 0) {
                return;
            }

            $this->audit->record(
                action: 'key.screenshot_removed',
                actor: $actor,
                subject: ['type' => 'translation_key', 'id' => $key->id, 'label' => $key->label()],
                changes: AuditRecorder::diff(['screenshot' => $screenshot->name], []),
                teamId: $project->team_id,
                projectId: $project->id,
            );
        });

        // After the commit, so a rolled-back removal keeps its file.
        KeyScreenshot::disk()->delete($screenshot->path);
    }
}
