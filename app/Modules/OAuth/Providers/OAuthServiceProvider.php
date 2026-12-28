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
        RateLimiter::for('oauth-authorize', static function (Request $request): array {
            // OAuth-вход хранит subject в сессии (`oauth.subject_user_id`),
            // а не в стандартном guard: `$request->user()` здесь всегда null,
            // и все запросы (включая уже вошедших) делили один IP-бакет 10/мин.
            // Из-за этого одно подключение (4 запроса) и повторное подключение
            // в том же браузере/за NAT упирались в 429. Персональный лимит
            // считаем по подтверждённому OAuth-subject, гостевой — по IP;
            // IP-лимит 60/мин остаётся вторым независимым ограничителем.
            $subjectId = $request->hasSession()
                ? $request->session()->get('oauth.subject_user_id')
                : null;
            $bucket = is_numeric($subjectId)
                ? 'oauth-user:subject:' . (string) (int) $subjectId
                : 'oauth-user:ip:' . $request->ip();

            return [
                Limit::perMinute(10)->by($bucket),
                Limit::perMinute(60)->by('oauth-authorize-ip:' . $request->ip()),
            ];
        });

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
