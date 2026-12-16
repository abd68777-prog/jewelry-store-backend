<?php

namespace App\Providers;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\Clerk\ClerkAuthenticator;
use App\Services\MarketContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(MarketContext::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Model::preventLazyLoading(! $this->app->isProduction());

        Auth::viaRequest('clerk', fn (Request $request) => $this->app->make(ClerkAuthenticator::class)->authenticate($request));

        // The admin holds every permission of the matrix (SRS §6.2); staff get theirs per section.
        Gate::before(fn (User $user): ?bool => $user->role === UserRole::Admin ? true : null);

        $this->configureRateLimiting();
    }

    /**
     * Rate limits of FR-API-04. Sign-in and sign-up are rate limited by Clerk.
     */
    private function configureRateLimiting(): void
    {
        $byUserOrIp = fn (Request $request): string => $request->user()?->id ? 'user:'.$request->user()->id : 'ip:'.$request->ip();

        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(120)->by($byUserOrIp($request)));
        RateLimiter::for('search', fn (Request $request) => Limit::perMinute(60)->by('ip:'.$request->ip()));
        RateLimiter::for('uploads', fn (Request $request) => Limit::perMinute(10)->by($byUserOrIp($request)));
    }
}
