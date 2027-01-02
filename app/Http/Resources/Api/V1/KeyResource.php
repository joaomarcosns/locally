<?php

namespace App\Http\Resources\Api\V1;

use App\Models\TranslationKey;
use DateTimeInterface;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;
use MongoDB\BSON\UTCDateTime;

/**
 * @mixin TranslationKey
 */
class KeyResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->label(),
            'namespace' => $this->namespace,
            'key' => $this->key,
            'branch' => $this->branch ?? TranslationKey::MAIN_BRANCH,
            'description' => $this->description,
            'max_length' => $this->max_length,
            'length_limits' => (object) TranslationKey::normalizeLengthLimits((array) ($this->length_limits ?? [])),
            'tags' => $this->tags ?? [],
            'version' => $this->version,
            'translations' => (object) array_map(fn (array $translation) => [
                'value' => $translation['value'],
                'state' => $translation['state'],
                'version' => $translation['version'],
                'updated_at' => self::time($translation['updated_at'] ?? null),
            ], (array) $this->translations),
            'updated_at' => $this->updated_at?->toIso8601ZuluString(),
        ];
    }

    /** Embedded times come back from MongoDB as BSON dates, not Carbon. */
    private static function time(mixed $value): ?string
    {
        $value = $value instanceof UTCDateTime ? $value->toDateTime() : $value;

        return $value instanceof DateTimeInterface ? Carbon::instance($value)->toIso8601ZuluString() : null;
    }
}
