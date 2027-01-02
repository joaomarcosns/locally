<?php

namespace App\Actions\Translations;

use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Exceptions\VersionConflict;
use App\Models\Import;
use App\Models\ImportBaseline;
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
     * mode "overwrite", different texts replace the current ones unless only Locally changed them since this file's
     * last import, and a text both sides changed takes the side chosen on the preview (data-model.md#import_baselines).
     * Each key is its own transaction with its own audit events, so a rejected row or a concurrent edit loses only
     * that row. The summary is written last, with the import.completed event (audit.md#atomicity).
     *
     * @param  array<string, mixed>  $entries  text by "namespace:key"
     */
    public function handle(Project $project, Import $import, array $entries, Actor $actor): Import
    {
        $counts = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'rejected' => 0];
        $rejected = [];
        $baselines = ImportBaseline::valuesFor($project->id, $import->file_name, $import->locale, $import->branch);
        $resolutions = array_column($import->resolutions ?? [], null, 'key');

        foreach ($entries as $label => $value) {
            try {
                $counts[$this->apply($project, $import, (string) $label, $value, $baselines[$label] ?? null, $resolutions[$label] ?? null, $actor)]++;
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
                subject: ['type' => 'project', 'id' => $project->id, 'label' => $project->name, 'locale' => $import->locale]
                    + ($import->branch !== null ? ['branch' => $import->branch] : []),
                changes: AuditRecorder::diff([], [...$counts, 'file' => $import->file_name, 'mode' => $import->mode]),
                teamId: $project->team_id,
                projectId: $project->id,
            );

            return $import;
        });
    }

    /**
     * What importing these entries would do, without changing anything: counts, every conflict, and up to $limit
     * other rows that would be created, updated, or rejected. A conflict row carries the base (the value this file
     * brought last time), the file's value, the current value, and the current version the choice is made against.
     *
     * @param  array<string, mixed>  $entries  text by "namespace:key"
     * @param  string  $source  the file's name, which keys its baselines
     * @param  string|null  $branch  the branch the file goes to; null is main
     * @return array{counts: array{created: int, updated: int, skipped: int, rejected: int, conflict: int}, rows: list<array{key: string, change: string, before?: string|null, after?: string, base?: string, version?: int, reason?: string}>}
     */
    public function preview(Project $project, string $locale, string $mode, array $entries, string $source, int $limit = 200, ?string $branch = null): array
    {
        // One read for the whole file: the current text of every key of the branch in this language.
        $current = [];

        foreach (TranslationKey::onBranch($branch)->where('project_id', $project->id)->get(['namespace', 'key', "translations.$locale"]) as $key) {
            $current[$key->label()] = $key->translation($locale);
        }

        $baselines = ImportBaseline::valuesFor($project->id, $source, $locale, $branch);
        $counts = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'rejected' => 0, 'conflict' => 0];
        $rows = [];

        foreach ($entries as $label => $value) {
            $label = (string) $label;
            $currentValue = $current[$label]['value'] ?? null;

            try {
                $change = $this->decide($mode, $label, $value, array_key_exists($label, $current), $currentValue, $baselines[$label] ?? null);
                $row = ['key' => $label, 'change' => $change, 'before' => $currentValue, 'after' => $value];

                if ($change === 'conflict') {
                    $row += ['base' => $baselines[$label], 'version' => $current[$label]['version']];
                }
            } catch (InvalidArgumentException $exception) {
                $change = 'rejected';
                $row = ['key' => $label, 'change' => $change, 'reason' => $exception->getMessage()];
            }

            $counts[$change]++;

            // Every conflict is listed: the import needs a choice for each.
            if ($change === 'conflict' || ($change !== 'skipped' && count($rows) < $limit)) {
                $rows[] = $row;
            }
        }

        return ['counts' => $counts, 'rows' => $rows];
    }

    /**
     * Apply one row, then move its baseline to the file's value once the row has been written. A row that throws
     * leaves the baseline where it was, so the next import still sees the same three values.
     *
     * @param  array{key: string, choice: 'file'|'current', version: int}|null  $resolution  the choice made on the preview
     * @return 'created'|'updated'|'skipped'
     *
     * @throws InvalidArgumentException|VersionConflict
     */
    private function apply(Project $project, Import $import, string $label, mixed $value, ?string $base, ?array $resolution, Actor $actor): string
    {
        [$namespace, $key] = explode(':', $label, 2) + [1 => ''];
        $locale = $import->locale;
        $existing = TranslationKey::onBranch($import->branch)->where('project_id', $project->id)->where('namespace', $namespace)->where('key', $key)->first();
        $current = $existing?->translation($locale);
        $change = $this->decide($import->mode, $label, $value, $existing !== null, $current['value'] ?? null, $base);
        $resolved = $change === 'conflict';

        if ($resolved) {
            if ($resolution === null) {
                throw new InvalidArgumentException('The file and Locally both changed this text. Preview the file and choose which text to keep.');
            }

            // The choice was made against the text shown on the preview; a newer text needs a new choice.
            if ($resolution['version'] !== ($current['version'] ?? null)) {
                throw new InvalidArgumentException('This text changed after the preview. Preview the file again.');
            }

            $change = $resolution['choice'] === 'file' ? 'updated' : 'skipped';
        }

        if ($change === 'created') {
            $isBase = $locale === $project->base_locale;
            $this->createKey->handle($project, $namespace, $key, null, $isBase ? $value : null, $actor, $isBase ? [] : [$locale => $value], branch: $import->branch);
        } elseif ($change === 'updated') {
            $this->saveTranslation->handle($project, $existing, $locale, $value, $current['version'] ?? null, $actor);
        }

        // Advance only when Locally now holds the file's text or a person chose to keep Locally's text over it.
        // A text kept by add_missing keeps its old baseline, so a later overwrite shows the conflict.
        if ($value !== '' && ($change !== 'skipped' || $resolved || ($current['value'] ?? null) === $value)) {
            ImportBaseline::advance($project->id, $import->file_name, $locale, $label, $value, $import->branch);
        }

        return $change;
    }

    /**
     * The one rule for both the import and its preview. $baseValue is what this file brought last time (null on
     * its first import); with it, "overwrite" is a three-way merge.
     *
     * @return 'created'|'updated'|'skipped'|'conflict'
     *
     * @throws InvalidArgumentException when the row cannot be imported
     */
    private function decide(string $mode, string $label, mixed $value, bool $keyExists, ?string $currentValue, ?string $baseValue): string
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

        if ($currentValue === null) {
            return 'updated';
        }

        if ($mode === 'add_missing' || $currentValue === $value) {
            return 'skipped';
        }

        // First import of this file, or only the file changed: the file's text replaces the current one.
        if ($baseValue === null || $currentValue === $baseValue) {
            return 'updated';
        }

        // Only Locally changed: keep its text. Otherwise both changed, and a person decides.
        return $value === $baseValue ? 'skipped' : 'conflict';
    }
}
