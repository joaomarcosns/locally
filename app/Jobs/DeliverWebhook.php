<?php

namespace App\Jobs;

use App\Models\Project;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * POST one audit event to one webhook, signed with its secret, or as a formatted message to a Slack channel.
 * Retried with backoff; each attempt is logged in webhook_deliveries.
 */
class DeliverWebhook implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300, 1800];

    /** Slack answers these when the incoming webhook was removed or its channel archived: retrying cannot help. */
    private const SLACK_GONE = [403, 404, 410];

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(public string $webhookId, public array $payload) {}

    public function handle(): void
    {
        // Deleted (or the Slack channel disconnected) since the event: nothing to do.
        $webhook = Webhook::find($this->webhookId);

        if ($webhook === null) {
            return;
        }

        if ($webhook->isSlack()) {
            $this->deliverToSlack($webhook);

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
            $this->log($webhook, $status, $error, $started);
        }
    }

    /**
     * The Slack address is a credential: it never reaches the delivery log, an exception message or an error
     * report. A retry after a delivery that succeeded sends nothing, so the channel sees each event once.
     */
    private function deliverToSlack(Webhook $webhook): void
    {
        if (WebhookDelivery::where('webhook_id', $webhook->id)->where('event_id', $this->payload['id'])->where('succeeded', true)->exists()) {
            return;
        }

        $project = Project::with('team')->find((string) $this->payload['project_id']);

        if ($project === null) {
            return;
        }

        $started = hrtime(true);

        try {
            $response = Http::timeout(10)
                ->withoutRedirecting()
                ->withHeaders(['User-Agent' => 'Locally-Webhook/1'])
                ->post($webhook->secret, self::slackMessage($this->payload, $project));
            $status = $response->status();
        } catch (ConnectionException) {
            // Guzzle's message quotes the full address.
            $this->log($webhook, null, 'Connection failed', $started);

            throw new RuntimeException('Slack delivery failed: connection failed.');
        }

        if ($response->successful()) {
            $this->log($webhook, $status, null, $started);

            return;
        }

        $this->log($webhook, $status, "HTTP $status", $started);

        if ($status === 429) {
            // Slack's rate limit: wait as long as it asks before the next try.
            $retryAfter = (int) $response->header('Retry-After');
            $this->release($retryAfter > 0 ? $retryAfter : 30);

            return;
        }

        if (in_array($status, self::SLACK_GONE, true)) {
            $this->fail(new RuntimeException("Slack delivery failed: HTTP $status, the channel is disconnected."));

            return;
        }

        throw new RuntimeException("Slack delivery failed: HTTP $status.");
    }

    /**
     * A Slack message with mrkdwn text escaped as Slack asks (&, <, >) and a link to the review queue for
     * translation events, to the key in the editor for key events, or to the project otherwise.
     *
     * @param  array<string, mixed>  $payload
     * @return array{text: string, unfurl_links: bool, unfurl_media: bool}
     */
    public static function slackMessage(array $payload, Project $project): array
    {
        $subject = $payload['subject'];
        $params = ['current_team' => $project->team->slug, 'project' => $project->slug];
        $group = strstr($payload['action'], '.', true) ?: $payload['action'];

        $link = match (true) {
            $group === 'translation' && isset($subject['locale']) => route('projects.review', [...$params, 'locale' => $subject['locale']]),
            $group === 'key' && $subject['type'] === 'translation_key' => route('projects.show', [...$params, 'search' => $subject['label']]),
            default => route('projects.show', $params),
        };

        $label = self::escape($subject['label']).(isset($subject['locale']) ? ' ('.self::escape($subject['locale']).')' : '');

        return [
            'text' => sprintf(
                '*%s* · `%s` · <%s|%s> by %s',
                self::escape($project->name),
                self::escape($payload['action']),
                $link,
                $label,
                self::escape($payload['actor']['display'] ?? ''),
            ),
            'unfurl_links' => false,
            'unfurl_media' => false,
        ];
    }

    /** "t=<unix time>,v1=<hex HMAC-SHA256 of "<t>.<body>">", so receivers can check origin and age. */
    public static function signature(string $secret, string $body, int $time): string
    {
        return "t={$time},v1=".hash_hmac('sha256', "{$time}.{$body}", $secret);
    }

    private static function escape(string $text): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text);
    }

    private function log(Webhook $webhook, ?int $status, ?string $error, int|float $started): void
    {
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
