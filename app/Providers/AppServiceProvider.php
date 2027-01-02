<?php

namespace App\Providers;

use App\Models\ApiToken;
use App\Support\ApiReference;
use Carbon\CarbonImmutable;
use Dedoc\Scramble\Scramble;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();

        // Per token, after AuthenticateApiToken has found it (docs/api/README.md#rate-limits).
        // Public and cached: a generous per-IP limit is enough to stop scraping for keys.
        RateLimiter::for('delivery', fn (Request $request) => Limit::perMinute(300)->by((string) $request->ip()));

        RateLimiter::for('api-token', function (Request $request) {
            $token = $request->attributes->get('api_token');

            return Limit::perMinute((int) config('services.api.rate_limit'))->by($token instanceof ApiToken ? $token->id : (string) $request->ip());
        });

        Scramble::configure()->withDocumentTransformers(ApiReference::class);
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
