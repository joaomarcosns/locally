<?php

namespace App\Actions\Translations;

use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Exceptions\UnresolvedMergeConflicts;
use App\Exceptions\VersionConflict;
use App\Models\Project;
use App\Models\TranslationKey;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Publish a branch's keys and texts into main (data-model.md#branch-merge). Each text is compared three ways: the
 * branch text, main's current text, and the main version the branch key started from (`base_versions`). A text
 * main did not change since then is replaced; one main changed too is a conflict someone has to resolve.
 */
class MergeBranch
{
    public function __construct(
        private AuditRecorder $audit,
        private CreateKey $createKey,
        private SaveTranslation $saveTranslation,
    ) {}

    /**
     * What merging the branch would do, key by key. Saves nothing.
     *
     * @return array{branch: string, counts: array{created: int, updated: int, unchanged: int, conflict: int}, keys: list<array{key: string, change: string, translations: list<array{locale: string, change: string, branch: string, main: string|null, version: int|null}>}>}
     *
     * @throws InvalidArgumentException when the branch is main
     */
    public function preview(Project $project, string $branch): array
    {
        $branch = self::branch($branch);
        $rows = array_values($this->plan($project, $branch)->map(fn (array $plan) => $plan['row'])->all());
        $changes = array_count_values(array_column($rows, 'change'));
        $counts = [
            'created' => $changes['created'] ?? 0,
            'updated' => $changes['updated'] ?? 0,
            'unchanged' => $changes['unchanged'] ?? 0,
            'conflict' => $changes['conflict'] ?? 0,
        ];

        return ['branch' => $branch, 'counts' => $counts, 'keys' => $rows];
    }

    /**
     * Merge the selected keys (all when null) of a branch into main. Every conflict of a selected key needs a choice
     * made against main's current version; otherwise nothing is merged. Each key is published on its own: its main
     * texts are saved version-checked, then the branch key is removed with a `key.merged` event. A key whose main
     * text changed during the merge stays on the branch and is reported; running the merge again finishes it.
     *
     * @param  list<string>|null  $keys  "namespace:key" labels
     * @param  list<array{key: string, locale: string, choice: 'branch'|'main', version: int|null}>  $choices
     * @return array{merged: list<string>, conflicts: list<string>}
     *
     * @throws InvalidArgumentException when the branch is main or a selected key is not on it
     * @throws UnresolvedMergeConflicts when a conflict has no current choice
     */
    public function handle(Project $project, string $branch, ?array $keys, array $choices, Actor $actor): array
    {
        $branch = self::branch($branch);
        $plans = $this->plan($project, $branch);

        if ($keys !== null) {
            if ($missing = array_diff($keys, $plans->keys()->all())) {
                throw new InvalidArgumentException('These keys are not on the branch: '.implode(', ', $missing).'.');
            }

            $plans = $plans->only($keys);
        }

        $chosen = [];

        foreach ($choices as $choice) {
            $chosen[$choice['key'].'|'.$choice['locale']] = $choice;
        }

        $unresolved = [];

        foreach ($plans as $label => $plan) {
            foreach ($plan['row']['translations'] as $translation) {
                $choice = $chosen[$label.'|'.$translation['locale']] ?? null;

                // A choice made against an older main text no longer says what to do with the current one.
                if ($translation['change'] === 'conflict' && ($choice === null || (isset($choice['version']) ? (int) $choice['version'] : null) !== $translation['version'])) {
                    $unresolved[] = ['key' => $label, ...$translation];
                }
            }
        }

        if ($unresolved !== []) {
            throw new UnresolvedMergeConflicts($unresolved);
        }

        $merged = [];
        $conflicts = [];

        foreach ($plans as $label => $plan) {
            try {
                $this->publish($project, $branch, $plan, $chosen, $actor);
                $merged[] = $label;
            } catch (VersionConflict|InvalidArgumentException) {
                // Main changed between the check and the write: the key stays on the branch for another preview.
                $conflicts[] = $label;
            }
        }

        return ['merged' => $merged, 'conflicts' => $conflicts];
    }

    /**
     * Every key of the branch, by label, with its main counterpart and what merging it would do.
     *
     * @return Collection<string, array{branch: TranslationKey, main: TranslationKey|null, row: array{key: string, change: string, translations: list<array{locale: string, change: string, branch: string, main: string|null, version: int|null}>}}>
     */
    private function plan(Project $project, string $branch): Collection
    {
        $branchKeys = TranslationKey::onBranch($branch)->where('project_id', $project->id)->orderBy('namespace')->orderBy('key')->get();
        $mainKeys = TranslationKey::where('project_id', $project->id)->whereIn('key', $branchKeys->pluck('key')->unique()->values()->all())->get()
            ->keyBy(fn (TranslationKey $key) => $key->label());

        return $branchKeys->mapWithKeys(function (TranslationKey $key) use ($project, $mainKeys) {
            $main = $mainKeys->get($key->label());
            $base = (array) ($key->base_versions ?? []);
            $translations = [];

            foreach ($project->locales as $locale) {
                $text = $key->translation($locale);

                if ($text === null) {
                    continue;
                }

                $current = $main?->translation($locale);
                $change = match (true) {
                    $current === null => 'added',
                    $current['value'] === $text['value'] => 'unchanged',
                    isset($base[$locale]) && (int) $base[$locale] === (int) $current['version'] => 'updated',
                    default => 'conflict',
                };
                $translations[] = [
                    'locale' => $locale,
                    'change' => $change,
                    'branch' => $text['value'],
                    'main' => $current['value'] ?? null,
                    'version' => isset($current['version']) ? (int) $current['version'] : null,
                ];
            }

            $changes = array_column($translations, 'change');
            $change = match (true) {
                $main === null => 'created',
                in_array('conflict', $changes, true) => 'conflict',
                array_intersect(['added', 'updated'], $changes) !== [] => 'updated',
                default => 'unchanged',
            };

            return [$key->label() => ['branch' => $key, 'main' => $main, 'row' => ['key' => $key->label(), 'change' => $change, 'translations' => $translations]]];
        });
    }

    /**
     * Write one key's texts to main, then remove it from the branch. Safe to repeat after an interruption: texts
     * already on main are unchanged the next time, so only the removal is left.
     *
     * @param  array{branch: TranslationKey, main: TranslationKey|null, row: array{key: string, change: string, translations: list<array{locale: string, change: string, branch: string, main: string|null, version: int|null}>}}  $plan
     * @param  array<string, array{key: string, locale: string, choice: 'branch'|'main', version: int|null}>  $chosen
     */
    private function publish(Project $project, string $branch, array $plan, array $chosen, Actor $actor): void
    {
        $branchKey = $plan['branch'];
        $main = $plan['main'];
        $label = $plan['row']['key'];
        $written = [];
        $kept = [];

        if ($main === null) {
            $texts = array_column($plan['row']['translations'], 'branch', 'locale');
            $main = $this->createKey->handle(
                $project,
                $branchKey->namespace,
                $branchKey->key,
                $branchKey->description,
                $texts[$project->base_locale] ?? null,
                $actor,
                array_diff_key($texts, [$project->base_locale => true]),
                $branchKey->max_length,
                $branchKey->tags ?? [],
            );
            $written = array_keys($texts);
        } else {
            // Base language last: saving it marks approved translations outdated, which changes their versions.
            $translations = collect($plan['row']['translations'])->sortBy(fn (array $translation) => $translation['locale'] === $project->base_locale ? 1 : 0);

            foreach ($translations as $translation) {
                $locale = $translation['locale'];
                $keepMain = $translation['change'] === 'conflict' && $chosen[$label.'|'.$locale]['choice'] === 'main';

                if ($keepMain) {
                    $kept[] = $locale;
                } elseif ($translation['change'] !== 'unchanged') {
                    $main = $this->saveTranslation->handle($project, $main, $locale, $translation['branch'], $translation['version'], $actor);
                    $written[] = $locale;
                }
            }
        }

        DB::transaction(function () use ($project, $branch, $branchKey, $main, $written, $kept, $actor) {
            $this->audit->record(
                action: 'key.merged',
                actor: $actor,
                subject: ['type' => 'translation_key', 'id' => $main->id, 'label' => $main->label()],
                changes: AuditRecorder::diff([], array_filter(['branch' => $branch, 'merged' => $written, 'kept' => $kept], fn ($value) => $value !== [])),
                teamId: $project->team_id,
                projectId: $project->id,
                subjectVersion: $main->version,
            );

            $branchKey->delete();
        });
    }

    /** @throws InvalidArgumentException when the name is main: main is where branches go, not a branch */
    private static function branch(string $branch): string
    {
        return TranslationKey::branchName($branch) ?? throw new InvalidArgumentException('Main cannot be merged or deleted; name a branch.');
    }
}
