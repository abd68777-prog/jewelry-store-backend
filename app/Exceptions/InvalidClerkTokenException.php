<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown when a Clerk session token fails signature or claim verification.
 * The guard turns it into an unauthenticated (401) response.
 */
class InvalidClerkTokenException extends RuntimeException
{
    public static function because(string $reason): self
    {
        return new self("Invalid Clerk session token: {$reason}.");
    }
}
