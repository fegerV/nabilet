<?php

declare(strict_types=1);

namespace Nabilet\Modules\Updater\Services;

use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Foundation\Http\MaintenanceModeBypassCookie;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Nabilet\Core\Errors\AppError;

/** Read-only probes of the actual web runtime; never follows a redirect with credentials. */
final class UpdateHttpVerifier
{
    /** @return list<string> */
    public function verify(string $version, string $commit = '', bool $full = true): array
    {
        $base = rtrim((string) config('app.url'), '/');
        if (parse_url($base, PHP_URL_SCHEME) !== 'https') {
            throw new AppError('Для проверки обновления нужен публичный HTTPS APP_URL.', 'UPDATE_HTTP_URL_INVALID', 422);
        }
        $headers = ['Cache-Control' => 'no-cache'];
        $maintenance = app(MaintenanceMode::class);
        if ($maintenance->active()) {
            $data = $maintenance->data();
            $secret = (string) ($data['secret'] ?? '');
            if ($secret === '') {
                // Updaters up to 1.17.2 activate maintenance without a bypass
                // secret; the old updater's probe did not need one. Add a secret
                // to the active payload instead of failing the update: the site
                // stays in maintenance, and only this updater can enter it.
                $secret = Str::random(40);
                $data['secret'] = $secret;
                $maintenance->activate($data);
            }
            $headers['Cookie'] = 'laravel_maintenance=' . rawurlencode((string) MaintenanceModeBypassCookie::create($secret)->getValue());
        }
        $passed = [];
        $read = static function (string $path) use ($base, $headers, &$passed) {
            try {
                $response = Http::withHeaders($headers)->withoutRedirecting()->connectTimeout(5)->timeout(15)
                    ->get($base . $path);
            } catch (\Throwable) {
                throw new AppError('Проверка сайта по HTTPS не получила ответ: ' . $path, 'UPDATE_HTTP_FAILED', 503);
            }
            if (! $response->successful()) {
                throw new AppError('Проверка сайта по HTTPS не прошла: ' . $path, 'UPDATE_HTTP_FAILED', 503);
            }
            $passed[] = $path;

            return $response;
        };
        $health = $read('/api/v1/health')->json();
        if (! is_array($health) || ($health['version'] ?? '') !== $version
            || in_array($health['status'] ?? 'error', ['down', 'error'], true)) {
            throw new AppError('Web runtime не подтвердил версию и работоспособность приложения.', 'UPDATE_HTTP_VERSION_MISMATCH', 503);
        }
        if ($commit !== '') {
            $served = strtolower((string) ($health['commit'] ?? ''));
            if ($served === '' || ! hash_equals(strtolower($commit), $served)) {
                throw new AppError('Web runtime отдаёт другую сборку, чем установлена.', 'UPDATE_HTTP_COMMIT_MISMATCH', 503);
            }
        }
        if (! $full) {
            return $passed;
        }
        foreach (['/', '/admin'] as $path) {
            $body = $read($path)->body();
            // Сборка с Vite `base: './'` отдаёт `./assets/...`, а старые сборки —
            // `/assets/...`. Обе формы допустимы; относительные пути раскрываем
            // через `<base href>` (корень `/`, подкаталог `/sub/`).
            preg_match_all('~(?:src|href)=["\']((?:\./|/)?assets/[^"\']+\.(?:js|css))["\']~', $body, $matches);
            $assets = array_unique($matches[1]);
            if ($assets === []) {
                throw new AppError('Страница не содержит сборку интерфейса: ' . $path, 'UPDATE_HTTP_ASSETS_MISSING', 503);
            }
            $baseHref = '/';
            if (preg_match('~<base\s+href=["\']([^"\']+)["\']~i', $body, $baseMatch) === 1
                && str_starts_with($baseMatch[1], '/')
                && ! str_starts_with($baseMatch[1], '//')) {
                $baseHref = $baseMatch[1];
            }
            foreach ($assets as $asset) {
                $assetPath = str_starts_with($asset, '/')
                    ? $asset
                    : rtrim($baseHref, '/') . '/' . substr($asset, 2);
                $response = $read($assetPath);
                if (str_contains(strtolower((string) $response->header('Content-Type')), 'text/html')) {
                    throw new AppError('Вместо ресурса интерфейса получена HTML-страница.', 'UPDATE_HTTP_ASSETS_INVALID', 503);
                }
            }
        }
        if ((bool) config('oauth.enabled', true)) {
            $resource = $read('/.well-known/oauth-protected-resource')->json();
            $server = $read('/.well-known/oauth-authorization-server')->json();
            if (($resource['resource'] ?? '') !== $base . '/mcp' || ($server['issuer'] ?? '') !== $base) {
                throw new AppError('OAuth discovery не соответствует публичному адресу.', 'UPDATE_HTTP_OAUTH_INVALID', 503);
            }
        }

        return array_values(array_unique($passed));
    }
}
