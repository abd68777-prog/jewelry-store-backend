<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Picks the response language from Accept-Language (FR-L10N-01, FR-L10N-03): ar or en, Arabic by default.
 */
class SetRequestLocale
{
    /**
     * @var list<string>
     */
    public const SUPPORTED_LOCALES = ['ar', 'en'];

    public const DEFAULT_LOCALE = 'ar';

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $locale = $request->getPreferredLanguage(self::SUPPORTED_LOCALES);

        app()->setLocale($request->headers->has('Accept-Language') && $locale !== null ? $locale : self::DEFAULT_LOCALE);

        $response = $next($request);
        $response->headers->set('Content-Language', app()->getLocale());

        return $response;
    }
}
