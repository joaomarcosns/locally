<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The e-mail that a "download all languages" archive is ready, with its signed link.
 */
class ExportArchiveReady extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $projectName, public string $format, public string $fileName, public string $url, public int $lengthViolations = 0) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject(__('Your :project archive is ready', ['project' => $this->projectName]))
            ->line(__('Every language of :project in :format is ready to download as :file.', [
                'project' => $this->projectName, 'format' => $this->format, 'file' => $this->fileName,
            ]));

        if ($this->lengthViolations > 0) {
            $mail->line(__(':count texts are longer than their platform limit. They are exported as they are.', ['count' => $this->lengthViolations]));
        }

        return $mail->action(__('Download the archive'), $this->url)
            ->line(__('The link works for 24 hours, and only for members who can still open the project.'));
    }
}
