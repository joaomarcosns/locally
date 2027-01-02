<?php

namespace App\Http\Resources;

use App\Models\Project;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Project
 */
class ProjectResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'base_locale' => $this->base_locale,
            'locales' => $this->locales,
            'require_review' => $this->requiresReview(),
            // Object, not list, when empty: "pt-PT" => "pt-BR".
            'fallback_locales' => (object) $this->fallbackLocales(),
            'version' => $this->version,
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
