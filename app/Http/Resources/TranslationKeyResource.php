<?php

namespace App\Http\Resources;

use App\Models\TranslationKey;
use App\Support\IcuMessage;
use App\Support\TranslationChecks;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A key as the editor shows it: the base text and one target language side by side.
 *
 * @mixin TranslationKey
 */
class TranslationKeyResource extends JsonResource
{
    public function __construct(TranslationKey $resource, private string $baseLocale, private string $targetLocale)
    {
        parent::__construct($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $base = $this->translation($this->baseLocale);
        $target = $this->translation($this->targetLocale);
        $baseArguments = $this->variablesOf($base);
        $targetArguments = $this->variablesOf($target);
        $strictest = TranslationChecks::strictestLimit($this->lengthLimits());
        $own = (array) ($this->length_limits ?? []);

        return [
            'id' => $this->id,
            'namespace' => $this->namespace,
            'key' => $this->key,
            'description' => $this->description,
            'version' => $this->version,
            'max_length' => $this->max_length,
            // The key's own limit per platform (null uses max_length), and the strictest limit the editor warns against.
            'length_limits' => array_combine(TranslationKey::PLATFORMS, array_map(fn (string $platform) => isset($own[$platform]) ? (int) $own[$platform] : null, TranslationKey::PLATFORMS)),
            'length_limit' => $strictest,
            'tags' => $this->tags ?? [],
            'base' => $base ? $this->shape($base) : null,
            'target' => $target ? $this->shape($target) : null,
            'variables' => $baseArguments,
            // A translation may use a variable differently on purpose, so these are warnings, not errors.
            'missing_variables' => $target ? array_values(array_diff($baseArguments, $targetArguments)) : [],
            'unknown_variables' => $base ? array_values(array_diff($targetArguments, $baseArguments)) : [],
            'checks' => TranslationChecks::for($base['value'] ?? null, $target['value'] ?? null, $strictest['limit'] ?? null),
        ];
    }

    /**
     * @param  array{value: string, state: string, version: int}  $translation
     * @return array{value: string, state: string, version: int}
     */
    private function shape(array $translation): array
    {
        return ['value' => $translation['value'], 'state' => $translation['state'], 'version' => (int) $translation['version']];
    }

    /**
     * @param  array{value: string}|null  $translation
     * @return list<string>
     */
    private function variablesOf(?array $translation): array
    {
        // Text saved before validation existed may not parse; it then has no known variables.
        return $translation && IcuMessage::error($translation['value']) === null
            ? IcuMessage::arguments($translation['value'])
            : [];
    }
}
