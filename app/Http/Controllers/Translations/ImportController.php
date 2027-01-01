<?php

namespace App\Http\Controllers\Translations;

use App\Actions\Translations\ExportTranslations;
use App\Actions\Translations\ImportTranslations;
use App\Actions\Translations\QueueImport;
use App\Audit\Actor;
use App\Exceptions\UnresolvedImportConflicts;
use App\Http\Controllers\Controller;
use App\Http\Requests\Translations\ImportRequest;
use App\Http\Resources\ImportResource;
use App\Http\Resources\ProjectResource;
use App\Models\Import;
use App\Models\Project;
use App\Models\Team;
use App\Support\TranslationFile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Import translation files into a project and download its translations as files.
 */
class ImportController extends Controller
{
    public function index(Request $request, string $currentTeam, string $project): Response
    {
        $project = $this->project($currentTeam, $project);
        Gate::authorize('view', $project);

        return Inertia::render('projects/import', [
            'project' => (new ProjectResource($project))->resolve(),
            'imports' => ImportResource::collection(
                Import::where('project_id', $project->id)->orderByDesc('created_at')->limit(10)->get(),
            )->resolve(),
            'formats' => array_keys(TranslationFile::FORMATS),
            'canImport' => $request->user()->can('update', $project),
        ]);
    }

    /**
     * What the file would change, before it is imported. Saves nothing.
     */
    public function preview(ImportRequest $request, string $currentTeam, string $project, ImportTranslations $importTranslations): JsonResponse
    {
        $project = $this->project($currentTeam, $project);
        Gate::authorize('update', $project);

        if (! in_array($request->validated('locale'), $project->locales, true)) {
            throw ValidationException::withMessages(['locale' => __('The locale is not one of the project languages.')]);
        }

        try {
            $entries = TranslationFile::parse((string) $request->file('file')->get(), $request->validated('format'), $request->validated('namespace'));
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['file' => __($exception->getMessage())]);
        }

        return response()->json($importTranslations->preview(
            $project, $request->validated('locale'), $request->validated('mode'), $entries, $request->file('file')->getClientOriginalName(),
        ));
    }

    public function store(ImportRequest $request, string $currentTeam, string $project, QueueImport $queueImport): RedirectResponse
    {
        $project = $this->project($currentTeam, $project);
        // Imports can create and replace many texts at once, so they are for owners and admins.
        Gate::authorize('update', $project);

        try {
            $queueImport->handle(
                $project,
                $request->file('file'),
                $request->validated('locale'),
                $request->validated('format'),
                $request->validated('mode'),
                $request->validated('namespace'),
                Actor::user($request->user()),
                $request->resolutions(),
            );
        } catch (UnresolvedImportConflicts $exception) {
            throw ValidationException::withMessages(['resolutions' => __($exception->getMessage())]);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['file' => __($exception->getMessage())]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Import started.')]);

        return back();
    }

    public function export(Request $request, string $currentTeam, string $project, string $locale, ExportTranslations $export): HttpResponse
    {
        $project = $this->project($currentTeam, $project);
        Gate::authorize('view', $project);
        abort_unless(in_array($locale, $project->locales, true), 404);

        $format = $request->validate(['format' => ['nullable', Rule::in(array_keys(TranslationFile::FORMATS))]])['format'] ?? 'json';
        $entries = $export->handle($project, $locale);
        $sources = in_array($format, TranslationFile::WITH_SOURCES, true) ? $export->handle($project, $project->base_locale) : [];
        $contents = TranslationFile::render($entries, $format, $locale, $sources, $project->base_locale);

        return response()->streamDownload(
            fn () => print ($contents),
            "{$project->slug}-{$locale}.".TranslationFile::FORMATS[$format],
            ['Content-Type' => 'text/plain; charset=utf-8', ...ExportTranslations::violationHeaders($export->lengthViolations($project, $entries, $format))],
        );
    }

    private function project(string $teamSlug, string $slug): Project
    {
        return Team::where('slug', $teamSlug)->firstOrFail()->projects()->where('slug', $slug)->firstOrFail();
    }
}
