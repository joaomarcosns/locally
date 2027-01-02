<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property-read array{name: string, api_version: string} $resource
 */
class StatusResource extends JsonResource
{
    /**
     * @return array{name: string, api_version: string}
     */
    public function toArray(Request $request): array
    {
        return [
            /**
             * Name of this Locally installation.
             *
             * @example Locally
             */
            'name' => $this->resource['name'],
            /**
             * Major API version served under this base URL.
             *
             * @example v1
             */
            'api_version' => $this->resource['api_version'],
        ];
    }
}
