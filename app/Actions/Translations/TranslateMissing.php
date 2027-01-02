<?php

namespace App\Actions\Translations;

use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Exceptions\VersionConflict;
use App\Models\Project;
use App\Models\TranslationKey;
use App\Support\TranslationMemory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use InvalidArgumentException;

/**
 * Fill every missing translation of one language with AI drafts. Drafts still go through review.
 */
class TranslateMissing
{
    /** Keys per AI request: enough to cut per-request overhead, small enough that one bad answer costs little. */
    public const CHUNK = 20;

    /** shortcut: one run translates at most this many keys; run again for the rest. Raise it if teams ask. */
    public const MAX_KEYS = 2000;

    public function __construct(
        private SuggestTranslations $suggest,
        private SaveTranslation $saveTranslation,
        private AuditRecorder $audit,
    ) {}

    /**
     * What a run would send, before anyone pays for it. Tokens are a rough guess (4 characters a token of each key's
     * prompt part, translation memory included, plus the instructions on each request); the price depends on the
     * team's provider and model.
     *
     * @return array{keys: int, requests: int, input_tokens: int, output_tokens: int}
     */
    public function estimate(Project $project, string $locale): array
    {
        $keys = 0;
        $sourceChars = 0;
        $promptChars = 0;
        $memory = TranslationMemory::projectsFor($project);

        foreach ($this->missing($project, $locale) as $key) {
            $keys++;
            $sourceChars += mb_strlen($key->translation($project->base_locale)['value'] ?? '');
            // The same text the batch prompt sends for this key; the item id stands in for its k1…k20.
            $promptChars += mb_strlen($this->suggest->item($project, $locale, 'k'.(($keys - 1) % self::CHUNK + 1), $key, $memory)) + 2;
        }

        $requests = (int) ceil($keys / self::CHUNK);

        return [
            'keys' => $keys,
            'requests' => $requests,
            'input_tokens' => (int) ceil($promptChars / 4) + $requests * 250,
            'output_tokens' => (int) ceil($sourceChars * 1.2 / 4) + $keys * 8,
        ];
    }

    /**
     * @return array{translated: int, failed: int}
     *
     * @throws InvalidArgumentException when the locale is the base language or not a project language
     */
    public function handle(Project $project, string $locale, Actor $actor): array
    {
        if ($locale === $project->base_locale || ! in_array($locale, $project->locales, true)) {
            throw new InvalidArgumentException('Choose one of the project languages other than the base language.');
        }

        $counts = ['translated' => 0, 'failed' => 0];

        foreach ($this->missing($project, $locale)->chunk(self::CHUNK) as $chunk) {
            $keys = array_values($chunk->all());
            $translations = $this->suggest->batch($project, $locale, $keys);

            foreach ($keys as $key) {
                if (! isset($translations[$key->id])) {
                    $counts['failed']++;

                    continue;
                }

                try {
                    // null: only if the text is still missing, so a translation typed meanwhile is never replaced.
                    $this->saveTranslation->handle($project, $key, $locale, $translations[$key->id], null, $actor);
                    $counts['translated']++;
                } catch (VersionConflict) {
                    $counts['failed']++;
                }
            }
        }

        DB::transaction(fn () => $this->audit->record(
            action: 'translation.ai_batch_completed',
            actor: $actor,
            subject: ['type' => 'project', 'id' => $project->id, 'label' => $project->name, 'locale' => $locale],
            changes: AuditRecorder::diff([], $counts),
            teamId: $project->team_id,
            projectId: $project->id,
        ));

        return $counts;
    }

    /**
     * @return LazyCollection<int, TranslationKey>
     */
    private function missing(Project $project, string $locale): LazyCollection
    {
        return TranslationKey::where('project_id', $project->id)
            ->whereNotNull("translations.{$project->base_locale}.value")
            ->whereNull("translations.$locale")
            ->orderBy('namespace')->orderBy('key')
            ->limit(self::MAX_KEYS)
            ->cursor();
    }
}
