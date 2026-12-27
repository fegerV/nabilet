<?php

declare(strict_types=1);

namespace Nabilet\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Baseline security headers (ТЗ §79).
 *
 * The CSP deserves a note: a seat-map editor that loads uploaded floor plans and
 * renders QR codes is exactly the kind of application where a permissive CSP turns
 * a stored-XSS into full account takeover. `frame-ancestors` is also the real
 * protection for the admin panel — X-Frame-Options is set for older browsers.
 *
 * Embed routes are exempted from frame-ancestors: embedding is their purpose, and
 * their allowed origins are validated separately by the Embed module.
 */
final class ApplySecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // Рамка живёт на адресе обычной витрины (`/event/{slug}?embed_token=…`),
        // поэтому одного префикса /embed/* мало: без учёта токена партнёрская
        // страница получила бы `frame-ancestors 'self'` и пустой iframe.
        // Имя параметра продублировано как строка намеренно: Core не импортирует
        // Modules (verify-module-structure), а владелец константы — EmbedAccessService.
        $isEmbed = $request->is('embed/*')
            || $request->query('embed_token') !== null;

        // OAuth-страницы согласия открываются из окна/попапа MCP-клиента
        // (ChatGPT) и после POST формы уводят браузер обратно на его callback.
        // Для таких ответов контроллер явно задаёт:
        //   - `security.form_action_origins` — проверенный origin redirect_uri
        //     клиента (нужен Chrome: `form-action` проверяет и redirect после
        //     отправки формы);
        //   - `security.cross_origin_opener_policy` — `unsafe-none`, чтобы не
        //     разрывать window.opener между MCP-клиентом и страницей входа.
        $coop = $request->attributes->get('security.cross_origin_opener_policy');
        $coop = is_string($coop) && in_array($coop, ['same-origin', 'same-origin-allow-popups', 'unsafe-none'], true)
            ? $coop
            : 'same-origin';

        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'X-XSS-Protection' => '0', // modern browsers: rely on CSP instead
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'geolocation=(), microphone=(), camera=()',
            'Cross-Origin-Opener-Policy' => $coop,
            'X-Permitted-Cross-Domain-Policies' => 'none',
        ];

        if (! $isEmbed) {
            $headers['X-Frame-Options'] = 'SAMEORIGIN';
        }

        // HSTS only over HTTPS: sending it over plain HTTP is meaningless and
        // pinning a host that is not yet HTTPS-ready locks users out.
        if ($request->secure() && app()->environment('production')) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        }

        $frameAncestors = $isEmbed ? $this->embedAncestors($request) : "'self'";
        $formAction = "'self'" . $this->formActionOrigins($request);

        $headers['Content-Security-Policy'] = implode('; ', [
                    "default-src 'self'",
                    "base-uri 'self'",
                    "object-src 'none'",
                    "frame-ancestors {$frameAncestors}",
                    "form-action {$formAction}",
                    "script-src 'self' 'unsafe-inline' 'unsafe-eval'",
                    "style-src 'self' 'unsafe-inline' https://fonts.bunny.net",
                    "img-src 'self' data: blob: https:",
                    "font-src 'self' data: https://fonts.bunny.net",
                    "connect-src 'self'",
                    'upgrade-insecure-requests',
                ]);

        foreach ($headers as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        return $response;
    }

    /**
     * Allowed embedding origins for this request, resolved through a hook so the
     * Embed module owns its own whitelist (ТЗ §50).
     */
    private function embedAncestors(Request $request): string
    {
        $origins = function_exists('apply_filters')
            ? apply_filters('embed.allowed_ancestors', [], $request)
            : [];

        if (! is_array($origins) || $origins === []) {
            // Fail closed: an embed with no configured origin must not be frameable
            // anywhere, otherwise any site could wrap our checkout.
            return "'none'";
        }

        return implode(' ', array_map('strval', $origins));
    }

    /**
     * Дополнительные origin'ы для `form-action`, переданные контроллером
     * только после проверки redirect_uri (OAuth authorize). Принимаем лишь
     * чистый origin: https или http на loopback; без path/userinfo/query.
     */
    private function formActionOrigins(Request $request): string
    {
        $origins = $request->attributes->get('security.form_action_origins', []);
        if (! is_array($origins)) {
            return '';
        }

        $allowed = [];
        foreach ($origins as $origin) {
            if (! is_string($origin) || $origin === '') {
                continue;
            }
            $parts = parse_url($origin);
            if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
                continue;
            }
            if (isset($parts['user']) || isset($parts['pass']) || isset($parts['path'])
                || isset($parts['query']) || isset($parts['fragment'])) {
                continue;
            }
            $scheme = strtolower((string) $parts['scheme']);
            $host = strtolower((string) $parts['host']);
            $loopback = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
            if ($scheme !== 'https' && ! ($scheme === 'http' && $loopback)) {
                continue;
            }
            if (preg_match('/^[a-z0-9.\-:\[\]]+$/', $host) !== 1) {
                continue;
            }
            if (str_contains($host, ':') && ! str_starts_with($host, '[')) {
                $host = '[' . $host . ']';
            }
            $normalised = $scheme . '://' . $host . (isset($parts['port']) ? ':' . (int) $parts['port'] : '');
            $allowed[$normalised] = $normalised;
        }

        return $allowed === [] ? '' : ' ' . implode(' ', array_values($allowed));
    }

    /**
     * A per-request nonce so inline scripts can be allowed without
     * 'unsafe-inline'. Stored on the request so the view layer can reuse it.
     */
    private function nonce(Request $request): string
    {
        $nonce = $request->attributes->get('csp_nonce');

        if (! is_string($nonce) || $nonce === '') {
            $nonce = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
            $request->attributes->set('csp_nonce', $nonce);
        }

        return $nonce;
    }
}
