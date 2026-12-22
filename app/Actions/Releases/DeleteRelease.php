<?php

namespace App\Actions\Releases;

use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Models\Project;
use App\Models\Release;
use App\Models\ReleaseFile;
use Illuminate\Support\Facades\DB;

class DeleteRelease
{
    public function __construct(private AuditRecorder $audit) {}

    public function handle(Project $project, Release $release, Actor $actor): void
    {
        DB::transaction(function () use ($project, $release, $actor) {
            // Two deletes at once: only the one that removed the document records it.
            if (Release::where('_id', $release->id)->delete() === 0) {
                return;
            }

            ReleaseFile::where('release_id', $release->id)->delete();

            $this->audit->record(
                action: 'release.deleted',
                actor: $actor,
                subject: ['type' => 'release', 'id' => $release->id, 'label' => $release->name],
                changes: AuditRecorder::diff(['locales' => $release->locales, 'keys' => $release->keys], []),
                teamId: $project->team_id,
                projectId: $project->id,
            );
        });
    }
}
