<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

/**
 * The daily e-mail to reviewers: how many translations wait in each project's review queue.
 */
class ReviewDigest extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  list<array{name: string, waiting: int, url: string}>  $projects
     */
    public function __construct(public string $teamName, public array $projects) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $total = array_sum(array_column($this->projects, 'waiting'));
        $mail = (new MailMessage)
            ->subject(__(':count translations wait for review in :team', ['count' => $total, 'team' => $this->teamName]))
            ->line(__('These projects have translations waiting for review:'));

        foreach ($this->projects as $project) {
            $mail->line(__(':project: :count waiting', ['project' => $project['name'], 'count' => $project['waiting']]));
        }

        return $mail->action(__('Open the review queue'), $this->projects[0]['url'])
            ->line(__('Don\'t want this e-mail? [Turn it off](:url) with one click, or in your profile settings.', [
                'url' => URL::signedRoute('review-digest.unsubscribe', ['user' => $notifiable->id]),
            ]));
    }
}
