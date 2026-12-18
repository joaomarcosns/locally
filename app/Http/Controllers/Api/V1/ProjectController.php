<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\Api\V1\ProjectResource;
use Illuminate\Http\Request;

class ProjectController extends ApiController
{
    /**
     * Get the project.
     *
     * Scope: `translations:read`.
     */
    public function show(Request $request, string $project): ProjectResource
    {
        return new ProjectResource($this->project($request));
    }
}
