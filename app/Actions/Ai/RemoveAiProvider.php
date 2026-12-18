<?php

namespace App\Actions\Ai;

use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Models\TeamAiProvider;
use Illuminate\Support\Facades\DB;

class RemoveAiProvider
{
    public function __construct(private AuditRecorder $audit) {}

    /**
     * Forget a provider and its key. If it was active, suggestions fall back to the server-wide key, if any.
     */
    public function handle(TeamAiProvider $provider, Actor $actor): void
    {
        DB::transaction(function () use ($provider, $actor) {
            $provider->delete();

            $this->audit->record(
                action: 'ai_provider.removed',
                actor: $actor,
                subject: ['type' => 'ai_provider', 'id' => $provider->id, 'label' => $provider->provider->label()],
                changes: AuditRecorder::diff(['key' => $provider->keyHint(), 'model' => $provider->model, 'active' => $provider->active], []),
                teamId: $provider->team_id,
                subjectVersion: $provider->version,
            );
        });
    }
}
