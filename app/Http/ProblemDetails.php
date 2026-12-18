<?php

namespace App\Http;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * API errors in the Problem Details format (RFC 9457). See docs/api/README.md#errors.
 */
final class ProblemDetails
{
    private const TITLES = [
        400 => 'Bad request',
        401 => 'Unauthenticated',
        403 => 'Forbidden',
        404 => 'Not found',
        405 => 'Method not allowed',
        409 => 'Conflict',
        413 => 'Payload too large',
        422 => 'Validation failed',
        429 => 'Too many requests',
    ];

    /**
     * @param  array<string, mixed>  $extra
     * @param  array<string, string>  $headers
     */
    public static function response(int $status, ?string $detail = null, string $type = 'about:blank', array $extra = [], array $headers = [], ?string $title = null): JsonResponse
    {
        return new JsonResponse(array_filter([
            'type' => $type,
            'title' => $title ?? self::TITLES[$status] ?? Response::$statusTexts[$status] ?? 'Error',
            'status' => $status,
            'detail' => $detail,
            ...$extra,
        ], fn ($value) => $value !== null), $status, ['Content-Type' => 'application/problem+json', ...$headers]);
    }

    /** The response for an exception thrown while serving the API, or null to use the default (5xx). */
    public static function fromException(Throwable $exception): ?JsonResponse
    {
        return match (true) {
            $exception instanceof ValidationException => self::response(422, $exception->getMessage(), extra: ['errors' => $exception->errors()]),
            $exception instanceof AuthenticationException => self::response(401, $exception->getMessage()),
            $exception instanceof AuthorizationException => self::response(403, $exception->getMessage()),
            $exception instanceof ModelNotFoundException => self::response(404, 'Not found.'),
            $exception instanceof HttpExceptionInterface => self::response(
                $exception->getStatusCode(),
                $exception->getMessage() ?: null,
                headers: $exception->getHeaders(),
            ),
            default => null,
        };
    }
}
