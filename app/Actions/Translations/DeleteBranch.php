<?php

namespace App\Actions\Translations;

use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Models\ImportBaseline;
use App\Models\Project;
use App\Models\TranslationKey;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class DeleteBranch
{
    public function __construct(private AuditRecorder $audit) {}

    /**
     * Discard a branch: its keys and its import baselines, nothing else. Main and other branches are untouched.
     * One `branch.deleted` event lists the discarded keys (data-model.md#branch-merge).
     *
     * @return int how many keys were discarded
     *
     * @throws InvalidArgumentException when the branch is main or holds no keys
     */
    public function handle(Project $project, string $branch, Actor $actor): int
    {
        $branch = TranslationKey::branchName($branch) ?? throw new InvalidArgumentException('Main cannot be merged or deleted; name a branch.');

        return DB::transaction(function () use ($project, $branch, $actor) {
            $keys = TranslationKey::onBranch($branch)->where('project_id', $project->id);
            $labels = (clone $keys)->get(['namespace', 'key'])->map(fn (TranslationKey $key) => $key->label())->sort()->values()->all();

            if ($labels === []) {
                throw new InvalidArgumentException('The project has no branch with this name.');
            }

            $this->audit->record(
                action: 'branch.deleted',
                actor: $actor,
                subject: ['type' => 'project', 'id' => $project->id, 'label' => $project->name, 'branch' => $branch],
                changes: ['keys' => ['before' => $labels, 'after' => null]],
                teamId: $project->team_id,
                projectId: $project->id,
            );

            $keys->delete();
            ImportBaseline::where('project_id', $project->id)->where('branch', $branch)->delete();

            return count($labels);
        });
    }
}
