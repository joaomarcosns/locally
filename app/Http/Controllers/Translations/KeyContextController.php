<?php

namespace App\Http\Controllers\Translations;

use App\Http\Controllers\Controller;
use App\Models\GlossaryTerm;
use App\Models\Project;
use App\Models\Team;
use App\Models\TranslationKey;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class KeyContextController extends Controller
{
    /**
     * What helps translate a key into one language: glossary terms in its base text, and translation memory:
     * approved translations of the same base text elsewhere in the team's projects.
     */
    public function __invoke(Request $request, string $currentTeam, string $project, string $key): JsonResponse
    {
        $team = Team::where('slug', $currentTeam)->firstOrFail();
        $project = $team->projects()->where('slug', $project)->firstOrFail();
        Gate::authorize('view', $project);
        $key = TranslationKey::where('project_id', $project->id)->where('_id', $key)->firstOrFail();
        $locale = $request->validate(['locale' => ['required', 'string', Rule::in($project->locales)]])['locale'];
        $base = $key->translation($project->base_locale)['value'] ?? null;

        if ($base === null || $locale === $project->base_locale) {
            return response()->json(['glossary' => [], 'memory' => []]);
        }

        $glossary = GlossaryTerm::foundIn($project->id, $base)->map(fn (GlossaryTerm $term) => [
            'term' => $term->term,
            'translation' => $term->translations[$locale] ?? null,
            'note' => $term->note,
        ]);

        // Exact matches only, in projects with the same base language. shortcut: no fuzzy matching yet.
        $projects = Project::where('team_id', $team->id)->where('base_locale', $project->base_locale)->get()->keyBy('id');
        $memory = TranslationKey::whereIn('project_id', $projects->keys()->all())
            ->where('_id', '!=', $key->id)
            ->where("translations.{$project->base_locale}.value", $base)
            ->where("translations.$locale.state", 'approved')
            ->limit(20)
            ->get()
            ->map(fn (TranslationKey $match) => [
                'value' => $match->translation($locale)['value'],
                'project' => $projects[$match->project_id]->name,
                'key' => $match->label(),
            ])
            ->unique('value')
            ->take(5)
            ->values();

        return response()->json(['glossary' => $glossary->values(), 'memory' => $memory]);
    }
}
