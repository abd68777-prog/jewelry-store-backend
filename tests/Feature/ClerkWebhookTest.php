<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ClerkWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SIGNING_SECRET = 'whsec_c2VjcmV0LWZvci1jbGVyay13ZWJob29rLXRlc3Rz';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.clerk.webhook_secret' => self::SIGNING_SECRET,
            'services.clerk.api_url' => 'https://api.clerk.test/v1',
        ]);
        Http::preventStrayRequests();
    }

    public function test_user_created_creates_the_local_user(): void
    {
        $this->fakeCurrentUser();

        $this->sendWebhook($this->userEvent('user.created'))->assertNoContent();

        $this->assertDatabaseHas('users', [
            'clerk_id' => 'user_abc',
            'name' => 'Omar Saleh',
            'email' => 'omar@example.com',
            'phone' => '+971501234567',
            'role' => 'customer',
        ]);
    }

    public function test_user_updated_syncs_identity_but_keeps_store_owned_fields(): void
    {
        $this->fakeCurrentUser();
        $user = User::factory()->admin()->create(['clerk_id' => 'user_abc', 'phone' => '+963944000000', 'locale' => 'en']);

        $this->sendWebhook($this->userEvent('user.updated'))->assertNoContent();

        $user->refresh();
        $this->assertSame('Omar Saleh', $user->name);
        $this->assertSame('omar@example.com', $user->email);
        $this->assertSame('+963944000000', $user->phone);
        $this->assertSame('en', $user->locale);
        $this->assertTrue($user->isDashboardUser());
    }

    public function test_user_deleted_erases_personal_data_and_soft_deletes(): void
    {
        $user = User::factory()->create(['clerk_id' => 'user_abc', 'phone' => '+963944000000']);

        $this->sendWebhook(['type' => 'user.deleted', 'data' => ['id' => 'user_abc', 'object' => 'user', 'deleted' => true]])
            ->assertNoContent();

        $user = User::withTrashed()->find($user->id);
        $this->assertTrue($user->trashed());
        $this->assertSame("deleted-{$user->id}@deleted.invalid", $user->email);
        $this->assertNull($user->phone);
    }

    public function test_repeated_deletions_are_harmless(): void
    {
        User::factory()->create(['clerk_id' => 'user_abc']);
        $deletion = ['type' => 'user.deleted', 'data' => ['id' => 'user_abc', 'deleted' => true]];

        $this->sendWebhook($deletion)->assertNoContent();
        $this->sendWebhook($deletion)->assertNoContent();

        $this->assertSoftDeleted('users', ['clerk_id' => 'user_abc']);
    }

    public function test_late_events_do_not_restore_a_deleted_account(): void
    {
        Http::fake(['https://api.clerk.test/v1/users/*' => Http::response(['errors' => []], 404)]);

        $this->sendWebhook($this->userEvent('user.created'))->assertNoContent();
        $this->assertDatabaseCount('users', 0);

        $user = User::factory()->create(['clerk_id' => 'user_abc']);
        $this->sendWebhook(['type' => 'user.deleted', 'data' => ['id' => 'user_abc', 'deleted' => true]])->assertNoContent();
        $this->sendWebhook($this->userEvent('user.updated'))->assertNoContent();

        $this->assertSame("deleted-{$user->id}@deleted.invalid", User::withTrashed()->sole()->email);
    }

    public function test_an_older_event_does_not_overwrite_newer_details(): void
    {
        $this->fakeCurrentUser(['first_name' => 'Newer']);

        $this->sendWebhook($this->userEvent('user.updated'))->assertNoContent();

        $this->assertSame('Newer Saleh', User::sole()->name);
    }

    public function test_clerk_retries_when_the_current_user_cannot_be_read(): void
    {
        Http::fake(['https://api.clerk.test/v1/users/*' => Http::response(status: 500)]);

        $this->sendWebhook($this->userEvent('user.created'))->assertServerError();
    }

    public function test_unrelated_events_are_acknowledged_and_ignored(): void
    {
        $this->sendWebhook(['type' => 'session.created', 'data' => ['id' => 'sess_1']])->assertNoContent();

        $this->assertDatabaseCount('users', 0);
    }

    public function test_an_invalid_signature_is_rejected(): void
    {
        $this->sendWebhook($this->userEvent('user.created'), signature: 'v1,'.base64_encode('forged'))
            ->assertBadRequest()
            ->assertJsonPath('code', 'invalid_signature');

        $this->assertDatabaseCount('users', 0);
    }

    public function test_a_stale_delivery_is_rejected(): void
    {
        $this->sendWebhook($this->userEvent('user.created'), timestamp: now()->subMinutes(10)->getTimestamp())
            ->assertBadRequest()
            ->assertJsonPath('code', 'invalid_signature');
    }

    public function test_missing_svix_headers_are_rejected(): void
    {
        $this->postJson(route('v1.webhooks.clerk'), $this->userEvent('user.created'))
            ->assertBadRequest();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function fakeCurrentUser(array $overrides = []): void
    {
        Http::fake(['https://api.clerk.test/v1/users/user_abc' => Http::response([...$this->userEvent('user.updated')['data'], ...$overrides])]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function sendWebhook(array $payload, ?string $signature = null, ?int $timestamp = null): TestResponse
    {
        $body = json_encode($payload);
        $messageId = 'msg_'.fake()->uuid();
        $timestamp ??= now()->getTimestamp();
        $secret = base64_decode(substr(self::SIGNING_SECRET, strlen('whsec_')));
        $signature ??= 'v1,'.base64_encode(hash_hmac('sha256', "{$messageId}.{$timestamp}.{$body}", $secret, true));

        return $this->call('POST', route('v1.webhooks.clerk'), server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_SVIX_ID' => $messageId,
            'HTTP_SVIX_TIMESTAMP' => (string) $timestamp,
            'HTTP_SVIX_SIGNATURE' => "v1,bm90LXRoaXMtb25l {$signature}",
        ], content: $body);
    }

    /**
     * @return array<string, mixed>
     */
    private function userEvent(string $type): array
    {
        return [
            'type' => $type,
            'object' => 'event',
            'data' => [
                'id' => 'user_abc',
                'first_name' => 'Omar',
                'last_name' => 'Saleh',
                'primary_email_address_id' => 'idn_1',
                'email_addresses' => [
                    ['id' => 'idn_1', 'email_address' => 'omar@example.com', 'verification' => ['status' => 'verified']],
                ],
                'primary_phone_number_id' => 'idn_2',
                'phone_numbers' => [
                    ['id' => 'idn_2', 'phone_number' => '+971501234567'],
                ],
            ],
        ];
    }
}
