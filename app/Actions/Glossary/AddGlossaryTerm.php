<?php

namespace App\Actions\Glossary;

use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Models\GlossaryTerm;
use App\Models\Project;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class AddGlossaryTerm
{
    public function __construct(private AuditRecorder $audit) {}

    /**
     * @param  array<string, string|null>  $translations  agreed text by target locale; empty ones are dropped
     *
     * @throws InvalidArgumentException when the term exists or a locale is not a project language
     */
    public function handle(Project $project, string $term, array $translations, ?string $note, Actor $actor): GlossaryTerm
    {
        $term = trim($term);
        $translations = array_filter(array_map(fn ($text) => trim((string) $text), $translations), fn ($text) => $text !== '');

        if (array_diff(array_keys($translations), $project->locales) !== []) {
            throw new InvalidArgumentException('Only the project languages can be given.');
        }

        if (GlossaryTerm::where('project_id', $project->id)->where('term', $term)->exists()) {
            throw new InvalidArgumentException('This term is already in the glossary.');
        }

        return DB::transaction(function () use ($project, $term, $translations, $note, $actor) {
            $glossaryTerm = GlossaryTerm::create(['project_id' => $project->id, 'term' => $term, 'translations' => $translations, 'note' => $note, 'version' => 1]);

            $this->audit->record(
                action: 'glossary.term_added',
                actor: $actor,
                subject: ['type' => 'glossary_term', 'id' => $glossaryTerm->id, 'label' => $term],
                changes: AuditRecorder::diff([], ['term' => $term, 'translations' => $translations, 'note' => $note]),
                teamId: $project->team_id,
                projectId: $project->id,
            );

            return $glossaryTerm;
        });
    }
}
