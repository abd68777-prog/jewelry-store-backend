<?php

use App\Exceptions\ApiErrorResponse;
use App\Http\Middleware\EnsureDashboardUser;
use App\Http\Middleware\ResolveMarket;
use App\Http\Middleware\SetRequestLocale;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Sign-in happens in the Clerk front ends; the API answers guests with a JSON 401, never a redirect.
        $middleware->redirectGuestsTo(fn (): ?string => null);

        // Global, so even "route not found" errors come back in the requested language.
        $middleware->append(SetRequestLocale::class);

        $middleware->api(append: [ResolveMarket::class]);
        $middleware->throttleApi();

        $middleware->alias([
            'dashboard' => EnsureDashboardUser::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->respond(ApiErrorResponse::finalize(...));
    })->create();
