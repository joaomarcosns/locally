<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Translations\QueueImport;
use App\Http\Resources\Api\V1\ImportResource;
use App\Models\Import;
use App\Models\TranslationKey;
use App\Support\TranslationFile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class ImportController extends ApiController
{
    /**
     * Import a translation file.
     *
     * Scope: `translations:write`. Multipart upload. Runs in the background: poll the returned import until
     * `status` is `completed` or `failed`. `add_missing` never overwrites and is the safe choice for CI. With
     * `branch`, the file is compared with and written to that branch's keys and baselines only.
     */
    public function store(Request $request, string $project, QueueImport $queueImport): JsonResponse
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'max:5120'],
            'locale' => ['required', 'string'],
            'format' => ['required', Rule::in(array_keys(TranslationFile::FORMATS))],
            'mode' => ['nullable', Rule::in(Import::MODES)],
            'namespace' => ['nullable', 'string', 'max:64', 'regex:'.TranslationKey::NAMESPACE_PATTERN],
        ]);

        try {
            $import = $queueImport->handle(
                $this->project($request),
                $request->file('file'),
                $data['locale'],
                $data['format'],
                $data['mode'] ?? 'add_missing',
                $data['namespace'] ?? null,
                $this->actor($request),
                branch: $this->branch($request),
            );
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                str_contains($exception->getMessage(), 'locale') ? 'locale' : 'file' => $exception->getMessage(),
            ]);
        }

        // With the sync queue (tests, small installs) the import has already run.
        return (new ImportResource($import->fresh() ?? $import))->response()->setStatusCode(202);
    }

    /**
     * Get an import.
     *
     * Scope: `translations:write`.
     */
    public function show(Request $request, string $project, string $import): ImportResource
    {
        return new ImportResource(
            Import::where('project_id', $this->project($request)->id)->where('_id', $import)->firstOrFail(),
        );
    }
}
