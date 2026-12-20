<?php

namespace App\Actions\Webhooks;

use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Models\Project;
use App\Models\Webhook;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class CreateWebhook
{
    public function __construct(private AuditRecorder $audit) {}

    /**
     * Add a webhook. Returns it with its signing secret, which is shown once.
     *
     * @param  list<string>  $events
     * @return array{0: Webhook, 1: string}
     *
     * @throws InvalidArgumentException when no known event is chosen
     */
    public function handle(Project $project, string $url, array $events, Actor $actor): array
    {
        $events = array_values(array_unique($events));

        if ($events === [] || array_diff($events, Webhook::EVENTS) !== []) {
            throw new InvalidArgumentException('Choose at least one known event.');
        }

        $secret = 'whsec_'.Str::random(32);

        $webhook = DB::transaction(function () use ($project, $url, $events, $actor, $secret) {
            $webhook = Webhook::create(['project_id' => $project->id, 'url' => $url, 'secret' => $secret, 'events' => $events]);

            $this->audit->record(
                action: 'webhook.created',
                actor: $actor,
                subject: ['type' => 'webhook', 'id' => $webhook->id, 'label' => $url],
                changes: AuditRecorder::diff([], ['url' => $url, 'events' => $events]),
                teamId: $project->team_id,
                projectId: $project->id,
            );

            return $webhook;
        });

        return [$webhook, $secret];
    }
}
