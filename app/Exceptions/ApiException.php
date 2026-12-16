<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;

/**
 * A domain error with a stable machine-readable code, rendered in the unified API error
 * format of FR-API-03: { "code": ..., "message": ..., ...extra }.
 */
class ApiException extends Exception
{
    /**
     * @param  array<string, mixed>  $extra
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 400,
        public readonly array $extra = [],
    ) {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return response()->json(
            ['code' => $this->errorCode, 'message' => $this->getMessage()] + $this->extra,
            $this->status,
        );
    }
}
