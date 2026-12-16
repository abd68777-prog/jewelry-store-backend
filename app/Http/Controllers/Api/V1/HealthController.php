<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\HealthStatus;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Services\HealthChecker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * System status for the monitoring bot: 503 when something critical is down, otherwise 200. It describes the
 * server, so it needs the HEALTH_TOKEN as a bearer token; without one configured it stays closed.
 */
class HealthController extends Controller
{
    public function __invoke(Request $request, HealthChecker $checker): JsonResponse
    {
        $token = (string) config('services.health.token');

        if ($token === '' || ! hash_equals($token, (string) $request->bearerToken())) {
            throw new ApiException('unauthenticated', __('errors.unauthenticated'), 401);
        }

        $startedAt = microtime(true);
        $report = $checker->run();

        return response()->json([
            'status' => $report['status'],
            'problems' => $report['problems'],
            'checked_at' => now()->toIso8601String(),
            'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            'app' => [
                'name' => config('app.name'),
                'environment' => app()->environment(),
                'php' => PHP_VERSION,
                'laravel' => app()->version(),
            ],
            'checks' => $report['checks'],
        ], $report['status'] === HealthStatus::Critical ? 503 : 200)->header('Cache-Control', 'no-store');
    }
}
