<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Services\Clerk\ClerkAuthenticator;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Only the admin and staff may call dashboard routes; customers never enter the dashboard (FR-AUTH-09).
 * A dashboard session ends after two hours without activity (SRS 5.1). Must run after auth:clerk.
 */
class EnsureDashboardUser
{
    /**
     * How long an idle session is remembered, so it stays ended; longer than Clerk's 7-day session lifetime.
     */
    private const SESSION_MEMORY_DAYS = 30;

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user?->isDashboardUser() || ! $user->isActive()) {
            throw new ApiException('forbidden', __('errors.forbidden'), 403);
        }

        /** @var array<string, mixed>|null $claims */
        $claims = $request->attributes->get(ClerkAuthenticator::CLAIMS_ATTRIBUTE);

        if ($claims !== null) {
            $this->assertSessionIsActive($claims);
        }

        return $next($request);
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function assertSessionIsActive(array $claims): void
    {
        $key = 'dashboard-session:'.($claims['sid'] ?? $claims['sub']);
        $lastActivity = Cache::get($key);

        if ($lastActivity !== null && now()->timestamp - $lastActivity > config('services.clerk.dashboard_idle_minutes') * 60) {
            throw new ApiException('session_expired', __('Your session ended after a period of inactivity. Please sign in again.'), 401);
        }

        Cache::put($key, now()->timestamp, now()->addDays(self::SESSION_MEMORY_DAYS));
    }
}
