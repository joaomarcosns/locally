<?php

namespace App\Actions\Translations;

use App\Ai\AiClient;
use App\Enums\AiProvider;
use App\Models\GlossaryTerm;
use App\Models\Project;
use App\Models\TeamAiProvider;
use App\Models\TranslationKey;
use App\Support\IcuMessage;
use App\Support\TranslationMemory;
use Illuminate\Support\Collection;

/**
 * Ask the team's AI provider for target-language texts of one base text. Nothing is saved: the person reviews the
 * suggestions, and what they keep is saved as drafts for the review queue.
 */
class SuggestTranslations
{
    private const SYSTEM = <<<'TEXT'
        You translate user-interface text for a software product.
        Keep ICU MessageFormat syntax intact: leave {placeholders} untranslated, keep plural and select keywords
        (one, few, other, =0) as they are, and translate only the text inside the branches; adjust the plural
        branches to the target language's plural categories when they differ. Match the tone and roughly the
        length of the source, since it has to fit the same place in the interface.
        Answer with a JSON object that has one key per target language.
        TEXT;

    public function __construct(private AiClient $client) {}

    /**
     * The provider the team chose in its settings; otherwise Claude with the server-wide key, if there is one.
     */
    public static function providerFor(string $teamId): ?TeamAiProvider
    {
        $provider = TeamAiProvider::activeFor($teamId);

        if ($provider !== null && in_array($provider->provider, AiProvider::offered(), true)) {
            return $provider;
        }

        if (filled(config('services.anthropic.key'))) {
            return new TeamAiProvider([
                'provider' => AiProvider::Anthropic,
                'secret' => config('services.anthropic.key'),
                'model' => config('services.anthropic.model'),
            ]);
        }

        return null;
    }

    /**
     * @param  list<string>  $locales  target locales to fill
     * @return array<string, string> valid ICU text by locale; a locale is left out when the model gave nothing usable
     */
    public function handle(Project $project, string $baseValue, string $label, ?string $description, array $locales): array
    {
        $provider = self::providerFor($project->team_id);

        if ($provider === null) {
            return [];
        }

        $locales = array_values(array_intersect($locales, $project->locales));
        $locales = array_values(array_diff($locales, [$project->base_locale]));

        if ($locales === []) {
            return [];
        }

        $prompt = implode("\n", array_filter([
            $this->glossary($project, $baseValue, $locales),
            "Key: $label",
            $description ? "Context for translators: $description" : null,
            "Source language: {$project->base_locale}",
            'Target languages: '.implode(', ', $locales),
            TranslationMemory::prompt(TranslationMemory::projectsFor($project), $project->base_locale, $locales, $baseValue, null),
            "Source text:\n$baseValue",
        ]));

        $answer = $this->client->json($provider, self::SYSTEM, $prompt, $locales);
        $decoded = json_decode($answer ?? '', true);
        $suggestions = [];

        foreach ($locales as $locale) {
            $value = is_array($decoded) ? ($decoded[$locale] ?? null) : null;

            if (is_string($value) && trim($value) !== '' && IcuMessage::error($value) === null) {
                $suggestions[$locale] = $value;
            }
        }

        return $suggestions;
    }

    /**
     * The glossary terms found in the source, as instructions, or an empty string.
     *
     * @param  list<string>  $locales
     */
    private function glossary(Project $project, string $source, array $locales): string
    {
        $lines = GlossaryTerm::foundIn($project->id, $source)->map(function (GlossaryTerm $term) use ($locales) {
            $agreed = array_map(fn (string $locale) => "$locale: ".($term->translations[$locale] ?? 'keep "'.$term->term.'" as is'), $locales);

            return "- \"{$term->term}\" → ".implode('; ', $agreed).($term->note ? " ({$term->note})" : '');
        });

        return $lines->isEmpty() ? '' : "Use these agreed glossary translations:\n".$lines->implode("\n")."\n\n";
    }

    /**
     * One key's part of a batch prompt, with the team's closest approved translations of it. Also what the
     * "Translate missing" estimate measures, so the estimate grows with the memory the prompt really carries.
     *
     * @param  Collection<string, Project>  $memory  the projects memory is drawn from ({@see TranslationMemory::projectsFor()})
     */
    public function item(Project $project, string $locale, string $field, TranslationKey $key, Collection $memory): string
    {
        $source = $key->translation($project->base_locale)['value'] ?? '';

        return implode("\n", array_filter([
            "[$field] Key: {$key->label()}",
            $key->description ? "Context for translators: {$key->description}" : null,
            $key->max_length ? "At most {$key->max_length} characters." : null,
            TranslationMemory::prompt($memory, $project->base_locale, [$locale], $source, $key->id),
            'Source text:',
            $source,
        ]));
    }

    /**
     * Translate several keys into one language in a single request.
     *
     * @param  list<TranslationKey>  $keys  keys with a base text
     * @return array<string, string> valid ICU text by key id; a key is left out when the model gave nothing usable
     */
    public function batch(Project $project, string $locale, array $keys): array
    {
        $provider = self::providerFor($project->team_id);

        if ($provider === null || $keys === []) {
            return [];
        }

        $fields = [];
        $items = [];
        $memory = TranslationMemory::projectsFor($project);

        foreach ($keys as $i => $key) {
            $fields[] = $field = 'k'.($i + 1);
            $items[] = $this->item($project, $locale, $field, $key, $memory);
        }

        $sources = implode("\n", array_map(fn (TranslationKey $key) => $key->translation($project->base_locale)['value'] ?? '', $keys));
        $prompt = $this->glossary($project, $sources, [$locale])
            ."Source language: {$project->base_locale}\nTarget language: $locale\n"
            ."Translate each item below. Answer with a JSON object that has one key per item id (k1, k2, …).\n\n"
            .implode("\n\n", $items);
        $decoded = json_decode($this->client->json($provider, self::SYSTEM, $prompt, $fields) ?? '', true);
        $translations = [];

        foreach ($keys as $i => $key) {
            $value = is_array($decoded) ? ($decoded['k'.($i + 1)] ?? null) : null;

            if (is_string($value) && trim($value) !== '' && IcuMessage::error($value) === null) {
                $translations[$key->id] = $value;
            }
        }

        return $translations;
    }
}
