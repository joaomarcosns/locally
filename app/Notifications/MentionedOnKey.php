<?php

namespace App\Notifications;

use App\Models\Project;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * An e-mail to someone mentioned with @Name in a key comment.
 */
class MentionedOnKey extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $authorName, public Project $project, public string $keyLabel, public string $body) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__(':name mentioned you on :key', ['name' => $this->authorName, 'key' => $this->keyLabel]))
            ->line(__(':name mentioned you in :project:', ['name' => $this->authorName, 'project' => $this->project->name]))
            ->line('> '.Str::limit($this->body, 500))
            ->action(__('Open the key'), route('projects.show', [
                'current_team' => $this->project->team->slug,
                'project' => $this->project->slug,
                'search' => $this->keyLabel,
            ]));
    }
}
