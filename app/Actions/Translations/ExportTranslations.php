<?php

namespace App\Actions\Translations;

use App\Models\Project;
use App\Models\TranslationKey;
use App\Support\TranslationChecks;
use App\Support\TranslationFile;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use ZipArchive;

class ExportTranslations
{
    /** Approved texts, and ones approved before their base text changed: never drafts or reviewed texts. */
    public const APPROVED = ['approved', 'outdated'];

    /**
     * One locale's texts by "namespace:key", sorted. By default only the project's export states are used
     * (Project::exportStates). With $fallback, a key without an exported text in $locale gets the text of its
     * fallback languages, then the base-language text (Project::resolveText).
     *
     * @param  list<string>|null  $states
     * @return array<string, string>
     */
    public function handle(Project $project, string $locale, ?array $states = null, ?string $namespace = null, bool $fallback = true): array
    {
        $states ??= $project->exportStates();
        $entries = [];

        $keys = TranslationKey::where('project_id', $project->id)
            ->when($namespace !== null, fn ($query) => $query->where('namespace', $namespace))
            ->orderBy('namespace')->orderBy('key')
            ->cursor();

        foreach ($keys as $key) {
            if ($text = $project->resolveText($key, $locale, $states, $fallback)) {
                $entries[$key->label()] = $text['value'];
            }
        }

        return $entries;
    }

    /**
     * One locale as the file a person downloads: the same entries, sources, name and length report for the single
     * download and for every entry of an archive.
     *
     * @return array{name: string, contents: string, violations: list<array{key: string, platform: string, limit: int, length: int}>}
     */
    public function file(Project $project, string $locale, string $format): array
    {
        $entries = $this->handle($project, $locale);
        $sources = in_array($format, TranslationFile::WITH_SOURCES, true) ? $this->handle($project, $project->base_locale) : [];

        return [
            'name' => TranslationFile::fileName("{$project->slug}-{$locale}", TranslationFile::FORMATS[$format]),
            'contents' => TranslationFile::render($entries, $format, $locale, $sources, $project->base_locale),
            'violations' => $this->lengthViolations($project, $entries, $format),
        ];
    }

    /**
     * One target language as Locally commits it to GitHub: approved texts only, without fallback texts, so an
     * unapproved or missing text never reaches the repository. Null when nothing in the language is approved.
     */
    public function approvedFile(Project $project, string $locale, string $format): ?string
    {
        $entries = $this->handle($project, $locale, self::APPROVED, fallback: false);

        if ($entries === []) {
            return null;
        }

        $sources = in_array($format, TranslationFile::WITH_SOURCES, true) ? $this->handle($project, $project->base_locale) : [];

        return TranslationFile::render($entries, $format, $locale, $sources, $project->base_locale);
    }

    /** Where archives are kept: a private disk the queue worker and the app both reach (filesystems.archives). */
    public static function archiveDisk(): Filesystem
    {
        return Storage::disk(config('filesystems.archives'));
    }

    public static function archivePath(Project $project, string $archiveId): string
    {
        return "archives/{$project->id}/{$archiveId}.zip";
    }

    /**
     * Every project language in one ZIP, each entry exactly what file() returns. The ZIP is built in a temporary
     * file and stored only once it is complete, so a failure on any language never publishes a partial archive.
     *
     * @return int how many texts exceed their platform's length limit, over every language
     */
    public function archive(Project $project, string $format, string $archiveId): int
    {
        $temp = (string) tempnam(sys_get_temp_dir(), 'locally-archive-');
        $zip = new ZipArchive;

        try {
            if ($zip->open($temp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('The archive could not be created.');
            }

            $violations = 0;

            foreach ($project->locales as $locale) {
                $file = $this->file($project, $locale, $format);
                $zip->addFromString($file['name'], $file['contents']);
                $violations += count($file['violations']);
            }

            if (! $zip->close()) {
                throw new RuntimeException('The archive could not be written.');
            }

            $stream = fopen($temp, 'rb');
            $stored = $stream !== false && self::archiveDisk()->put(self::archivePath($project, $archiveId), $stream, ['visibility' => 'private']);

            if (is_resource($stream)) {
                fclose($stream);
            }

            if (! $stored) {
                throw new RuntimeException('The archive could not be stored.');
            }

            return $violations;
        } finally {
            // An unclosed ZipArchive writes its file when freed, so free it before removing the temporary file.
            unset($zip);
            @unlink($temp);
        }
    }

    /**
     * Deletes archives older than their download link, which is valid for 24 hours.
     *
     * @return int how many were deleted
     */
    public static function pruneArchives(): int
    {
        $disk = self::archiveDisk();
        $expired = array_filter($disk->allFiles('archives'), fn (string $path) => $disk->lastModified($path) < now()->subDay()->getTimestamp());

        if ($expired !== []) {
            $disk->delete(array_values($expired));
        }

        return count($expired);
    }

    /**
     * Exported texts longer than the limit of the format's platform (TranslationFile::PLATFORMS). Reported, never
     * truncated: the export keeps every text as it is.
     *
     * @param  array<string, string>  $entries  what handle() returned
     * @return list<array{key: string, platform: string, limit: int, length: int}>
     */
    public function lengthViolations(Project $project, array $entries, string $format): array
    {
        $platform = TranslationFile::PLATFORMS[$format] ?? null;

        if ($platform === null || $entries === []) {
            return [];
        }

        $violations = [];
        $keys = TranslationKey::where('project_id', $project->id)
            ->where(fn ($query) => $query->whereNotNull('max_length')->orWhereNotNull('length_limits.'.$platform))
            ->orderBy('namespace')->orderBy('key')
            ->cursor();

        foreach ($keys as $key) {
            $value = $entries[$key->label()] ?? null;
            $limit = $key->lengthLimits()[$platform] ?? null;

            if (TranslationChecks::exceeds($value, $limit)) {
                $violations[] = ['key' => $key->label(), 'platform' => $platform, 'limit' => (int) $limit, 'length' => mb_strlen((string) $value)];
            }
        }

        return $violations;
    }

    /**
     * Response headers that report lengthViolations() to whoever downloads the file: the count, and the keys.
     *
     * @param  list<array{key: string, platform: string, limit: int, length: int}>  $violations
     * @return array<string, string>
     */
    public static function violationHeaders(array $violations): array
    {
        if ($violations === []) {
            return [];
        }

        // shortcut: only the first 50 keys fit in the header; the count is exact, and the editor lists every one.
        $keys = array_map(fn (array $violation) => $violation['key'], array_slice($violations, 0, 50));

        return [
            'X-Locally-Length-Violations' => (string) count($violations),
            'X-Locally-Length-Violation-Keys' => implode(', ', $keys),
        ];
    }
}
