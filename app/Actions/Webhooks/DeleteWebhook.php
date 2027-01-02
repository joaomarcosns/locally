<?php

namespace App\Actions\Webhooks;

use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Models\Project;
use App\Models\Webhook;
use Illuminate\Support\Facades\DB;

class DeleteWebhook
{
    public function __construct(private AuditRecorder $audit) {}

    public function handle(Project $project, Webhook $webhook, Actor $actor): void
    {
        DB::transaction(function () use ($project, $webhook, $actor) {
            $this->audit->record(
                action: 'webhook.deleted',
                actor: $actor,
                subject: ['type' => 'webhook', 'id' => $webhook->id, 'label' => $webhook->label()],
                changes: AuditRecorder::diff(['url' => $webhook->url, 'channel' => $webhook->channel, 'events' => $webhook->events], []),
                teamId: $project->team_id,
                projectId: $project->id,
            );

            $webhook->delete();
        });
    }
}
