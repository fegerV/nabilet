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
        if ($client !== null && (! $client->isCimd()
            || (int) ($client->metadata['_fetched_at'] ?? 0) > now()->timestamp - (int) config('oauth.cimd_cache_seconds', 3600))) {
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

        $document['_fetched_at'] = now()->timestamp;

        $clientAuthMethod = self::resolveAuthMethod($document);

        return OAuthClient::query()->updateOrCreate(['client_id_hash' => $hash], [
            'public_id' => $client?->public_id ?? PublicId::generate(),
            'client_id' => $clientId,
            'client_id_hash' => $hash,
            'name' => mb_substr((string) ($document['client_name'] ?? 'MCP client'), 0, 255),
            'type' => 'cimd',
            'redirect_uris' => array_values(array_map('strval', (array) ($document['redirect_uris'] ?? []))),
            'grant_types' => (array) ($document['grant_types'] ?? ['authorization_code']),
            'response_types' => (array) ($document['response_types'] ?? ['code']),
            'token_endpoint_auth_method' => $clientAuthMethod,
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
            'auth_method' => null,
            'jwks_uri_present' => false,
            'error' => null,
            'stage' => null,
        ];
        if (! self::isCimdUrl($clientId)) {
            $result['error'] = 'invalid_cimd_url';
            $result['stage'] = 'url_check';

            return $result;
        }
        $result['url_valid'] = true;
        if (! $result['enabled']) {
            $result['error'] = 'feature_disabled';
            $result['stage'] = 'feature_check';

            return $result;
        }

        [$document, $stage] = self::fetchCimdWithStage($clientId);
        if ($document === null) {
            $result['error'] = 'fetch_or_validation_failed';
            $result['stage'] = $stage ?? 'document_validation';

            return $result;
        }

        $result['loaded'] = true;
        $result['document_valid'] = true;
        $result['redirect_uris'] = array_values(array_map('strval', (array) $document['redirect_uris']));
        $result['client_name'] = (string) ($document['client_name'] ?? '');
        $result['auth_method'] = self::resolveAuthMethod($document);
        $result['jwks_uri_present'] = trim((string) ($document['jwks_uri'] ?? '')) !== '';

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
            || empty($parts['host']) || isset($parts['fragment'])
            || isset($parts['user']) || isset($parts['pass'])
            || (isset($parts['port']) && $parts['port'] !== 443)) {
            return false;
        }

        return self::hostIsPublic((string) $parts['host']);
    }

    /** @return array<string, mixed>|null */
    private static function fetchCimd(string $clientId): ?array
    {
        return self::fetchCimdWithStage($clientId)[0];
    }

    /**
     * Загрузка CIMD-документа с безопасным кодом этапа для диагностики.
     *
     * @return array{0: array<string, mixed>|null, 1: string|null}
     */
    private static function fetchCimdWithStage(string $clientId): array
    {
        // Ручное следование редиректам: каждый адрес проверяется ДО запроса.
        // Авто-redirect Guzzle пропустил бы приватный промежуточный хост.
        $url = $clientId;
        for ($hop = 0; $hop <= 3; $hop++) {
            if (! self::urlIsSafe($url)) {
                self::audit($clientId, 'cimd.unsafe_host', 'hop_' . $hop);

                return [null, 'unsafe_host'];
            }
            try {
                $host = trim((string) parse_url($url, PHP_URL_HOST), '[]');
                $addresses = app(CimdNetworkPolicy::class)->addresses($host);
                if ($addresses === [] || ! extension_loaded('curl')) {
                    self::audit($clientId, 'cimd.unsafe_host', 'dns_or_pinned_transport_unavailable');

                    return [null, 'dns_or_transport_unavailable'];
                }
                $address = $addresses[0];
                $pinned = str_contains($address, ':') ? '[' . $address . ']' : $address;
                $limit = (int) config('oauth.cimd_max_bytes', 16384);
                $response = Http::withHeaders([
                    'Accept' => 'application/json',
                    'User-Agent' => 'NABILET-OAuth-CIMD/1.0',
                ])
                    ->withoutRedirecting()
                    ->setHandler(new \GuzzleHttp\Handler\CurlHandler())
                    ->withOptions([
                        'proxy' => '',
                        'decode_content' => false,
                        'curl' => [CURLOPT_RESOLVE => [$host . ':443:' . $pinned]],
                        'on_headers' => static function (\Psr\Http\Message\ResponseInterface $response) use ($limit): void {
                            if ((int) $response->getHeaderLine('Content-Length') > $limit) {
                                throw new \RuntimeException('CIMD response too large');
                            }
                        },
                        'progress' => static function ($total, $downloaded) use ($limit): void {
                            if ($total > $limit || $downloaded > $limit) {
                                throw new \RuntimeException('CIMD response too large');
                            }
                        },
                    ])
                    ->timeout((int) config('oauth.cimd_timeout_seconds', 5))
                    ->get($url);
            } catch (\Throwable $e) {
                self::audit($clientId, 'cimd.fetch_failed', 'network_error_hop_' . $hop);
                Log::warning('OAuth CIMD: документ недоступен', [
                    'host' => (string) (parse_url($url, PHP_URL_HOST) ?? ''),
                ]);

                return [null, 'network_error'];
            }

            $status = $response->status();
            if ($status >= 300 && $status < 400 && $response->hasHeader('Location')) {
                $next = trim((string) $response->header('Location'));
                if ($next === '') {
                    self::audit($clientId, 'cimd.unsafe_host', 'empty_redirect');

                    return [null, 'unsafe_redirect'];
                }
                if ($hop >= 3) {
                    self::audit($clientId, 'cimd.fetch_failed', 'too_many_redirects');

                    return [null, 'too_many_redirects'];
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
            $status = $response->status();
            self::audit($clientId, 'cimd.fetch_failed', 'http_' . $status);

            return [null, 'http_' . $status];
        }

        $body = $response->body();
        if (strlen($body) > (int) config('oauth.cimd_max_bytes', 16384)) {
            self::audit($clientId, 'cimd.invalid_document', 'too_large');

            return [null, 'too_large'];
        }

        $document = json_decode($body, true);
        if (! is_array($document)
            || (string) ($document['client_id'] ?? '') !== $clientId
            || ! is_array($document['redirect_uris'] ?? null)
            || $document['redirect_uris'] === []) {
            self::audit($clientId, 'cimd.invalid_document', 'schema_mismatch');

            return [null, 'schema_mismatch'];
        }

        foreach ((array) $document['redirect_uris'] as $uri) {
            if (! RedirectUri::wellFormed((string) $uri)) {
                self::audit($clientId, 'cimd.invalid_document', 'unsafe_redirect_uri');

                return [null, 'unsafe_redirect_uri'];
            }
        }

        // jwks_uri тоже сетевой адрес, который сервер будет запрашивать при
        // private_key_jwt: HTTPS и публичный хост проверяются до сохранения
        // клиента, чтобы CIMD-документ не стал SSRF-прокси.
        $jwksUri = $document['jwks_uri'] ?? null;
        if ($jwksUri !== null && $jwksUri !== '') {
            if (! is_string($jwksUri) || ! self::urlIsSafe($jwksUri)) {
                self::audit($clientId, 'cimd.invalid_document', 'unsafe_jwks_uri');

                return [null, 'unsafe_jwks_uri'];
            }
        }

        // Совместимость заявленных методов аутентификации клиента с теми,
        // что реально рекламирует сервер: none и private_key_jwt. Документ
        // обязан объявлять хотя бы один поддерживаемый метод — либо в списке
        // token_endpoint_auth_methods_supported, либо явно в
        // token_endpoint_auth_method.
        $methodsSupported = $document['token_endpoint_auth_methods_supported'] ?? null;
        $hasCompatible = false;
        if (is_array($methodsSupported)) {
            foreach ($methodsSupported as $m) {
                if (is_string($m) && self::serverSupports($m)) {
                    $hasCompatible = true;
                    break;
                }
            }
        }
        if (! $hasCompatible) {
            $claimedMethod = $document['token_endpoint_auth_method'] ?? null;
            if (is_string($claimedMethod) && self::serverSupports($claimedMethod)) {
                $hasCompatible = true;
            }
        }
        if (! $hasCompatible) {
            self::audit($clientId, 'cimd.invalid_document', 'auth_method_incompatible');

            return [null, 'auth_method_incompatible'];
        }
        if (isset($document['token_endpoint_auth_method'])
            && is_string($document['token_endpoint_auth_method'])
            && ! self::serverSupports($document['token_endpoint_auth_method'])) {
            self::audit($clientId, 'cimd.invalid_document', 'auth_method_incompatible');

            return [null, 'auth_method_incompatible'];
        }

        self::audit($clientId, 'cimd.loaded', 'ok');

        return [$document, null];
    }

    /**
     * SSRF-проверка хоста. Отсутствие проверяемого DNS блокирует запрос.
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
            return CimdNetworkPolicy::publicAddress($host);
        }

        return app(CimdNetworkPolicy::class)->addresses($host) !== [];
    }

    /**
     * Определить метод аутентификации клиента из CIMD-документа.
     * Возвращает один из поддерживаемых сервером методов, или 'none' если
     * документ не заявляет явно.
     */
    private static function resolveAuthMethod(array $document): string
    {
        $claimed = $document['token_endpoint_auth_method'] ?? null;
        if (is_string($claimed) && self::serverSupports($claimed)) {
            return $claimed;
        }

        // Если явный метод не задан, берём поддерживаемый из списка документа.
        // private_key_jwt приоритетнее none: клиент, объявивший его в списке,
        // не должен молча деградировать до публичного клиента.
        $supported = $document['token_endpoint_auth_methods_supported'] ?? null;
        if (is_array($supported)) {
            if (in_array(OAuthClientJwtAuthentication::METHOD, $supported, true)) {
                return OAuthClientJwtAuthentication::METHOD;
            }
            if (in_array('none', $supported, true)) {
                return 'none';
            }
        }

        return 'none';
    }

    /**
     * Сервер поддерживает ли метод аутентификации. Список совпадает с
     * token_endpoint_auth_methods_supported в метаданных сервера авторизации:
     * рекламировать и принимать client_secret_* в CIMD нельзя.
     */
    private static function serverSupports(string $method): bool
    {
        return in_array($method, ['none', OAuthClientJwtAuthentication::METHOD], true);
    }

    /** В журнал уходит только хэш client_id и код ошибки — без URL и секретов. */
    private static function audit(string $clientId, string $event, string $error): void
    {
        $details = ['result' => $event];
        // Успешная загрузка не пишет error="ok": иначе диагностика считала бы
        // её ошибкой (поиск по наличию поля error в журнале).
        if ($error !== '' && $error !== 'ok') {
            $details['error'] = $error;
        }
        OAuthAuditService::record($event, null, self::hash($clientId), $details, request());
    }
}
