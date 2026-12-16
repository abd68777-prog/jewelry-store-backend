<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\FakesClerk;
use Tests\TestCase;

/**
 * The two-hour inactivity limit of dashboard sessions (SRS 5.1).
 */
class DashboardSessionTest extends TestCase
{
    use FakesClerk, RefreshDatabase;

    public function test_an_idle_dashboard_session_ends_until_the_next_sign_in(): void
    {
        $this->fakeClerk();
        User::factory()->staff()->create(['clerk_id' => self::CLERK_USER_ID]);

        $this->openDashboard(['sid' => 'sess_1'])->assertOk();
        $this->travel(119)->minutes();
        $this->openDashboard(['sid' => 'sess_1'])->assertOk();
        $this->travel(119)->minutes();
        $this->openDashboard(['sid' => 'sess_1'])->assertOk();

        $this->travel(121)->minutes();
        $this->openDashboard(['sid' => 'sess_1'])->assertUnauthorized()->assertJsonPath('code', 'session_expired');
        $this->openDashboard(['sid' => 'sess_1'])->assertUnauthorized();

        $this->openDashboard(['sid' => 'sess_2'])->assertOk();
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function openDashboard(array $claims = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->token($claims))->getJson(route('v1.admin.me'));
    }
}
