<?php

namespace App\Http\Resources;

use App\Enums\AiProvider;
use App\Models\TeamAiProvider;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One provider card in the team settings: what can be configured, and what the team saved. Never the key.
 *
 * @property AiProvider $resource
 */
class AiProviderResource extends JsonResource
{
    public function __construct(AiProvider $provider, private ?TeamAiProvider $saved)
    {
        parent::__construct($provider);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'provider' => $this->resource->value,
            'label' => $this->resource->label(),
            'uses_key' => $this->resource->usesKey(),
            'default_model' => $this->resource->defaultModel(),
            'configured' => $this->saved !== null,
            'key_hint' => $this->saved?->keyHint(),
            'base_url' => $this->saved?->base_url,
            'model' => $this->saved?->model,
            'active' => $this->saved->active ?? false,
            'version' => $this->saved?->version,
        ];
    }
}
