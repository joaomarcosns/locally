<?php

namespace App\Actions\Glossary;

use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Models\GlossaryTerm;
use App\Models\Project;
use Illuminate\Support\Facades\DB;

class RemoveGlossaryTerm
{
    public function __construct(private AuditRecorder $audit) {}

    public function handle(Project $project, GlossaryTerm $term, Actor $actor): void
    {
        DB::transaction(function () use ($project, $term, $actor) {
            $this->audit->record(
                action: 'glossary.term_removed',
                actor: $actor,
                subject: ['type' => 'glossary_term', 'id' => $term->id, 'label' => $term->term],
                changes: AuditRecorder::diff(['term' => $term->term, 'translations' => $term->translations, 'note' => $term->note], []),
                teamId: $project->team_id,
                projectId: $project->id,
            );

            $term->delete();
        });
    }
}
