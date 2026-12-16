<?php

namespace App\Services;

use App\Enums\HealthStatus;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Checks everything the store needs to run, for the external monitor. Each check is isolated, so one failure
 * still reports the others. Critical means customers are affected now; warning means someone should look.
 */
class HealthChecker
{
    public const SCHEDULER_HEARTBEAT_KEY = 'health:scheduler';

    private const CLERK_RESULT_KEY = 'health:clerk';

    private const SLOW_DATABASE_MS = 500;

    private const SCHEDULER_LATE_SECONDS = 180;

    private const QUEUE_LATE_SECONDS = 300;

    private const DISK_WARNING_PERCENT = 85;

    private const DISK_CRITICAL_PERCENT = 95;

    private const MEMORY_WARNING_PERCENT = 90;

    private const CONNECTIONS_WARNING_PERCENT = 80;

    /**
     * @return array{status: HealthStatus, problems: list<string>, checks: array<string, array<string, mixed>>}
     */
    public function run(): array
    {
        $checks = ['database' => $this->check($this->database(...), HealthStatus::Critical)];
        $databaseIsDown = $checks['database']['status'] === HealthStatus::Critical;
        $cacheIsDown = $databaseIsDown && config('cache.stores.'.config('cache.default').'.driver') === 'database';

        $checks['cache'] = $cacheIsDown ? $this->unknown() : $this->check($this->cache(...), HealthStatus::Critical);
        $cacheIsDown = $checks['cache']['status'] !== HealthStatus::Ok;

        $checks['storage'] = $this->check($this->storage(...), HealthStatus::Critical);
        $checks['queue'] = $databaseIsDown ? $this->unknown() : $this->check($this->queue(...), HealthStatus::Warning);
        $checks['scheduler'] = $cacheIsDown ? $this->unknown() : $this->check($this->scheduler(...), HealthStatus::Warning);
        $checks['migrations'] = $databaseIsDown ? $this->unknown() : $this->check($this->migrations(...), HealthStatus::Warning);
        $checks['clerk'] = $cacheIsDown ? $this->unknown() : $this->check($this->clerk(...), HealthStatus::Warning);
        $checks['server'] = $this->check($this->server(...), HealthStatus::Warning);

        $statuses = array_column($checks, 'status');

        return [
            'status' => match (true) {
                in_array(HealthStatus::Critical, $statuses, true) => HealthStatus::Critical,
                in_array(HealthStatus::Warning, $statuses, true) => HealthStatus::Warning,
                default => HealthStatus::Ok,
            },
            'problems' => collect($checks)
                ->whereIn('status', [HealthStatus::Critical, HealthStatus::Warning])
                ->map(fn (array $check, string $name): string => "{$name}: {$check['message']}")
                ->values()
                ->all(),
            'checks' => $checks,
        ];
    }

    /**
     * Run one check; when it throws, only a generic message is returned because errors can contain hosts and users.
     *
     * @param  Closure(): array<string, mixed>  $check
     * @return array<string, mixed>
     */
    private function check(Closure $check, HealthStatus $onFailure): array
    {
        try {
            return $check();
        } catch (Throwable $exception) {
            return $this->result($onFailure, __('The check failed.'), ['error' => class_basename($exception)]);
        }
    }

    /**
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    private function result(HealthStatus $status, ?string $message = null, array $details = []): array
    {
        return ['status' => $status, 'message' => $message, ...$details];
    }

    /**
     * @return array<string, mixed>
     */
    private function unknown(): array
    {
        return $this->result(HealthStatus::Unknown, __('Could not be checked because the database or cache is down.'));
    }

    /**
     * @return array<string, mixed>
     */
    private function database(): array
    {
        $startedAt = microtime(true);
        DB::select('select 1');
        $details = ['latency_ms' => $this->millisecondsSince($startedAt)];
        $connectionsPercent = 0;

        if (DB::getDriverName() === 'mysql') {
            $status = collect(DB::select("show global status where Variable_name in ('Threads_connected', 'Uptime', 'Slow_queries')"))
                ->pluck('Value', 'Variable_name');
            $maxConnections = (int) DB::scalar('select @@max_connections');
            $connectionsPercent = $this->percent((int) $status['Threads_connected'], $maxConnections);

            $details += [
                'connections' => (int) $status['Threads_connected'],
                'max_connections' => $maxConnections,
                'slow_queries' => (int) $status['Slow_queries'],
                'uptime_seconds' => (int) $status['Uptime'],
            ];
        }

        return match (true) {
            $details['latency_ms'] > self::SLOW_DATABASE_MS => $this->result(HealthStatus::Warning, __('The database is slow to respond.'), $details),
            $connectionsPercent >= self::CONNECTIONS_WARNING_PERCENT => $this->result(HealthStatus::Warning, __('The database is close to its connection limit.'), $details),
            default => $this->result(HealthStatus::Ok, details: $details),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function cache(): array
    {
        $startedAt = microtime(true);
        $key = 'health:cache:'.Str::random(8);
        Cache::put($key, 'ok', 10);
        $works = Cache::pull($key) === 'ok';
        $details = ['latency_ms' => $this->millisecondsSince($startedAt)];

        return $works
            ? $this->result(HealthStatus::Ok, details: $details)
            : $this->result(HealthStatus::Critical, __('The cache does not keep values.'), $details);
    }

    /**
     * Product images and receipts need both disks writable, with room left on the server.
     *
     * @return array<string, mixed>
     */
    private function storage(): array
    {
        $total = disk_total_space(storage_path());
        $free = disk_free_space(storage_path());

        if ($total === false || $free === false) {
            throw new RuntimeException('Disk space is unavailable.');
        }

        $usedPercent = $this->percent($total - $free, $total);
        $details = ['used_percent' => $usedPercent, 'free_gb' => round($free / 1024 ** 3, 1)];

        foreach (['local', 'public'] as $disk) {
            $path = '.health-'.Str::random(8);

            if (! Storage::disk($disk)->put($path, 'ok') || ! Storage::disk($disk)->delete($path)) {
                return $this->result(HealthStatus::Critical, __('Files cannot be saved.'), $details);
            }
        }

        return match (true) {
            $usedPercent >= self::DISK_CRITICAL_PERCENT => $this->result(HealthStatus::Critical, __('The disk is almost full.'), $details),
            $usedPercent >= self::DISK_WARNING_PERCENT => $this->result(HealthStatus::Warning, __('The disk is filling up.'), $details),
            default => $this->result(HealthStatus::Ok, details: $details),
        };
    }

    /**
     * Jobs waiting too long mean the queue worker is stopped or overloaded.
     *
     * @return array<string, mixed>
     */
    private function queue(): array
    {
        $oldest = Queue::creationTimeOfOldestPendingJob();
        $waitSeconds = $oldest === null ? 0 : max(0, now()->getTimestamp() - (int) $oldest);
        $failed = DB::table(config('queue.failed.table'))->where('failed_at', '>=', now()->subDay())->count();
        $details = ['pending' => Queue::pendingSize(), 'oldest_wait_seconds' => $waitSeconds, 'failed_last_24h' => $failed];

        return match (true) {
            $waitSeconds > self::QUEUE_LATE_SECONDS => $this->result(HealthStatus::Warning, __('Jobs are waiting too long; the queue worker may be stopped.'), $details),
            $failed > 0 => $this->result(HealthStatus::Warning, __('Some jobs failed in the last 24 hours.'), $details),
            default => $this->result(HealthStatus::Ok, details: $details),
        };
    }

    /**
     * The scheduler stamps a heartbeat every minute (routes/console.php).
     *
     * @return array<string, mixed>
     */
    private function scheduler(): array
    {
        $lastRun = Cache::get(self::SCHEDULER_HEARTBEAT_KEY);
        $secondsAgo = $lastRun === null ? null : max(0, now()->getTimestamp() - (int) $lastRun);
        $details = ['last_run_seconds_ago' => $secondsAgo];

        return $secondsAgo === null || $secondsAgo > self::SCHEDULER_LATE_SECONDS
            ? $this->result(HealthStatus::Warning, __('Scheduled tasks are not running.'), $details)
            : $this->result(HealthStatus::Ok, details: $details);
    }

    /**
     * @return array<string, mixed>
     */
    private function migrations(): array
    {
        $migrator = app('migrator');
        $files = $migrator->getMigrationFiles([database_path('migrations'), ...$migrator->paths()]);
        $pending = count(array_diff(array_keys($files), $migrator->getRepository()->getRan()));

        return $pending > 0
            ? $this->result(HealthStatus::Warning, __('Database migrations have not been run.'), ['pending' => $pending])
            : $this->result(HealthStatus::Ok, details: ['pending' => 0]);
    }

    /**
     * New customers cannot sign in while Clerk is unreachable. The answer is kept for a minute, so frequent
     * polling does not slow this endpoint or burden Clerk.
     *
     * @return array<string, mixed>
     */
    private function clerk(): array
    {
        $answer = Cache::remember(self::CLERK_RESULT_KEY, 60, function (): array {
            $startedAt = microtime(true);

            try {
                $isUp = Http::timeout(5)->get(rtrim((string) config('services.clerk.frontend_api_url'), '/').'/.well-known/jwks.json')->successful();
            } catch (Throwable) {
                $isUp = false;
            }

            return ['is_up' => $isUp, 'latency_ms' => $this->millisecondsSince($startedAt)];
        });

        return $answer['is_up']
            ? $this->result(HealthStatus::Ok, details: ['latency_ms' => $answer['latency_ms']])
            : $this->result(HealthStatus::Warning, __('The sign-in service (Clerk) cannot be reached.'), ['latency_ms' => $answer['latency_ms']]);
    }

    /**
     * Load and memory are only readable on Linux; elsewhere they are null.
     *
     * @return array<string, mixed>
     */
    private function server(): array
    {
        $load = function_exists('sys_getloadavg') ? sys_getloadavg() : false;
        $memoryPercent = null;

        if (PHP_OS_FAMILY === 'Linux' && is_readable('/proc/meminfo')
            && preg_match('/MemTotal:\s+(\d+).*MemAvailable:\s+(\d+)/s', (string) file_get_contents('/proc/meminfo'), $matches)) {
            $memoryPercent = $this->percent($matches[1] - $matches[2], (int) $matches[1]);
        }

        $details = ['load_average' => $load === false ? null : array_map(fn (float $value): float => round($value, 2), $load), 'memory_used_percent' => $memoryPercent];

        return $memoryPercent !== null && $memoryPercent >= self::MEMORY_WARNING_PERCENT
            ? $this->result(HealthStatus::Warning, __('The server is low on memory.'), $details)
            : $this->result(HealthStatus::Ok, details: $details);
    }

    private function millisecondsSince(float $startedAt): int
    {
        return (int) round((microtime(true) - $startedAt) * 1000);
    }

    private function percent(int|float $part, int|float $whole): int
    {
        return $whole > 0 ? (int) round($part / $whole * 100) : 0;
    }
}
