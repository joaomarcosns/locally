<?php

namespace App\Jobs;

use App\Models\Webhook;
use App\Models\WebhookDelivery;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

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

        $started = hrtime(true);
        $status = null;
        $error = null;

        try {
            $response = Http::timeout(10)
                // The address is checked only when saved, so a redirect could reach the private network.
                ->withoutRedirecting()
                ->withHeaders([
                    'Content-Type' => 'application/json',
                    'User-Agent' => 'Locally-Webhook/1',
                    'Locally-Event' => $this->payload['action'],
                    'Locally-Signature' => self::signature($webhook->secret, $body, time()),
                ])
                ->withBody($body, 'application/json')
                ->post($webhook->url);
            $status = $response->status();

            // throw() only covers 4xx/5xx; an unfollowed redirect is a failed delivery too.
            if (! $response->successful()) {
                throw new RequestException($response);
            }
        } catch (RequestException $exception) {
            $status = $exception->response->status();
            $error = "HTTP $status";

            throw $exception;
        } catch (ConnectionException $exception) {
            $error = Str::limit($exception->getMessage(), 200);

            throw $exception;
        } finally {
            // Logged before the retry is scheduled, so the page shows every attempt.
            WebhookDelivery::create([
                'webhook_id' => $webhook->id,
                'event_id' => $this->payload['id'],
                'action' => $this->payload['action'],
                'attempt' => $this->attempts(),
                'succeeded' => $error === null,
                'response_status' => $status,
                'error' => $error,
                'duration_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
                'attempted_at' => now(),
            ]);
        }
    }

    /** "t=<unix time>,v1=<hex HMAC-SHA256 of "<t>.<body>">", so receivers can check origin and age. */
    public static function signature(string $secret, string $body, int $time): string
    {
        return "t={$time},v1=".hash_hmac('sha256', "{$time}.{$body}", $secret);
    }
}
