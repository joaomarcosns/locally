<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Picks the interface language from the browser's Accept-Language header.
 */
class SetLocale
{
    /**
     * Locales with translations in lang/. The first one is the default.
     */
    public const SUPPORTED = ['en', 'pt_BR'];

    public function handle(Request $request, Closure $next): Response
    {
        app()->setLocale($request->getPreferredLanguage(self::SUPPORTED) ?? self::SUPPORTED[0]);

        return $next($request);
    }
}
