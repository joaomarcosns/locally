<?php

namespace App\Jobs;

use App\Models\Webhook;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;

/**
 * POST one audit event to one webhook, signed with its secret. Retried with backoff; nothing is stored.
 */
class DeliverWebhook implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300, 1800];

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(public string $webhookId, public array $payload) {}

    public function handle(): void
    {
        // Deleted since the event: nothing to do.
        $webhook = Webhook::find($this->webhookId);

        if ($webhook === null) {
            return;
        }

        $body = json_encode($this->payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        // shortcut: no delivery log in the UI; failures are visible in failed_jobs. Add one when people ask.
        Http::timeout(10)
            ->withHeaders([
                'Content-Type' => 'application/json',
                'User-Agent' => 'Locally-Webhook/1',
                'Locally-Event' => $this->payload['action'],
                'Locally-Signature' => self::signature($webhook->secret, $body, time()),
            ])
            ->withBody($body, 'application/json')
            ->post($webhook->url)
            ->throw();
    }

    /** "t=<unix time>,v1=<hex HMAC-SHA256 of "<t>.<body>">", so receivers can check origin and age. */
    public static function signature(string $secret, string $body, int $time): string
    {
        return "t={$time},v1=".hash_hmac('sha256', "{$time}.{$body}", $secret);
    }
}
