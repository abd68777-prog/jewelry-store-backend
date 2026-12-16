<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ClerkWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SIGNING_SECRET = 'whsec_c2VjcmV0LWZvci1jbGVyay13ZWJob29rLXRlc3Rz';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.clerk.webhook_secret' => self::SIGNING_SECRET]);
    }

    public function test_user_created_creates_the_local_user(): void
    {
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

    public function test_repeated_deliveries_are_harmless(): void
    {
        User::factory()->create(['clerk_id' => 'user_abc']);
        $deletion = ['type' => 'user.deleted', 'data' => ['id' => 'user_abc', 'deleted' => true]];

        $this->sendWebhook($deletion)->assertNoContent();
        $this->sendWebhook($deletion)->assertNoContent();
        $this->sendWebhook($this->userEvent('user.updated'))->assertNoContent();

        $this->assertSoftDeleted('users', ['clerk_id' => 'user_abc']);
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
