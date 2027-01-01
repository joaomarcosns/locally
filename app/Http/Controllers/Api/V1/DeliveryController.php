<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Translations\ExportTranslations;
use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\Release;
use App\Models\ReleaseFile;
use App\Support\TranslationFile;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;

class DeliveryController extends Controller
{
    /**
     * Approved translations for one locale, by the project's public delivery key.
     *
     * No token: the key is meant to ship inside apps, and it only reads approved (and outdated, once approved)
     * texts. Where a language has none, it takes the approved text of its fallback languages (project settings),
     * then the base text. Cached for a minute; send `If-None-Match` to get `304`.
     * With `?release=name`, it serves that frozen version instead, which does not change when texts do.
     *
     * @unauthenticated
     */
    public function __invoke(Request $request, string $key, string $locale, ExportTranslations $export): Response
    {
        $project = Project::where('delivery_key', $key)->first();

        if ($project === null || ! in_array($locale, $project->locales, true)) {
            abort(404);
        }

        if ($request->query->has('release')) {
            $release = $request->query('release');

            // A mangled ?release[]= must not fall back to live texts: the app asked for a fixed version.
            abort_unless(is_string($release), 404);

            return $this->release($request, $project, $release, $locale);
        }

        // shortcut: time-based cache, so a newly approved text shows up within a minute; purge on approve if that is too slow.
        $body = Cache::remember("delivery:{$project->id}:{$locale}", 60, fn () => TranslationFile::render(
            $export->handle($project, $locale, ['approved', 'outdated']), 'json', $locale, [], $project->base_locale,
        ));

        return $this->respond($request, $body, 60);
    }

    private function release(Request $request, Project $project, string $name, string $locale): Response
    {
        $release = Release::where('project_id', $project->id)->where('name', $name)->first();
        $file = $release ? ReleaseFile::where('release_id', $release->id)->where('locale', $locale)->first() : null;

        // A language added after the release has no file in it.
        abort_if($file === null, 404);

        // Five minutes, not forever: a deleted version should stop being served soon, and its name can be reused.
        return $this->respond($request, $file->body, 300);
    }

    private function respond(Request $request, string $body, int $maxAge): Response
    {
        $etag = '"'.hash('xxh128', $body).'"';
        $headers = ['ETag' => $etag, 'Cache-Control' => "public, max-age=$maxAge", 'Access-Control-Allow-Origin' => '*'];

        // Proxies that compress the body send the ETag back as weak (W/"…"); the body is the same.
        if (in_array($etag, array_map(fn (string $tag) => preg_replace('#^W/#', '', $tag), $request->getETags()), true)) {
            return response('', 304, $headers);
        }

        return response($body, 200, ['Content-Type' => 'application/json; charset=utf-8', ...$headers]);
    }
}
