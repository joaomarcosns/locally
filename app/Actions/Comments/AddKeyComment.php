<?php

namespace App\Actions\Comments;

use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Models\KeyComment;
use App\Models\Project;
use App\Models\TranslationKey;
use App\Models\User;
use App\Notifications\MentionedOnKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use InvalidArgumentException;

class AddKeyComment
{
    public function __construct(private AuditRecorder $audit) {}

    /**
     * @param  list<string>  $mentionIds  people picked from the @ list; kept only if they are on the team and their
     *
     *                                    @Name is still in the text
     *
     * @throws InvalidArgumentException when the text is empty or too long
     */
    public function handle(Project $project, TranslationKey $key, User $author, string $body, array $mentionIds, Actor $actor): KeyComment
    {
        $body = trim($body);

        if ($body === '' || mb_strlen($body) > KeyComment::MAX_LENGTH) {
            throw new InvalidArgumentException('A comment needs between 1 and '.KeyComment::MAX_LENGTH.' characters.');
        }

        $mentioned = $project->team->members()->whereIn('id', array_values(array_unique($mentionIds)))->get()
            // The whole name: "@Ana Maria" does not mention "Ana".
            ->filter(fn (User $user) => $user->id !== $author->id && preg_match('/@'.preg_quote($user->name, '/').'(?![\p{L}\p{N}])/u', $body) === 1)
            ->values();

        $comment = DB::transaction(function () use ($project, $key, $author, $body, $mentioned, $actor) {
            $comment = KeyComment::create([
                'project_id' => $project->id,
                'key_id' => $key->id,
                'author_id' => $author->id,
                'body' => $body,
                'mentions' => $mentioned->pluck('id')->all(),
            ]);

            $this->audit->record(
                action: 'key.comment_added',
                actor: $actor,
                subject: ['type' => 'translation_key', 'id' => $key->id, 'label' => $key->label()],
                changes: AuditRecorder::diff([], ['comment' => $body]),
                teamId: $project->team_id,
                projectId: $project->id,
            );

            return $comment;
        });

        // Sent once the transaction has returned: a failed or retried commit never e-mails anyone.
        Notification::send($mentioned, new MentionedOnKey($author->name, $project->name, $key->label(), $body, route('projects.show', [
            'current_team' => $project->team->slug,
            'project' => $project->slug,
            'search' => $key->label(),
        ])));

        return $comment;
    }
}
