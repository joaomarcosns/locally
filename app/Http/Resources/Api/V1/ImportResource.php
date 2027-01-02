<?php

namespace App\Http\Resources\Api\V1;

use App\Models\Import;
use App\Models\TranslationKey;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Import
 */
class ImportResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'locale' => $this->locale,
            'format' => $this->format,
            'mode' => $this->mode,
            'namespace' => $this->namespace,
            'branch' => $this->branch ?? TranslationKey::MAIN_BRANCH,
            'counts' => $this->counts,
            'rejected_rows' => $this->rejected_rows ?? [],
            'error' => $this->error,
            'created_at' => $this->created_at?->toIso8601ZuluString(),
            'finished_at' => $this->finished_at?->toIso8601ZuluString(),
        ];
    }
}
