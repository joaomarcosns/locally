<?php

namespace App\Actions\Webhooks;

use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Models\Project;
use App\Models\Webhook;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class ConnectSlack
{
    /** Slack incoming webhooks only: the server never posts anywhere else for a Slack destination. */
    public const URL_PATTERN = '#^https://hooks\.slack\.com/services/[A-Za-z0-9_/-]+$#';

    public function __construct(private AuditRecorder $audit) {}

    /**
     * Connect a Slack channel through its incoming webhook address, which is stored encrypted and never shown
     * or audited again.
     *
     * @param  list<string>  $events
     *
     * @throws InvalidArgumentException when the address is not a Slack incoming webhook or no known event is chosen
     */
    public function handle(Project $project, string $hookUrl, string $channel, array $events, Actor $actor): Webhook
    {
        $events = array_values(array_unique($events));

        if (preg_match(self::URL_PATTERN, $hookUrl) !== 1) {
            throw new InvalidArgumentException('Use a Slack incoming webhook address.');
        }

        if ($events === [] || array_diff($events, Webhook::EVENTS) !== []) {
            throw new InvalidArgumentException('Choose at least one known event.');
        }

        $channel = '#'.ltrim(trim($channel), '#');

        return DB::transaction(function () use ($project, $hookUrl, $channel, $events, $actor) {
            $webhook = Webhook::create([
                'project_id' => $project->id,
                'type' => 'slack',
                'channel' => $channel,
                'secret' => $hookUrl,
                'events' => $events,
            ]);

            $this->audit->record(
                action: 'webhook.created',
                actor: $actor,
                subject: ['type' => 'webhook', 'id' => $webhook->id, 'label' => $webhook->label()],
                changes: AuditRecorder::diff([], ['channel' => $channel, 'events' => $events]),
                teamId: $project->team_id,
                projectId: $project->id,
            );

            return $webhook;
        });
    }
}
