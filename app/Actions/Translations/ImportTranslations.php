<?php

namespace App\Actions\Translations;

use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Exceptions\VersionConflict;
use App\Models\Import;
use App\Models\Project;
use App\Models\TranslationKey;
use App\Support\IcuMessage;
use App\Support\TranslationFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

class ImportTranslations
{
    /** Rejected rows kept on the import, so a broken file cannot grow the document without bound. */
    private const MAX_REJECTED_ROWS = 100;

    public function __construct(
        private AuditRecorder $audit,
        private CreateKey $createKey,
        private SaveTranslation $saveTranslation,
    ) {}

    /**
     * Run a queued import: read its file, apply it, and delete the file whatever the outcome
     * (data-model.md#imports). A file that cannot be read fails the import.
     */
    public function run(Import $import, Actor $actor): Import
    {
        $import->update(['status' => 'running']);

        try {
            $entries = TranslationFile::parse((string) Storage::disk('local')->get((string) $import->path), $import->format, $import->namespace);

            return $this->handle(Project::findOrFail($import->project_id), $import, $entries, $actor);
        } catch (InvalidArgumentException $exception) {
            return $this->fail($import, $exception->getMessage());
        } finally {
            Storage::disk('local')->delete((string) $import->path);
        }
    }

    /**
     * Mark an import that stopped before finishing. A completed import keeps its summary.
     */
    public function fail(Import $import, string $reason = 'The import stopped with an error.'): Import
    {
        if ($import->status !== 'completed') {
            $import->update(['status' => 'failed', 'error' => $reason, 'finished_at' => now()]);
        }

        return $import;
    }

    /**
     * Apply a parsed file to the import's locale. New keys are created; empty translations are filled; with
     * mode "overwrite", different texts replace the current ones. Each key is its own transaction with its own
     * audit events, so a rejected row or a concurrent edit loses only that row. The summary is written last,
     * with the import.completed event (audit.md#atomicity).
     *
     * @param  array<string, mixed>  $entries  text by "namespace:key"
     */
    public function handle(Project $project, Import $import, array $entries, Actor $actor): Import
    {
        $counts = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'rejected' => 0];
        $rejected = [];

        foreach ($entries as $label => $value) {
            try {
                $counts[$this->apply($project, $import, (string) $label, $value, $actor)]++;
            } catch (InvalidArgumentException|VersionConflict $exception) {
                $counts['rejected']++;

                if (count($rejected) < self::MAX_REJECTED_ROWS) {
                    $rejected[] = ['key' => (string) $label, 'reason' => $exception instanceof VersionConflict
                        ? 'Someone changed this key during the import.'
                        : $exception->getMessage()];
                }
            }
        }

        return DB::transaction(function () use ($project, $import, $counts, $rejected, $actor) {
            $import->update([
                'status' => 'completed',
                'counts' => $counts,
                'rejected_rows' => $rejected,
                'finished_at' => now(),
            ]);

            $this->audit->record(
                action: 'import.completed',
                actor: $actor,
                subject: ['type' => 'project', 'id' => $project->id, 'label' => $project->name, 'locale' => $import->locale],
                changes: AuditRecorder::diff([], [...$counts, 'file' => $import->file_name, 'mode' => $import->mode]),
                teamId: $project->team_id,
                projectId: $project->id,
            );

            return $import;
        });
    }

    /**
     * What importing these entries would do, without changing anything: counts and up to $limit rows that
     * would be created, updated, or rejected.
     *
     * @param  array<string, mixed>  $entries  text by "namespace:key"
     * @return array{counts: array{created: int, updated: int, skipped: int, rejected: int}, rows: list<array{key: string, change: string, before?: string|null, after?: string, reason?: string}>}
     */
    public function preview(Project $project, string $locale, string $mode, array $entries, int $limit = 200): array
    {
        // One read for the whole file: the current text of every key of the project in this language.
        $current = [];

        foreach (TranslationKey::where('project_id', $project->id)->get(['namespace', 'key', "translations.$locale"]) as $key) {
            $current[$key->label()] = $key->translation($locale)['value'] ?? null;
        }

        $counts = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'rejected' => 0];
        $rows = [];

        foreach ($entries as $label => $value) {
            $label = (string) $label;

            try {
                $exists = array_key_exists($label, $current);
                $change = $this->decide($mode, $label, $value, $exists, $current[$label] ?? null);
                $row = ['key' => $label, 'change' => $change, 'before' => $current[$label] ?? null, 'after' => $value];
            } catch (InvalidArgumentException $exception) {
                $change = 'rejected';
                $row = ['key' => $label, 'change' => $change, 'reason' => $exception->getMessage()];
            }

            $counts[$change]++;

            if ($change !== 'skipped' && count($rows) < $limit) {
                $rows[] = $row;
            }
        }

        return ['counts' => $counts, 'rows' => $rows];
    }

    /**
     * @return 'created'|'updated'|'skipped'
     *
     * @throws InvalidArgumentException|VersionConflict
     */
    private function apply(Project $project, Import $import, string $label, mixed $value, Actor $actor): string
    {
        [$namespace, $key] = explode(':', $label, 2) + [1 => ''];
        $locale = $import->locale;
        $existing = TranslationKey::where('project_id', $project->id)->where('namespace', $namespace)->where('key', $key)->first();
        $current = $existing?->translation($locale);
        $change = $this->decide($import->mode, $label, $value, $existing !== null, $current['value'] ?? null);

        if ($change === 'created') {
            $isBase = $locale === $project->base_locale;
            $this->createKey->handle($project, $namespace, $key, null, $isBase ? $value : null, $actor, $isBase ? [] : [$locale => $value]);
        } elseif ($change === 'updated') {
            $this->saveTranslation->handle($project, $existing, $locale, $value, $current['version'] ?? null, $actor);
        }

        return $change;
    }

    /**
     * The one rule for both the import and its preview.
     *
     * @return 'created'|'updated'|'skipped'
     *
     * @throws InvalidArgumentException when the row cannot be imported
     */
    private function decide(string $mode, string $label, mixed $value, bool $keyExists, ?string $currentValue): string
    {
        [$namespace, $key] = explode(':', $label, 2) + [1 => ''];

        if (! preg_match(TranslationKey::NAMESPACE_PATTERN, $namespace) || strlen($namespace) > 64
            || ! preg_match(TranslationKey::KEY_PATTERN, $key) || strlen($key) > 200) {
            throw new InvalidArgumentException('Keys use letters, numbers, dots, - and _, in a lowercase namespace.');
        }

        if (! is_string($value)) {
            throw new InvalidArgumentException('The value is not text.');
        }

        if ($value === '') {
            return 'skipped';
        }

        if (strlen($value) > 10000) {
            throw new InvalidArgumentException('The text is longer than 10,000 characters.');
        }

        if ($error = IcuMessage::error($value)) {
            throw new InvalidArgumentException($error);
        }

        if (! $keyExists) {
            return 'created';
        }

        if ($currentValue !== null && ($mode === 'add_missing' || $currentValue === $value)) {
            return 'skipped';
        }

        return 'updated';
    }
}
