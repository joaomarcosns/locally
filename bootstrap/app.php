<?php

use App\Http\Controllers\HealthController;
use App\Http\Middleware\AuthenticateApiToken;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\SetTeamUrlDefaults;
use App\Http\ProblemDetails;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Sentry\Laravel\Integration;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // No middleware group: no session or cookies for a probe that runs every few seconds.
        then: fn () => Route::get('/health', HealthController::class)->middleware('throttle:60,1')->name('health'),
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias(['api.token' => AuthenticateApiToken::class]);

        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        $middleware->web(append: [
            SetLocale::class,
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
            SetTeamUrlDefaults::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Reports to Sentry only when SENTRY_LARAVEL_DSN is set; otherwise does nothing.
        Integration::handles($exceptions);

        // A Slack incoming webhook address is a credential: keep it out of the session after a failed validation.
        $exceptions->dontFlash(['slack_url']);

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->render(fn (Throwable $exception, Request $request) => $request->is('api/*')
            ? ProblemDetails::fromException($exception)
            : null);
    })->create();
