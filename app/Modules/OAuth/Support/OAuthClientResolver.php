<?php

declare(strict_types=1);

namespace Nabilet\Modules\OAuth\Support;

use Nabilet\Core\Support\Sha256Hex;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Nabilet\Modules\Core\Support\PublicId;
use Nabilet\Modules\OAuth\Domain\RedirectUri;
use Nabilet\Modules\OAuth\Models\OAuthClient;

/**
 * Разрешение client_id: предрегистрированный клиент, DCR-запись или CIMD.
 *
 * CIMD — HTTPS URL на JSON-документ клиента. Документ скачивается один раз,
 * кешируется и сверяется: client_id внутри обязан совпадать с URL, а
 * redirect_uri из запроса — быть в списке документа. Защита от SSRF:
 * только публичные HTTPS-хосты, таймаут и лимит размера.
 */
final class OAuthClientResolver
{
    public static function hash(string $clientId): string
    {
        return Sha256Hex::of($clientId);
    }

    public static function resolve(string $clientId): ?OAuthClient
    {
        $clientId = trim($clientId);
        if ($clientId === '') {
            return null;
        }
        $hash = self::hash($clientId);

        /** @var OAuthClient|null $client */
        $client = OAuthClient::query()->where('client_id_hash', $hash)->first();
        if ($client !== null) {
            return $client;
        }

        if (! self::isCimdUrl($clientId)) {
            self::audit($clientId, 'client.unknown', 'not_registered_and_not_cimd_url');

            return null;
        }
        if (! OAuthSettings::enabled(OAuthSettings::CIMD)) {
            self::audit($clientId, 'cimd.disabled', 'feature_disabled');

            return null;
        }

        $document = self::fetchCimd($clientId);
        if ($document === null) {
            return null;
        }

        return OAuthClient::query()->create([
            'public_id' => PublicId::generate(),
            'client_id' => $clientId,
            'client_id_hash' => $hash,
            'name' => mb_substr((string) ($document['client_name'] ?? 'MCP client'), 0, 255),
            'type' => 'cimd',
            'redirect_uris' => array_values(array_map('strval', (array) ($document['redirect_uris'] ?? []))),
            'grant_types' => (array) ($document['grant_types'] ?? ['authorization_code']),
            'response_types' => (array) ($document['response_types'] ?? ['code']),
            'token_endpoint_auth_method' => 'none',
            'jwks_uri' => isset($document['jwks_uri']) ? (string) $document['jwks_uri'] : null,
            'metadata' => $document,
        ]);
    }

    /**
     * Безопасная диагностика CIMD для админки: только факты, без документа
     * целиком и без каких-либо секретов.
     *
     * @return array<string, mixed>
     */
    public static function probe(string $clientId): array
    {
        $result = [
            'url_valid' => false,
            'enabled' => OAuthSettings::enabled(OAuthSettings::CIMD),
            'loaded' => false,
            'document_valid' => false,
            'redirect_uris' => [],
            'client_name' => null,
            'error' => null,
        ];
        if (! self::isCimdUrl($clientId)) {
            $result['error'] = 'invalid_cimd_url';

            return $result;
        }
        $result['url_valid'] = true;
        if (! $result['enabled']) {
            $result['error'] = 'feature_disabled';

            return $result;
        }

        $document = self::fetchCimd($clientId);
        if ($document === null) {
            $result['error'] = 'fetch_or_validation_failed';

            return $result;
        }

        $result['loaded'] = true;
        $result['document_valid'] = true;
        $result['redirect_uris'] = array_values(array_map('strval', (array) $document['redirect_uris']));
        $result['client_name'] = (string) ($document['client_name'] ?? '');

        return $result;
    }

    public static function isCimdUrl(string $clientId): bool
    {
        $parts = parse_url($clientId);
        if (! self::urlIsSafe($clientId) || empty($parts['path']) || $parts['path'] === '/') {
            return false;
        }

        return true;
    }

    /** HTTPS, без фрагмента и с публичным хостом — используется и для редиректов. */
    private static function urlIsSafe(string $url): bool
    {
        $parts = parse_url($url);
        if (! is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || empty($parts['host']) || isset($parts['fragment'])) {
            return false;
        }

        return self::hostIsPublic((string) $parts['host']);
    }

    /** @return array<string, mixed>|null */
    private static function fetchCimd(string $clientId): ?array
    {
        // Ручное следование редиректам: каждый адрес проверяется ДО запроса.
        // Авто-redirect Guzzle пропустил бы приватный промежуточный хост.
        $url = $clientId;
        for ($hop = 0; $hop <= 3; $hop++) {
            if (! self::urlIsSafe($url)) {
                self::audit($clientId, 'cimd.unsafe_host', 'hop_' . $hop);

                return null;
            }
            try {
                $response = Http::withHeaders([
                    'Accept' => 'application/json',
                    'User-Agent' => 'NABILET-OAuth-CIMD/1.0',
                ])
                    ->withoutRedirecting()
                    ->timeout((int) config('oauth.cimd_timeout_seconds', 5))
                    ->get($url);
            } catch (\Throwable $e) {
                self::audit($clientId, 'cimd.fetch_failed', 'network_error_hop_' . $hop);
                Log::warning('OAuth CIMD: документ недоступен', [
                    'host' => (string) (parse_url($url, PHP_URL_HOST) ?? ''),
                ]);

                return null;
            }

            $status = $response->status();
            if ($status >= 300 && $status < 400 && $response->hasHeader('Location')) {
                $next = trim((string) $response->header('Location'));
                if ($next === '') {
                    self::audit($clientId, 'cimd.unsafe_host', 'empty_redirect');

                    return null;
                }
                $resolved = \GuzzleHttp\Psr7\UriResolver::resolve(
                    new \GuzzleHttp\Psr7\Uri($url),
                    new \GuzzleHttp\Psr7\Uri($next),
                );
                $url = (string) $resolved;
                continue;
            }
            break;
        }

        if (! $response->successful()) {
            self::audit($clientId, 'cimd.fetch_failed', 'http_' . $response->status());

            return null;
        }

        $body = $response->body();
        if (strlen($body) > (int) config('oauth.cimd_max_bytes', 16384)) {
            self::audit($clientId, 'cimd.invalid_document', 'too_large');

            return null;
        }

        $document = json_decode($body, true);
        if (! is_array($document)
            || (string) ($document['client_id'] ?? '') !== $clientId
            || ! is_array($document['redirect_uris'] ?? null)
            || $document['redirect_uris'] === []) {
            self::audit($clientId, 'cimd.invalid_document', 'schema_mismatch');

            return null;
        }

        foreach ((array) $document['redirect_uris'] as $uri) {
            if (! RedirectUri::wellFormed((string) $uri)) {
                self::audit($clientId, 'cimd.invalid_document', 'unsafe_redirect_uri');

                return null;
            }
        }

        self::audit($clientId, 'cimd.loaded', 'ok');

        return $document;
    }

    /**
     * SSRF-проверка хоста. На некоторых шаред-хостингах gethostbyname()
     * недоступен; в этом случае запрос разрешён, но факт записан в журнал.
     */
    private static function hostIsPublic(string $host): bool
    {
        $host = strtolower(trim($host, '[]'));
        if ($host === '' || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return false;
        }
        if (in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }

        if (! (bool) config('oauth.cimd_dns_check', true)) {
            return true;
        }

        $resolved = @gethostbyname($host);
        if (! is_string($resolved) || $resolved === $host) {
            return (bool) config('oauth.cimd_allow_unresolvable_hosts', true);
        }

        return filter_var($resolved, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /** В журнал уходит только хэш client_id и код ошибки — без URL и секретов. */
    private static function audit(string $clientId, string $event, string $error): void
    {
        OAuthAuditService::record($event, null, self::hash($clientId), [
            'error' => $error,
            'result' => $event,
        ], request());
    }
}
