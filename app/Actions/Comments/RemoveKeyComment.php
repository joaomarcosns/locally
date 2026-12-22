<?php

namespace App\Actions\Comments;

use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Models\KeyComment;
use App\Models\Project;
use App\Models\TranslationKey;
use Illuminate\Support\Facades\DB;

class RemoveKeyComment
{
    public function __construct(private AuditRecorder $audit) {}

    public function handle(Project $project, TranslationKey $key, KeyComment $comment, Actor $actor): void
    {
        DB::transaction(function () use ($project, $key, $comment, $actor) {
            // Two removals at once: only the one that deleted the document records it.
            if (KeyComment::where('_id', $comment->id)->delete() === 0) {
                return;
            }

            $this->audit->record(
                action: 'key.comment_removed',
                actor: $actor,
                subject: ['type' => 'translation_key', 'id' => $key->id, 'label' => $key->label()],
                changes: AuditRecorder::diff(['comment' => $comment->body], []),
                teamId: $project->team_id,
                projectId: $project->id,
            );
        });
    }
}
