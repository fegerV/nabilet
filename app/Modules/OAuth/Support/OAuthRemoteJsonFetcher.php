<?php

declare(strict_types=1);

namespace Nabilet\Modules\OAuth\Support;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Handler\CurlHandler;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;

/**
 * Единый защищённый загрузчик JSON с внешних HTTPS-адресов OAuth
 * (CIMD-документ клиента и JWKS клиента).
 *
 * Защита от SSRF:
 *   - только HTTPS, порт 443, без user/pass и фрагмента;
 *   - хост резолвится через CimdNetworkPolicy (только публичные адреса);
 *   - соединение закрепляется за проверенным IP через CURLOPT_RESOLVE;
 *   - редиректы проверяются вручную, каждый следующий адрес проходит те же
 *     проверки; не больше 3 переходов;
 *   - лимит размера ответа (заголовок Content-Length и поток тела);
 *   - таймаут и запрет прокси.
 */
final class OAuthRemoteJsonFetcher
{
    private const MAX_REDIRECTS = 3;

    /**
     * @return array{ok: bool, json?: array<string, mixed>, error?: string}
     */
    public static function fetchJson(
        string $url,
        int $maxBytes,
        int $timeoutSeconds,
        string $userAgent = 'NABILET-OAuth/1.0',
    ): array {
        $current = $url;
        $limit = max(1024, $maxBytes);
        $timeout = max(1, $timeoutSeconds);

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            if (! self::isSafeHttpsUrl($current)) {
                return ['ok' => false, 'error' => 'unsafe_host'];
            }

            $host = strtolower(trim((string) parse_url($current, PHP_URL_HOST), '[]'));
            $addresses = app(CimdNetworkPolicy::class)->addresses($host);
            if ($addresses === [] || ! extension_loaded('curl')) {
                return ['ok' => false, 'error' => 'dns_or_transport_unavailable'];
            }

            $address = $addresses[0];
            $pinned = str_contains($address, ':') ? '[' . $address . ']' : $address;
            $limitExceeded = false;

            try {
                $response = Http::withHeaders([
                    'Accept' => 'application/json',
                    'User-Agent' => $userAgent,
                ])
                    ->withoutRedirecting()
                    ->setHandler(new CurlHandler())
                    ->withOptions([
                        'proxy' => '',
                        'decode_content' => false,
                        'curl' => [CURLOPT_RESOLVE => [$host . ':443:' . $pinned]],
                        'on_headers' => static function (ResponseInterface $response) use ($limit, &$limitExceeded): void {
                            if ((int) $response->getHeaderLine('Content-Length') > $limit) {
                                $limitExceeded = true;
                                throw new \RuntimeException('OAuth remote response too large');
                            }
                        },
                        'progress' => static function ($total, $downloaded) use ($limit, &$limitExceeded): void {
                            if ($total > $limit || $downloaded > $limit) {
                                $limitExceeded = true;
                                throw new \RuntimeException('OAuth remote response too large');
                            }
                        },
                    ])
                    ->timeout($timeout)
                    ->get($current);
            } catch (\Throwable $e) {
                return [
                    'ok' => false,
                    'error' => $limitExceeded ? 'too_large' : 'network_error',
                ];
            }

            $status = $response->status();
            if ($status >= 300 && $status < 400 && $response->hasHeader('Location')) {
                $next = trim((string) $response->header('Location'));
                if ($next === '') {
                    return ['ok' => false, 'error' => 'unsafe_redirect'];
                }
                if ($hop >= self::MAX_REDIRECTS) {
                    return ['ok' => false, 'error' => 'too_many_redirects'];
                }
                $current = (string) UriResolver::resolve(
                    new Uri($current),
                    new Uri($next),
                );
                continue;
            }

            if (! $response->successful()) {
                return ['ok' => false, 'error' => 'http_' . $response->status()];
            }

            $body = $response->body();
            if (strlen($body) > $limit) {
                return ['ok' => false, 'error' => 'too_large'];
            }

            $json = json_decode($body, true);
            if (! is_array($json)) {
                return ['ok' => false, 'error' => 'invalid_json'];
            }

            /** @var array<string, mixed> $json */
            return ['ok' => true, 'json' => $json];
        }

        return ['ok' => false, 'error' => 'too_many_redirects'];
    }

    /** HTTPS, порт 443 (или порт не указан), без user/pass и фрагмента. */
    public static function isSafeHttpsUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (! is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || empty($parts['host'])
            || isset($parts['fragment'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || (isset($parts['port']) && (int) $parts['port'] !== 443)) {
            return false;
        }

        return true;
    }

    /** Синтаксически безопасный URL с публичным хостом (проверка DNS). */
    public static function isPublicHttpsUrl(string $url): bool
    {
        if (! self::isSafeHttpsUrl($url)) {
            return false;
        }
        $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));

        return $host !== '' && app(CimdNetworkPolicy::class)->addresses($host) !== [];
    }
}
