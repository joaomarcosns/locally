<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\StatusResource;

class StatusController extends Controller
{
    /**
     * Get API status.
     *
     * Confirms the server is reachable and reports which API version it serves.
     * Needs no token, so CLIs and CI pipelines can check the connection before they authenticate.
     *
     * @unauthenticated
     */
    public function __invoke(): StatusResource
    {
        return new StatusResource([
            'name' => config('app.name'),
            'api_version' => 'v1',
        ]);
    }
}
