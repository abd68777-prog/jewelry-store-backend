<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\Clerk\ClerkClient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Checks the Clerk settings against the live instance without printing any secret.
 */
#[Signature('clerk:check')]
#[Description('Check that the Clerk sign-in settings are complete and belong to the same instance')]
class CheckClerkSetup extends Command
{
    private bool $hasFailures = false;

    /**
     * Execute the console command.
     */
    public function handle(ClerkClient $client): int
    {
        $frontendUrl = rtrim((string) config('services.clerk.frontend_api_url'), '/');
        $frontendKeyIds = $secretKeyIds = [];

        $this->check('CLERK_SECRET_KEY', str_starts_with((string) config('services.clerk.secret_key'), 'sk_'), 'missing or not a secret key (sk_...)');
        $this->check('CLERK_FRONTEND_API_URL', str_starts_with($frontendUrl, 'https://'), 'missing or not an https URL');
        $this->check('CLERK_AUTHORIZED_PARTIES', config('services.clerk.authorized_parties') !== [], 'empty: tokens from any origin are accepted');

        if (! $this->hasFailures) {
            $this->check('Frontend API reachable', $this->succeeds(function () use ($frontendUrl, &$frontendKeyIds): void {
                $frontendKeyIds = collect(Http::timeout(config('services.clerk.timeout_seconds'))->get($frontendUrl.'/.well-known/jwks.json')->throw()->json('keys'))->pluck('kid')->all();
            }), 'could not read the signing keys');
            $this->check('Secret key accepted', $this->succeeds(function () use ($client, &$secretKeyIds): void {
                $secretKeyIds = collect($client->jwks()['keys'])->pluck('kid')->all();
            }), 'Clerk refused the key or could not be reached');
            $this->check('Keys belong to the same instance', array_intersect($frontendKeyIds, $secretKeyIds) !== [], 'the secret key and the Frontend API URL do not match');
        }

        $hasOwner = false;
        $this->succeeds(function () use (&$hasOwner): void {
            $hasOwner = User::query()->where('role', UserRole::Admin)->exists();
        });
        $this->check('Store owner account', $hasOwner, 'set STORE_OWNER_EMAIL, then run: php artisan db:seed --class=StoreOwnerSeeder');

        // Sign-up works without the webhook; it only carries later profile changes and account deletions.
        if (! str_starts_with((string) config('services.clerk.webhook_secret'), 'whsec_')) {
            $this->components->warn('CLERK_WEBHOOK_SECRET is not set: profile changes and deletions made in Clerk will not reach the store.');
        }

        return $this->hasFailures ? self::FAILURE : self::SUCCESS;
    }

    private function check(string $label, bool $passes, string $problem): void
    {
        $this->hasFailures = $this->hasFailures || ! $passes;
        $this->components->twoColumnDetail($label, $passes ? '<info>OK</info>' : "<error>{$problem}</error>");
    }

    private function succeeds(callable $callback): bool
    {
        try {
            $callback();

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
