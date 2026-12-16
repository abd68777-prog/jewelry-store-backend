<?php

namespace Tests\Feature;

use App\Services\HealthChecker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class HealthApiTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'monitor-token';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.health.token' => self::TOKEN, 'services.clerk.frontend_api_url' => 'https://clerk.jewelry.test']);
        Storage::fake('local');
        Storage::fake('public');
        Cache::forever(HealthChecker::SCHEDULER_HEARTBEAT_KEY, now()->getTimestamp());
    }

    public function test_a_healthy_system_reports_every_check(): void
    {
        $this->health()
            ->assertOk()
            ->assertJsonStructure(['status', 'problems', 'checked_at', 'duration_ms', 'app', 'checks' => [
                'database', 'cache', 'storage', 'queue', 'scheduler', 'migrations', 'clerk', 'server',
            ]])
            ->assertJsonPath('checks.database.status', 'ok')
            ->assertJsonPath('checks.cache.status', 'ok')
            ->assertJsonPath('checks.queue.status', 'ok')
            ->assertJsonPath('checks.scheduler.status', 'ok')
            ->assertJsonPath('checks.migrations.status', 'ok')
            ->assertJsonPath('checks.clerk.status', 'ok');
    }

    #[TestWith([null, self::TOKEN])]
    #[TestWith(['wrong', self::TOKEN])]
    #[TestWith(['', null])]
    #[TestWith(['anything', null])]
    public function test_it_is_closed_without_the_configured_token(?string $sent, ?string $configured): void
    {
        config(['services.health.token' => $configured]);

        $this->getJson(route('v1.health'), $sent === null ? [] : ['Authorization' => "Bearer {$sent}"])
            ->assertUnauthorized()
            ->assertJsonMissingPath('checks');
    }

    public function test_it_still_answers_when_the_database_is_down(): void
    {
        config(['database.connections.broken' => ['driver' => 'sqlite', 'database' => '/missing/secret-path.sqlite'], 'cache.default' => 'database']);
        $original = DB::getDefaultConnection();
        DB::setDefaultConnection('broken');

        $response = $this->health();
        DB::setDefaultConnection($original);

        $response->assertServiceUnavailable()
            ->assertJsonPath('status', 'critical')
            ->assertJsonPath('checks.database.status', 'critical')
            ->assertJsonPath('checks.queue.status', 'unknown')
            ->assertJsonPath('checks.cache.status', 'unknown');
        $this->assertStringNotContainsString('secret-path', $response->getContent());
    }

    public function test_a_stopped_scheduler_is_a_warning(): void
    {
        $this->travel(4)->minutes();

        $this->health()
            ->assertOk()
            ->assertJsonPath('checks.scheduler.status', 'warning')
            ->assertJsonPath('checks.scheduler.last_run_seconds_ago', 240);
    }

    public function test_waiting_and_failed_jobs_are_warnings(): void
    {
        config(['queue.default' => 'database']);
        DB::table('failed_jobs')->insert(['uuid' => 'a', 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()->subHour()]);

        $this->health()->assertJsonPath('checks.queue.status', 'warning')->assertJsonPath('checks.queue.failed_last_24h', 1);

        DB::table('failed_jobs')->delete();
        $queuedAt = now()->subMinutes(6)->getTimestamp();
        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => $queuedAt, 'created_at' => $queuedAt]);

        $this->health()->assertJsonPath('checks.queue.status', 'warning')->assertJsonPath('checks.queue.pending', 1);
    }

    public function test_an_unreachable_clerk_is_a_warning_and_is_asked_once_a_minute(): void
    {
        Http::fakeSequence('https://clerk.jewelry.test/*')->pushStatus(500)->pushStatus(200);

        $this->health(fakeClerk: false)->assertOk()->assertJsonPath('checks.clerk.status', 'warning');
        $this->health(fakeClerk: false)->assertJsonPath('checks.clerk.status', 'warning');

        $this->travel(61)->seconds();
        $this->health(fakeClerk: false)->assertJsonPath('checks.clerk.status', 'ok');
    }

    public function test_the_scheduler_records_its_heartbeat(): void
    {
        Cache::forget(HealthChecker::SCHEDULER_HEARTBEAT_KEY);

        $this->artisan('schedule:run')->assertSuccessful();

        $this->assertNotNull(Cache::get(HealthChecker::SCHEDULER_HEARTBEAT_KEY));
    }

    private function health(bool $fakeClerk = true): TestResponse
    {
        if ($fakeClerk) {
            Http::fake(['https://clerk.jewelry.test/*' => Http::response(['keys' => []])]);
        }

        return $this->getJson(route('v1.health'), ['Authorization' => 'Bearer '.self::TOKEN]);
    }
}
