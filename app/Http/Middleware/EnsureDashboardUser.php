<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Only the admin and staff may call dashboard routes; customers never enter the dashboard (FR-AUTH-09).
 * Must run after auth:clerk.
 */
class EnsureDashboardUser
{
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

        return $next($request);
    }
}
