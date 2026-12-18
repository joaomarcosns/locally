<?php

namespace App\Http\Resources;

use App\Models\Import;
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
            'file_name' => $this->file_name,
            'locale' => $this->locale,
            'format' => $this->format,
            'mode' => $this->mode,
            'namespace' => $this->namespace,
            'status' => $this->status,
            'counts' => $this->counts,
            'rejected_rows' => array_map(fn (array $row) => ['key' => $row['key'], 'reason' => __($row['reason'])], $this->rejected_rows ?? []),
            'error' => $this->error !== null ? __($this->error) : null,
            'actor' => $this->actor['display'] ?? null,
            'created_at' => $this->created_at?->toIso8601String(),
            'finished_at' => $this->finished_at?->toIso8601String(),
        ];
    }
}
