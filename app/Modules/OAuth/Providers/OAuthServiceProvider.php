<?php

declare(strict_types=1);

namespace Nabilet\Modules\OAuth\Providers;

use Nabilet\Core\Support\Sha256Hex;

use Illuminate\Http\Request;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Only bindings and named rate limiters. Route files are required centrally:
 * web routes from routes/web.php, machine-to-machine endpoints from routes/ai.php
 * (no CSRF, because OAuth clients cannot obtain a Laravel CSRF token).
 */
final class OAuthServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__ . '/../resources/views', 'oauth');
        $this->registerRateLimiters();
    }

    private function registerRateLimiters(): void
    {
        RateLimiter::for('oauth-authorize', static fn (Request $request): array => [
            Limit::perMinute(10)->by('oauth-user:' . ($request->user()?->getAuthIdentifier() ?? $request->ip())),
            Limit::perMinute(60)->by('oauth-authorize-ip:' . $request->ip()),
        ]);

        RateLimiter::for('oauth-token', static fn (Request $request): array => [
            Limit::perMinute(20)->by('oauth-token-ip:' . $request->ip()),
            Limit::perMinute(60)->by('oauth-token-client:' . Sha256Hex::of((string) $request->input('client_id'))),
        ]);

        RateLimiter::for('oauth-register', static fn (Request $request): array => [
            Limit::perMinute(10)->by('oauth-register-ip:' . $request->ip()),
        ]);

        RateLimiter::for('oauth-revoke', static fn (Request $request): array => [
            Limit::perMinute(30)->by('oauth-revoke-ip:' . $request->ip()),
        ]);
    }
}
