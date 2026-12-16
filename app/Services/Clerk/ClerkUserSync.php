<?php

namespace App\Services\Clerk;

use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * Mirrors Clerk users into the local users table. Clerk owns identity (name, email);
 * the store owns role, status, customer type, phone and preferences.
 */
class ClerkUserSync
{
    /**
     * Create or update the local user for a Clerk user object (Backend API or webhook payload).
     *
     * A local user seeded by email without a Clerk id (e.g. the store owner) is linked on first sign-in,
     * but only when Clerk has verified that email.
     *
     * @param  array<string, mixed>  $clerkUser
     */
    public function sync(array $clerkUser): User
    {
        $clerkId = (string) $clerkUser['id'];
        $attributes = $this->identityAttributes($clerkUser);

        $user = User::withTrashed()->where('clerk_id', $clerkId)->first()
            ?? $this->unlinkedUserWithVerifiedEmail($attributes);

        if ($user !== null) {
            return $this->update($user, $clerkId, $attributes);
        }

        try {
            return User::create(['clerk_id' => $clerkId] + $attributes);
        } catch (UniqueConstraintViolationException $exception) {
            // A concurrent request or webhook created the same user first; any other clash (e.g. an email
            // already owned by an account the user could not prove is theirs) is a genuine error.
            $user = User::withTrashed()->where('clerk_id', $clerkId)->first() ?? throw $exception;

            return $this->update($user, $clerkId, $attributes);
        }
    }

    /**
     * Account deletion (FR-ACC-05 add-on): personal data is erased and the account soft-deleted,
     * so orders stay in reports but are no longer tied to a person. Safe to repeat.
     */
    public function delete(string $clerkId): void
    {
        $user = User::withTrashed()->where('clerk_id', $clerkId)->first();

        if ($user === null) {
            return;
        }

        $user->forceFill([
            'name' => 'Deleted user',
            'email' => "deleted-{$user->id}@deleted.invalid",
            'email_verified_at' => null,
            'phone' => null,
        ])->save();

        if (! $user->trashed()) {
            $user->delete();
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function update(User $user, string $clerkId, array $attributes): User
    {
        if ($user->phone !== null) {
            unset($attributes['phone']);
        }

        if ($user->email_verified_at !== null && $user->email === $attributes['email']) {
            unset($attributes['email_verified_at']);
        }

        $user->fill(['clerk_id' => $clerkId] + array_filter($attributes, fn (mixed $value): bool => $value !== null))->save();

        return $user;
    }

    /**
     * @param  array{email: ?string, email_verified_at: mixed}  $attributes
     */
    private function unlinkedUserWithVerifiedEmail(array $attributes): ?User
    {
        if ($attributes['email'] === null || $attributes['email_verified_at'] === null) {
            return null;
        }

        return User::whereNull('clerk_id')->where('email', $attributes['email'])->first();
    }

    /**
     * @param  array<string, mixed>  $clerkUser
     * @return array{name: string, email: ?string, email_verified_at: mixed, phone: ?string}
     */
    private function identityAttributes(array $clerkUser): array
    {
        $email = $this->primaryItem($clerkUser, 'email_addresses', 'primary_email_address_id');
        $phone = $this->primaryItem($clerkUser, 'phone_numbers', 'primary_phone_number_id');
        $emailAddress = isset($email['email_address']) ? Str::lower($email['email_address']) : null;

        $name = trim(($clerkUser['first_name'] ?? '').' '.($clerkUser['last_name'] ?? ''));

        return [
            'name' => $name !== '' ? $name : ($clerkUser['username'] ?? Str::before((string) $emailAddress, '@')),
            'email' => $emailAddress,
            'email_verified_at' => Arr::get($email, 'verification.status') === 'verified' ? now() : null,
            'phone' => $phone['phone_number'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $clerkUser
     * @return array<string, mixed>|null
     */
    private function primaryItem(array $clerkUser, string $listKey, string $primaryIdKey): ?array
    {
        return collect($clerkUser[$listKey] ?? [])->firstWhere('id', $clerkUser[$primaryIdKey] ?? null);
    }
}
