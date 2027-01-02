<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Screenshots\AddKeyScreenshot;
use App\Http\Resources\Api\V1\KeyScreenshotResource;
use App\Models\ApiToken;
use App\Models\KeyScreenshot;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class KeyScreenshotController extends ApiController
{
    /**
     * Attach a screenshot to a key.
     *
     * Scope: `screenshots:write`. Multipart upload with `screenshot` (PNG, JPEG or WebP, up to 5 MB) and an optional
     * `branch`. The screenshot joins the key's side panel like one added in the web app. The JS SDK's development
     * collector uses this endpoint.
     */
    public function store(Request $request, string $project, string $key, AddKeyScreenshot $addKeyScreenshot): JsonResponse
    {
        $project = $this->project($request);
        $key = $this->key($project, $key, $this->branch($request));
        $request->validate(KeyScreenshot::rules());

        /** @var ApiToken $token */
        $token = $request->attributes->get('api_token');

        try {
            $screenshot = $addKeyScreenshot->handle($project, $key, $request->file('screenshot'), $token->created_by, $this->actor($request));
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['screenshot' => __('A key can have at most :count screenshots.', ['count' => KeyScreenshot::MAX_PER_KEY])]);
        }

        return (new KeyScreenshotResource($screenshot))->response()->setStatusCode(201);
    }
}
