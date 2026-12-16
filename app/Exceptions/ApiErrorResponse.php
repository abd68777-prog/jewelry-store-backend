<?php

namespace App\Exceptions;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Adds a stable "code" and a message in the request's language to every JSON error rendered for the API
 * (FR-API-03), so clients can branch on the code while showing the "message" and per-field "errors".
 * Errors raised as ApiException already carry their own code and message and are left untouched.
 */
class ApiErrorResponse
{
    public static function finalize(Response $response, Throwable $exception, Request $request): Response
    {
        if (! $response instanceof JsonResponse || ! $request->is('api/*')) {
            return $response;
        }

        $payload = $response->getData(true);

        if (! is_array($payload) || isset($payload['code'])) {
            return $response;
        }

        $code = self::codeFor($exception, $response->getStatusCode());

        $response->setData(['code' => $code, 'message' => __("errors.{$code}")] + $payload);

        return $response;
    }

    private static function codeFor(Throwable $exception, int $status): string
    {
        return match (true) {
            $exception instanceof ValidationException => 'validation_failed',
            $exception instanceof AuthenticationException => 'unauthenticated',
            $status === 403 => 'forbidden',
            $status === 404 => 'not_found',
            $status === 405 => 'method_not_allowed',
            $status === 429 => 'too_many_requests',
            $status >= 500 => 'server_error',
            default => 'http_error',
        };
    }
}
