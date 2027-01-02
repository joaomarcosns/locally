<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * An e-mail to someone mentioned with @Name in a key comment.
 */
class MentionedOnKey extends Notification implements ShouldQueue
{
    use Queueable;

    /** Plain values, not models: the queued e-mail does not depend on the project still loading the same way. */
    public function __construct(public string $authorName, public string $projectName, public string $keyLabel, public string $body, public string $url) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Checked when the queued e-mail is sent, with the person reloaded: turning mention e-mails off also stops
     * the ones already waiting in the queue.
     */
    public function shouldSend(User $notifiable, string $channel): bool
    {
        return $notifiable->wantsMentionEmails();
    }

    public function toMail(User $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__(':name mentioned you on :key', ['name' => $this->authorName, 'key' => $this->keyLabel]))
            ->line(__(':name mentioned you in :project:', ['name' => $this->authorName, 'project' => $this->projectName]))
            ->line('> '.Str::limit($this->body, 500))
            ->action(__('Open the key'), $this->url)
            ->line(__('Don\'t want e-mails about mentions? [Turn them off](:url) with one click, or in your profile settings.', [
                'url' => URL::signedRoute('mentions.unsubscribe', ['user' => $notifiable->id]),
            ]));
    }
}
