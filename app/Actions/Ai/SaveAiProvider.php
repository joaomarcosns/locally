<?php

namespace App\Actions\Ai;

use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Enums\AiProvider;
use App\Exceptions\VersionConflict;
use App\Models\Team;
use App\Models\TeamAiProvider;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class SaveAiProvider
{
    public function __construct(private AuditRecorder $audit) {}

    /**
     * Add or change one of the team's AI providers. A null or empty key keeps the saved one. Making a provider
     * active turns the others off, since suggestions use one provider at a time.
     *
     * @throws InvalidArgumentException when a new cloud provider has no key, or Ollama has no URL
     * @throws VersionConflict when someone saved this provider since $expectedVersion (null: it did not exist)
     */
    public function handle(
        Team $team,
        AiProvider $provider,
        ?string $secret,
        ?string $baseUrl,
        ?string $model,
        bool $active,
        ?int $expectedVersion,
        Actor $actor,
    ): TeamAiProvider {
        $secret = filled($secret) ? trim($secret) : null;
        $model = filled($model) ? trim($model) : $provider->defaultModel();

        if (! $provider->usesKey() && blank($baseUrl)) {
            throw new InvalidArgumentException(__('Enter the address of your Ollama server.'));
        }

        return DB::transaction(function () use ($team, $provider, $secret, $baseUrl, $model, $active, $expectedVersion, $actor) {
            $saved = TeamAiProvider::where('team_id', $team->id)->where('provider', $provider->value)->first();

            if ($saved?->version !== $expectedVersion) {
                throw new VersionConflict($saved ?? $team);
            }

            if ($saved === null && $provider->usesKey() && $secret === null) {
                throw new InvalidArgumentException(__('Enter the API key.'));
            }

            $before = $saved === null ? [] : $this->snapshot($saved);
            $saved ??= new TeamAiProvider(['team_id' => $team->id, 'provider' => $provider, 'version' => 0]);

            $saved->fill([
                'base_url' => $provider->usesKey() ? null : rtrim((string) $baseUrl, '/'),
                'model' => $model,
                'active' => $active,
                'version' => $saved->version + 1,
                'updated_by' => $actor->id,
            ]);

            if ($secret !== null) {
                $saved->secret = $secret;
            }

            $saved->save();

            $this->record('ai_provider.saved', $saved, AuditRecorder::diff($before, $this->snapshot($saved)), $team, $actor);

            if ($active) {
                $others = TeamAiProvider::where('team_id', $team->id)->where('active', true)->where('_id', '!=', $saved->id)->get();

                foreach ($others as $other) {
                    $other->update(['active' => false, 'version' => $other->version + 1, 'updated_by' => $actor->id]);
                    $this->record('ai_provider.saved', $other, ['active' => ['before' => true, 'after' => false]], $team, $actor);
                }
            }

            return $saved;
        });
    }

    /**
     * What the audit log keeps: never the key itself, only its last characters.
     *
     * @return array<string, mixed>
     */
    private function snapshot(TeamAiProvider $provider): array
    {
        return [
            'key' => $provider->keyHint(),
            'base_url' => $provider->base_url,
            'model' => $provider->model,
            'active' => $provider->active,
        ];
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function record(string $action, TeamAiProvider $provider, array $changes, Team $team, Actor $actor): void
    {
        $this->audit->record(
            action: $action,
            actor: $actor,
            subject: ['type' => 'ai_provider', 'id' => $provider->id, 'label' => $provider->provider->label()],
            changes: $changes,
            teamId: $team->id,
            subjectVersion: $provider->version,
        );
    }
}
