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
     * @return array{ok: bool, json?: array<string, mixed>, reason?: string}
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
                return ['ok' => false, 'reason' => 'unsafe_host'];
            }

            $host = strtolower(trim((string) parse_url($current, PHP_URL_HOST), '[]'));
            $addresses = app(CimdNetworkPolicy::class)->addresses($host);
            if ($addresses === []) {
                return [
                    'ok' => false,
                    'reason' => filter_var($host, FILTER_VALIDATE_IP) !== false
                        ? 'unsafe_host'
                        : 'dns_or_transport_unavailable',
                ];
            }
            if (! extension_loaded('curl')) {
                return ['ok' => false, 'reason' => 'dns_or_transport_unavailable'];
            }

            $address = self::preferredAddress($addresses);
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
                        'curl' => self::curlResolveOption($host, $address),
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
                    'reason' => $limitExceeded ? 'too_large' : 'network_error',
                ];
            }

            $status = $response->status();
            if ($status >= 300 && $status < 400 && $response->hasHeader('Location')) {
                $next = trim((string) $response->header('Location'));
                if ($next === '' || preg_match('/[\x00-\x20\x7f]/', $next) === 1) {
                    return ['ok' => false, 'reason' => 'unsafe_redirect'];
                }
                if ($hop >= self::MAX_REDIRECTS) {
                    return ['ok' => false, 'reason' => 'too_many_redirects'];
                }
                try {
                    $current = (string) UriResolver::resolve(
                        new Uri($current),
                        new Uri($next),
                    );
                } catch (\Throwable) {
                    return ['ok' => false, 'reason' => 'unsafe_redirect'];
                }
                continue;
            }

            if (! $response->successful()) {
                return ['ok' => false, 'reason' => 'http_' . $response->status()];
            }

            $body = $response->body();
            if (strlen($body) > $limit) {
                return ['ok' => false, 'reason' => 'too_large'];
            }

            $json = json_decode($body, true);
            if (! is_array($json)) {
                return ['ok' => false, 'reason' => 'invalid_json'];
            }

            /** @var array<string, mixed> $json */
            return ['ok' => true, 'json' => $json];
        }

        return ['ok' => false, 'reason' => 'too_many_redirects'];
    }

    /**
     * Предпочесть IPv4, если хост отдал оба семейства: на части хостингов
     * исходящий IPv6 недоступен.
     *
     * @param list<string> $addresses
     */
    private static function preferredAddress(array $addresses): string
    {
        foreach ($addresses as $address) {
            if (! str_contains($address, ':')) {
                return $address;
            }
        }

        return $addresses[0];
    }

    /**
     * Закрепить соединение за проверенным IP (защита от DNS rebinding):
     * cURL больше не резолвит host заново при установке соединения.
     *
     * @return array<int, list<string>>
     */
    public static function curlResolveOption(string $host, string $address): array
    {
        $pinned = str_contains($address, ':') ? '[' . $address . ']' : $address;

        return [CURLOPT_RESOLVE => [$host . ':443:' . $pinned]];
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
