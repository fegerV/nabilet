<?php

declare(strict_types=1);

namespace Nabilet\Modules\OAuth\Support;

use Illuminate\Support\Facades\Log;
use Nabilet\Core\Support\Sha256Hex;
use Nabilet\Modules\OAuth\Models\OAuthClient;

/**
 * Проверка client_assertion JWT (private_key_jwt) для CIMD-клиентов.
 *
 * JWT проверяется по JWKS из документа клиента (RFC 7523, RFC 8725):
 *   alg = RS256, iss = sub = client_id, aud = issuer сервера авторизации
 *   (RFC 10070, единственная аудитория), exp не истёк и не дальше 1 часа,
 *   nbf/iat не в будущем, jti одноразовый.
 * Подпись проверяется публичным ключом из JWKS (n, e → SubjectPublicKeyInfo).
 *
 * Каждый отказ возвращает машинный код причины (`error`), пригодный для
 * диагностики: client_assertion_not_expected, jwks_uri_missing, invalid_token,
 * unsupported_alg, claims_*, jwks_unavailable, kid_missing, key_not_found,
 * key_import_failed, invalid_signature, signature_verification_error,
 * replayed_jti.
 */
final class OAuthClientJwtAuthentication
{
    public const METHOD = 'private_key_jwt';

    private const ALLOWED_ALG = 'RS256';
    private const CLOCK_SKEW = 30;
    private const MAX_ASSERTION_LIFETIME = 3600;

    /**
     * @return array{valid: bool, reason?: string}
     */
    public static function verify(OAuthClient $client, string $assertion, string $issuer): array
    {
        if ($client->token_endpoint_auth_method !== self::METHOD) {
            return self::reject('client_assertion_not_expected');
        }

        $jwksUri = trim((string) ($client->jwks_uri ?? ''));
        if ($jwksUri === '') {
            return self::reject('jwks_uri_missing');
        }
        if (! OAuthRemoteJsonFetcher::isSafeHttpsUrl($jwksUri)) {
            return self::reject('jwks_uri_unsafe');
        }

        $jwt = self::parse($assertion);
        if ($jwt === null) {
            return self::reject('invalid_token');
        }

        $header = $jwt['header'];
        $payload = $jwt['payload'];
        $signature = $jwt['signature'];
        $signingInput = $jwt['header_b64'] . '.' . $jwt['payload_b64'];

        $alg = is_string($header['alg'] ?? null) ? $header['alg'] : '';
        if (! hash_equals(self::ALLOWED_ALG, $alg)) {
            return self::reject('unsupported_alg');
        }
        // RFC 7515 §4.1.11: непонятные критические расширения заголовка
        // (например b64=false) должны приводить к отказу, а не игнорироваться.
        if (array_key_exists('crit', $header)) {
            return self::reject('unsupported_crit');
        }

        $now = time();
        $claimError = self::claimError($payload, (string) $client->client_id, $issuer, $now);
        if ($claimError !== null) {
            return self::reject($claimError);
        }

        // JWKS-адрес тоже сетевой: до запроса проверяем публичность хоста,
        // как для CIMD-документа (защита от SSRF).
        if (! OAuthRemoteJsonFetcher::isPublicHttpsUrl($jwksUri)) {
            return self::reject('jwks_uri_unsafe');
        }

        $jwks = self::jwksFromUri($jwksUri);
        if ($jwks === []) {
            return self::reject('jwks_unavailable');
        }

        $kid = is_string($header['kid'] ?? null) ? $header['kid'] : '';
        if ($kid === '') {
            return self::reject('kid_missing');
        }

        $publicKeyPem = self::publicKeyPemFromJwks($jwks, $kid);
        if ($publicKeyPem === null) {
            // Ротация JWKS: новый kid может появиться до истечения кеша.
            // Перезагружаем документ один раз в обход кеша и ищем ключ снова.
            $jwks = self::jwksFromUri($jwksUri, true);
            if ($jwks === []) {
                return self::reject('jwks_unavailable');
            }
            $publicKeyPem = self::publicKeyPemFromJwks($jwks, $kid);
        }
        if ($publicKeyPem === null) {
            return self::reject('key_not_found');
        }

        $key = openssl_pkey_get_public($publicKeyPem);
        if ($key === false) {
            return self::reject('key_import_failed');
        }

        // Проверяем ровно те байты, которые подписал клиент. Пересборка
        // header/payload через json_encode ломала валидные assertion от
        // JOSE-библиотек: другой порядок ключей, пробелы или экранирование
        // слэшей дают иной signing input при той же подписи.
        $ok = openssl_verify($signingInput, $signature, $key, OPENSSL_ALGO_SHA256);
        if ($ok === 0) {
            return self::reject('invalid_signature');
        }
        if ($ok !== 1) {
            return self::reject('signature_verification_error');
        }

        // Защита от повтора: jti принимается один раз на время жизни assertion.
        // Проверка выполняется только после проверки подписи, иначе чужой
        // невалидный JWT мог бы «сжечь» jti настоящего клиента.
        if (! self::consumeJti($client, (string) $payload['jti'], (int) $payload['exp'], $now)) {
            return self::reject('replayed_jti');
        }

        return ['valid' => true];
    }

    /**
     * @return array{valid: false, reason: string}
     */
    private static function reject(string $code): array
    {
        Log::debug('OAuth client_assertion rejected', ['reason' => $code]);

        return ['valid' => false, 'reason' => $code];
    }

    /**
     * Одноразовый jti в кеше. Возвращает false, если jti уже использован.
     */
    private static function consumeJti(OAuthClient $client, string $jti, int $exp, int $now): bool
    {
        if ($jti === '') {
            return false;
        }

        $ttl = max(60, $exp - $now + self::CLOCK_SKEW);
        $key = 'oauth_client_assertion_jti_' . Sha256Hex::of((string) $client->client_id_hash . "\0" . $jti);

        return (bool) cache()->add($key, 1, $ttl);
    }

    /**
     * Парсинг JWT: header.payload.signature, base64url-декодирование.
     *
     * @return array{header: array<string, mixed>, payload: array<string, mixed>, signature: string, header_b64: string, payload_b64: string}|null
     */
    private static function parse(string $jwt): ?array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return null;
        }

        [$headerB64, $payloadB64, $signatureB64] = $parts;
        if ($headerB64 === '' || $payloadB64 === '' || $signatureB64 === '') {
            return null;
        }

        $headerJson = self::base64urlDecode($headerB64);
        $payloadJson = self::base64urlDecode($payloadB64);
        $signature = self::base64urlDecode($signatureB64);
        if ($headerJson === '' || $payloadJson === '' || $signature === '') {
            return null;
        }

        $header = json_decode($headerJson, true);
        $payload = json_decode($payloadJson, true);
        if (! is_array($header) || ! is_array($payload)) {
            return null;
        }

        /** @var array<string, mixed> $header */
        /** @var array<string, mixed> $payload */
        return [
            'header'      => $header,
            'payload'     => $payload,
            'signature'   => $signature,
            'header_b64'  => $headerB64,
            'payload_b64' => $payloadB64,
        ];
    }

    private static function base64urlDecode(string $data): string
    {
        // RFC 7515: base64url без padding и посторонних символов. Строгая
        // проверка не даёт принять «почти валидный» сегмент с '=', '+' или
        // пробелами, который стандартный base64_decode молча проигнорирует.
        if ($data === '' || preg_match('/^[A-Za-z0-9_-]+$/', $data) !== 1) {
            return '';
        }
        $base64 = strtr($data, '-_', '+/');
        $pad = (4 - (strlen($base64) % 4)) % 4;
        $base64 .= str_repeat('=', $pad);

        $decoded = base64_decode($base64, true);
        if ($decoded === false) {
            return '';
        }

        return $decoded;
    }

    /**
     * Валидация claims JWT. Возвращает код ошибки или null.
     *
     * @param array<string, mixed> $payload
     */
    private static function claimError(array $payload, string $clientId, string $issuer, int $now): ?string
    {
        if (($payload['iss'] ?? null) !== $clientId) {
            return 'claims_iss_mismatch';
        }
        if (($payload['sub'] ?? null) !== $clientId) {
            return 'claims_sub_mismatch';
        }

        // RFC 10070: audience — идентификатор issuer сервера авторизации.
        // Допускается строка issuer или массив ровно из одного issuer;
        // token endpoint и несколько аудиторий отклоняются.
        $aud = $payload['aud'] ?? null;
        $audOk = $aud === $issuer
            || (is_array($aud) && array_is_list($aud) && count($aud) === 1 && $aud[0] === $issuer);
        if (! $audOk) {
            return 'claims_aud_mismatch';
        }

        $expAt = self::numericClaim($payload['exp'] ?? null);
        if ($expAt === null) {
            return 'claims_exp_missing';
        }
        if ($expAt <= $now - self::CLOCK_SKEW) {
            return 'claims_expired';
        }
        if ($expAt > $now + self::MAX_ASSERTION_LIFETIME) {
            return 'claims_exp_too_long';
        }

        $nbf = self::numericClaim($payload['nbf'] ?? null);
        if ($nbf !== null && $nbf > $now + self::CLOCK_SKEW) {
            return 'claims_nbf_future';
        }

        $iat = self::numericClaim($payload['iat'] ?? null);
        if ($iat !== null && $iat > $now + self::CLOCK_SKEW) {
            return 'claims_iat_future';
        }

        $jti = $payload['jti'] ?? null;
        if (! is_string($jti) || $jti === '') {
            return 'claims_jti_missing';
        }

        return null;
    }

    /**
     * NumericDate claim: int или строка из цифр. Иные типы не принимаются
     * (иначе nbf/iat строкой «9999999999» молча игнорировались бы).
     */
    private static function numericClaim(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        return null;
    }

    /**
     * Получить PEM-ключ из JWKS по kid.
     *
     * @param array<string, mixed> $jwks
     */
    private static function publicKeyPemFromJwks(array $jwks, string $kid): ?string
    {
        $keys = (array) ($jwks['keys'] ?? []);
        if ($keys === []) {
            return null;
        }

        foreach ($keys as $key) {
            if (! is_array($key)) {
                continue;
            }
            if ((string) ($key['kid'] ?? '') !== $kid) {
                continue;
            }
            if ((string) ($key['kty'] ?? '') !== 'RSA') {
                continue;
            }
            if (isset($key['alg']) && (string) $key['alg'] !== self::ALLOWED_ALG) {
                continue;
            }
            if (isset($key['use']) && (string) $key['use'] !== 'sig') {
                continue;
            }

            return self::rsaPublicKeyPem((string) ($key['n'] ?? ''), (string) ($key['e'] ?? ''));
        }

        return null;
    }

    /**
     * Преобразование RSA JWK (n, e) в PEM PUBLIC KEY (SubjectPublicKeyInfo).
     *
     * SPKI ::= SEQUENCE {
     *   AlgorithmIdentifier ::= SEQUENCE { OID rsaEncryption, NULL },
     *   BIT STRING ::= 0x00 || RSAPublicKey
     * }
     * RSAPublicKey ::= SEQUENCE { INTEGER n, INTEGER e }
     */
    private static function rsaPublicKeyPem(string $nB64url, string $eB64url): ?string
    {
        $n = ltrim(self::base64urlDecode($nB64url), "\x00");
        $e = ltrim(self::base64urlDecode($eB64url), "\x00");
        if ($n === '' || $e === '') {
            return null;
        }

        $rsaPublicKey = self::derSequence(self::asn1Integer($n) . self::asn1Integer($e));

        // OID 1.2.840.113549.1.1.1 (rsaEncryption): 2a 86 48 86 f7 0d 01 01 01.
        $rsaOid = chr(0x06) . self::derLength(9) . "\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01";
        $algorithm = self::derSequence($rsaOid . chr(0x05) . chr(0x00));

        $bitString = chr(0x03) . self::derLength(strlen($rsaPublicKey) + 1) . chr(0x00) . $rsaPublicKey;
        $spki = self::derSequence($algorithm . $bitString);

        return '-----BEGIN PUBLIC KEY-----' . "\n"
            . wordwrap(base64_encode($spki), 64, "\n", true) . "\n"
            . '-----END PUBLIC KEY-----' . "\n";
    }

    private static function derSequence(string $content): string
    {
        return chr(0x30) . self::derLength(strlen($content)) . $content;
    }

    /**
     * ASN.1 INTEGER из беззнаковых big-endian байтов.
     */
    private static function asn1Integer(string $bytes): string
    {
        if (ord($bytes[0]) & 0x80) {
            $bytes = chr(0x00) . $bytes;
        }

        return chr(0x02) . self::derLength(strlen($bytes)) . $bytes;
    }

    /**
     * DER length encoding: short form для length < 128, иначе длинная форма.
     */
    private static function derLength(int $length): string
    {
        if ($length < 128) {
            return chr($length);
        }

        $lenBytes = '';
        $tmp = $length;
        while ($tmp > 0) {
            $lenBytes = chr($tmp & 0xff) . $lenBytes;
            $tmp >>= 8;
        }

        return chr(0x80 | strlen($lenBytes)) . $lenBytes;
    }

    /**
     * Загрузить JWKS из кеша или сети через единый защищённый загрузчик
     * (те же SSRF-проверки, закрепление IP и лимиты, что у CIMD).
     *
     * @return array<string, mixed>
     */
    private static function jwksFromUri(string $jwksUri, bool $forceRefresh = false): array
    {
        $cacheKey = 'oauth_jwks_' . sha1($jwksUri);

        if (! $forceRefresh) {
            $cached = cache()->get($cacheKey);
            if (is_array($cached)) {
                /** @var array<string, mixed> $cached */
                return $cached;
            }
        }

        $result = OAuthRemoteJsonFetcher::fetchJson(
            $jwksUri,
            (int) config('oauth.jwks_max_bytes', 65536),
            (int) config('oauth.jwks_timeout_seconds', 5),
            'NABILET-OAuth-JWKS/1.0',
        );
        if (! $result['ok']) {
            Log::warning('OAuth JWKS fetch failed', [
                'reason' => $result['reason'] ?? 'unknown',
            ]);

            return [];
        }

        $jwks = $result['json'] ?? [];
        if (! is_array($jwks['keys'] ?? null) || $jwks['keys'] === []) {
            Log::warning('OAuth invalid JWKS document');

            return [];
        }

        /** @var array<string, mixed> $jwks */
        cache()->put($cacheKey, $jwks, 3600);

        return $jwks;
    }
}
