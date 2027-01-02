<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Translations\ExportTranslations;
use App\Support\TranslationFile;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class ExportController extends ApiController
{
    private const CONTENT_TYPES = [
        'json' => 'application/json',
        'json-flat' => 'application/json',
        'android-xml' => 'application/xml',
        'apple-strings' => 'text/plain',
        'xliff' => 'application/xliff+xml',
        'arb' => 'application/json',
        'po' => 'text/x-gettext-translation',
    ];

    /**
     * Export translations for one locale.
     *
     * Scope: `translations:read`. The endpoint apps and build steps call. By default it returns approved and
     * outdated texts (plus drafts when the project does not require review), with the base text where a
     * translation is missing. Send the `ETag` back as `If-None-Match` to get `304` when nothing changed.
     * Texts longer than the format's platform limit are exported unchanged and reported in the
     * `X-Locally-Length-Violations` (count) and `X-Locally-Length-Violation-Keys` headers.
     */
    public function __invoke(Request $request, string $project, string $locale, ExportTranslations $export): Response
    {
        $project = $this->project($request);

        if (! in_array($locale, $project->locales, true)) {
            throw new NotFoundHttpException("The project has no {$locale} language.");
        }

        $query = $request->validate([
            'format' => ['nullable', Rule::in(array_keys(TranslationFile::FORMATS))],
            'states' => ['nullable', 'string', 'regex:/^(draft|reviewed|approved|outdated)(,(draft|reviewed|approved|outdated))*$/'],
            'namespace' => ['nullable', 'string', 'max:64'],
            'fallback' => ['nullable', Rule::in(['true', 'false', '1', '0'])],
        ]);
        $format = $query['format'] ?? 'json';
        $states = isset($query['states']) ? array_values(array_unique(explode(',', $query['states']))) : null;
        $fallback = ! in_array($query['fallback'] ?? 'true', ['false', '0'], true);

        $entries = $export->handle($project, $locale, $states, $query['namespace'] ?? null, $fallback);
        $sources = in_array($format, TranslationFile::WITH_SOURCES, true) ? $export->handle($project, $project->base_locale, null, $query['namespace'] ?? null) : [];
        $body = TranslationFile::render($entries, $format, $locale, $sources, $project->base_locale);
        $etag = '"'.hash('xxh128', $body).'"';

        if (in_array($etag, $request->getETags(), true)) {
            return response('', 304, ['ETag' => $etag]);
        }

        return response($body, 200, [
            'Content-Type' => self::CONTENT_TYPES[$format].'; charset=utf-8',
            'ETag' => $etag,
            ...ExportTranslations::violationHeaders($export->lengthViolations($project, $entries, $format)),
        ]);
    }
}
