<?php

namespace App\Actions\Glossary;

use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Exceptions\VersionConflict;
use App\Models\GlossaryTerm;
use App\Models\Project;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class UpdateGlossaryTerm
{
    public function __construct(private AuditRecorder $audit) {}

    /**
     * Change a term, its translations, or its note, only if nobody changed it since $expectedVersion.
     *
     * @param  array<string, string|null>  $translations  agreed text by target locale; empty ones are dropped
     *
     * @throws InvalidArgumentException when another term has the new name or a locale is not a project language
     * @throws VersionConflict when the term changed first
     */
    public function handle(Project $project, GlossaryTerm $term, string $newTerm, array $translations, ?string $note, int $expectedVersion, Actor $actor): GlossaryTerm
    {
        $newTerm = trim($newTerm);
        $translations = array_filter(array_map(fn ($text) => trim((string) $text), $translations), fn ($text) => $text !== '');
        $note = filled($note) ? trim($note) : null;

        if (array_diff(array_keys($translations), $project->locales) !== []) {
            throw new InvalidArgumentException('Only the project languages can be given.');
        }

        if (GlossaryTerm::where('project_id', $project->id)->where('term', $newTerm)->where('_id', '!=', $term->id)->exists()) {
            throw new InvalidArgumentException('This term is already in the glossary.');
        }

        return DB::transaction(function () use ($project, $term, $newTerm, $translations, $note, $expectedVersion, $actor) {
            $before = ['term' => $term->term, 'translations' => $term->translations, 'note' => $term->note];
            $after = ['term' => $newTerm, 'translations' => $translations, 'note' => $note];

            $matched = GlossaryTerm::where('_id', $term->id)->where('version', $expectedVersion)
                ->update([...$after, 'version' => $expectedVersion + 1, 'updated_at' => now()]);

            if ($matched === 0) {
                throw new VersionConflict($term->fresh() ?? $term);
            }

            $this->audit->record(
                action: 'glossary.term_updated',
                actor: $actor,
                subject: ['type' => 'glossary_term', 'id' => $term->id, 'label' => $newTerm],
                changes: AuditRecorder::diff($before, $after),
                teamId: $project->team_id,
                projectId: $project->id,
                subjectVersion: $expectedVersion + 1,
            );

            return $term->fresh() ?? $term;
        });
    }
}
