<?php

namespace App\Actions\Translations;

use Anthropic\Beta\Messages\BetaTextBlock;
use Anthropic\Client;
use App\Models\Project;
use App\Support\IcuMessage;

/**
 * Ask Claude for target-language texts of one base text. Nothing is saved: the person reviews the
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
        TEXT;

    public static function enabled(): bool
    {
        return filled(config('services.anthropic.key'));
    }

    /**
     * @param  list<string>  $locales  target locales to fill
     * @return array<string, string> valid ICU text by locale; a locale is left out when the model gave nothing usable
     */
    public function handle(Project $project, string $baseValue, string $label, ?string $description, array $locales): array
    {
        $locales = array_values(array_intersect($locales, $project->locales));
        $locales = array_values(array_diff($locales, [$project->base_locale]));

        if ($locales === []) {
            return [];
        }

        $prompt = implode("\n", array_filter([
            "Key: $label",
            $description ? "Context for translators: $description" : null,
            "Source language: {$project->base_locale}",
            'Target languages: '.implode(', ', $locales),
            "Source text:\n$baseValue",
        ]));

        $decoded = json_decode($this->ask($prompt, $locales) ?? '', true);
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
     * One Messages API call with a JSON schema answer: an object with one string per locale.
     *
     * @param  list<string>  $locales
     * @return ?string the JSON text, or null when the model declined
     */
    protected function ask(string $prompt, array $locales): ?string
    {
        $client = new Client(apiKey: config('services.anthropic.key'));

        $message = $client->beta->messages->create(
            maxTokens: 4096,
            messages: [['role' => 'user', 'content' => $prompt]],
            model: config('services.anthropic.model'),
            system: self::SYSTEM,
            outputConfig: [
                'format' => [
                    'type' => 'json_schema',
                    'schema' => [
                        'type' => 'object',
                        'properties' => array_fill_keys($locales, ['type' => 'string']),
                        'required' => $locales,
                        'additionalProperties' => false,
                    ],
                ],
            ],
            // If the model declines for policy reasons, the API retries on its default fallback model.
            fallbacks: 'default',
            betas: ['server-side-fallback-2026-07-01'],
        );

        if ($message->stopReason === 'refusal') {
            return null;
        }

        foreach ($message->content as $block) {
            if ($block instanceof BetaTextBlock) {
                return $block->text;
            }
        }

        return null;
    }
}
