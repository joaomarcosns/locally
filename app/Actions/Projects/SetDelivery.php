<?php

namespace App\Actions\Projects;

use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Exceptions\VersionConflict;
use App\Models\Project;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SetDelivery
{
    public function __construct(private AuditRecorder $audit) {}

    /**
     * Turn the public delivery link on with a new key (which also replaces an old one), or off.
     * The key is never written to the audit log.
     *
     * @throws VersionConflict when the project changed first
     */
    public function handle(Project $project, bool $enabled, int $expectedVersion, Actor $actor): Project
    {
        return DB::transaction(function () use ($project, $enabled, $expectedVersion, $actor) {
            $wasEnabled = $project->delivery_key !== null;
            $query = Project::where('_id', $project->id)->where('version', $expectedVersion);
            $set = ['version' => $expectedVersion + 1, 'updated_at' => now()];

            $matched = $enabled
                ? $query->update([...$set, 'delivery_key' => 'dlv_'.Str::random(32)])
                : $query->update([...$set, '$unset' => ['delivery_key' => '']]);

            if ($matched === 0) {
                throw new VersionConflict($project->fresh() ?? $project);
            }

            $this->audit->record(
                action: 'project.delivery_changed',
                actor: $actor,
                subject: ['type' => 'project', 'id' => $project->id, 'label' => $project->name],
                changes: [
                    'enabled' => ['before' => $wasEnabled, 'after' => $enabled],
                    ...($enabled && $wasEnabled ? ['key' => ['before' => 'previous key', 'after' => 'new key']] : []),
                ],
                teamId: $project->team_id,
                projectId: $project->id,
                subjectVersion: $expectedVersion + 1,
            );

            return $project->fresh() ?? $project;
        });
    }
}
