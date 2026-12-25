<?php

declare(strict_types=1);

namespace Nabilet\Modules\OAuth\Support;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Nabilet\Modules\OAuth\Models\OAuthClient;

/**
 * Проверка client_assertion JWT (private_key_jwt) для CIMD-клиентов.
 *
 * JWT проверяется по JWKS из документа клиента:
 *   iss = client_id, sub = client_id, aud = URL token endpoint, exp не истёк.
 * Подпись RSA-RS256 проверяется публичным ключом из JWKS.
 *
 * Метаданные сервера обязаны отражать реальные supported-методы; см.
 * OAuthMetadataController::authorizationServer(). Пока сервер поддерживает
 * только none (и client_secret_post/basic для registered-клиентов), метод
 * private_key_jwt в метаданных не объявляется.
 */
final class OAuthClientJwtAuthentication
{
    public const METHOD = 'private_key_jwt';

    /**
     * @return array{valid: bool, error?: string}
     */
    public static function verify(OAuthClient $client, string $assertion, string $tokenEndpointUrl): array
    {
        if ($client->token_endpoint_auth_method !== self::METHOD) {
            return ['valid' => false, 'error' => 'client_assertion_not_expected'];
        }

        $jwksUri = (string) ($client->jwks_uri ?? '');
        if ($jwksUri === '') {
            return ['valid' => false, 'error' => 'jwks_uri_missing'];
        }

        try {
            $jwt = self::parse($assertion);
        } catch (\Throwable $e) {
            Log::debug('OAuth client_assertion parse failed', [
                'client_id_hash' => $client->client_id_hash,
                'error' => $e->getMessage(),
            ]);
            return ['valid' => false, 'error' => 'invalid_token'];
        }

        if (! is_array($jwt)) {
            return ['valid' => false, 'error' => 'invalid_token'];
        }

        $header = (array) $jwt['header'];
        $payload = (array) $jwt['payload'];
        $signature = (string) $jwt['signature'];

        if (! isset($header['alg']) || ($header['alg'] !== 'RS256')) {
            return ['valid' => false, 'error' => 'unsupported_alg'];
        }

        if (! self::validateClaims($payload, $client->client_id, $tokenEndpointUrl)) {
            return ['valid' => false, 'error' => 'invalid_claims'];
        }

        $jwks = self::jwksFromUri($jwksUri);
        $publicKeyPem = self::publicKeyPemFromJwks($jwks, $header['kid'] ?? null);
        if ($publicKeyPem === null) {
            return ['valid' => false, 'error' => 'key_resolution_failed'];
        }

        $key = openssl_pkey_get_public($publicKeyPem);
        if ($key === false) {
            Log::warning('OAuth client_assertion: invalid public key from JWKS', [
                'client_id_hash' => $client->client_id_hash,
            ]);
            return ['valid' => false, 'error' => 'key_resolution_failed'];
        }

        $signed = self::signedData($header, $payload);
        $ok = openssl_verify($signed, $signature, $key, OPENSSL_ALGO_SHA256) === 1;
        openssl_pkey_free($key);

        if (! $ok) {
            Log::debug('OAuth client_assertion signature verification failed', [
                'client_id_hash' => $client->client_id_hash,
            ]);
            return ['valid' => false, 'error' => 'invalid_signature'];
        }

        return ['valid' => true];
    }

    /**
     * Парсинг JWT: header.payload.signature, base64url-декoding.
     *
     * @return array{header: array<string, mixed>, payload: array<string, mixed>, signature: string}|null
     */
    private static function parse(string $jwt): ?array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return null;
        }

        [$headerB64, $payloadB64, $signatureB64] = $parts;

        $header = json_decode(self::base64urlDecode($headerB64), true);
        $payload = json_decode(self::base64urlDecode($payloadB64), true);
        $signature = self::base64urlDecode($signatureB64);

        if (! is_array($header) || ! is_array($payload) || $signature === '') {
            return null;
        }

        return [
            'header'    => $header,
            'payload'   => $payload,
            'signature' => $signature,
        ];
    }

    private static function base64urlDecode(string $data): string
    {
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
     * Валидация claims JWT.
     */
    private static function validateClaims(array $payload, string $clientId, string $tokenEndpointUrl): bool
    {
        if ((string) ($payload['iss'] ?? '') !== $clientId) {
            return false;
        }
        if ((string) ($payload['sub'] ?? '') !== $clientId) {
            return false;
        }
        if ((string) ($payload['aud'] ?? '') !== $tokenEndpointUrl) {
            return false;
        }
        $exp = (int) ($payload['exp'] ?? 0);
        if ($exp < time() - 30) {
            return false;
        }

        return true;
    }

    /**
     * Данные, которые подписаны в JWT (header.payload).
     */
    private static function signedData(array $header, array $payload): string
    {
        return self::base64urlEncode(json_encode($header, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
            . '.'
            . self::base64urlEncode(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    private static function base64urlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /**
     * Получить PEM-ключ из кешированного JWKS.
     */
    private static function publicKeyPemFromJwks(array $jwks, ?string $kid): ?string
    {
        $keys = (array) ($jwks['keys'] ?? null);
        if ($keys === []) {
            return null;
        }

        foreach ($keys as $key) {
            if (! is_array($key)) {
                continue;
            }
            if ($kid !== null && (string) ($key['kid'] ?? '') !== (string) $kid) {
                continue;
            }
            if ((string) ($key['kty'] ?? '') !== 'RSA') {
                continue;
            }
            if ((string) ($key['alg'] ?? '') !== 'RS256' && (string) ($key['use'] ?? '') !== 'sig' && $kid === null) {
                if ((string) ($key['alg'] ?? '') !== 'RS256' && (string) ($key['use'] ?? '') !== 'sig') {
                    continue;
                }
            }

            $pem = self::rsaPublicKeyPem((string) ($key['n'] ?? ''), (string) ($key['e'] ?? ''));
            if ($pem !== null) {
                return $pem;
            }
        }

        return null;
    }

    /**
     * Преобразование RSA JWK (n, e) в PEM-строку PUBLIC KEY.
     *
     * ASN.1 структура: SEQUENCE { SEQUENCE { INTEGER (n), INTEGER (e) } }
     * с заголовком SubjectPublicKeyInfo.
     */
    private static function rsaPublicKeyPem(string $nB64url, string $eB64url): ?string
    {
        $n = self::base64urlDecode($nB64url);
        $e = self::base64urlDecode($eB64url);
        if ($n === '' || $e === '') {
            return null;
        }

        $nHex = bin2hex($n);
        $eHex = bin2hex($e);

        // ASN.1 INTEGER: 0x02 + length + big-endian bytes.
        // Если старший бит — 1, добавляем 0x00 для положительности.
        $nEnc = self::asn1Integer($nHex);
        $eEnc = self::asn1Integer($eHex);

        // RSAPublicKey: SEQUENCE { INTEGER n, INTEGER e }
        $rsapub = chr(0x30) . self::derLength(strlen($nEnc) + strlen($eEnc)) . $nEnc . $eEnc;

        // SubjectPublicKeyInfo: SEQUENCE {
        //   SEQUENCE { OID rsaEncryption (1.2.840.113549.1.1.1), NULL },
        //   BIT STRING (unused bit + RSAPublicKey DER)
        // }
        $algorithm = chr(0x30) . self::derLength(
            strlen(chr(0x06) . self::derLength(15) . chr(0x2a) . chr(0x86) . chr(0x48) . chr(0x86) . chr(0xf7) . chr(0x0d) . chr(0x01) . chr(0x01) . chr(0x0b)) +
            strlen(chr(0x05) . chr(0x00))
        ) .
            chr(0x06) . self::derLength(15) . chr(0x2a) . chr(0x86) . chr(0x48) . chr(0x86) . chr(0xf7) . chr(0x0d) . chr(0x01) . chr(0x01) . chr(0x0b) .
            chr(0x05) . chr(0x00);

        $bitString = chr(0x03) . self::derLength(strlen($rsapub) + 1) . chr(0x00) . $rsapub;
        $subjectPublicKeyInfo = chr(0x30) . self::derLength(strlen($algorithm) + strlen($bitString)) . $algorithm . $bitString;

        $pem = '-----BEGIN PUBLIC KEY-----' . "\n"
            . wordwrap(base64_encode($subjectPublicKeyInfo), 64, "\n", true) . "\n"
            . '-----END PUBLIC KEY-----' . "\n";

        return $pem;
    }

    /**
     * ASN.1 INTEGER кодирование из hex-строки.
     */
    private static function asn1Integer(string $hex): string
    {
        $bytes = hex2bin($hex);
        if ($bytes === false) {
            return '';
        }

        // Если старший бит установлен — добавляем 0x00 для положительности.
        if (ord($bytes[0]) & 0x80) {
            $bytes = chr(0x00) . $bytes;
        }

        $intBytes = $bytes;
        $len = strlen($intBytes);
        if ($len === 0) {
            $intBytes = chr(0x00);
            $len = 1;
        }

        return chr(0x02) . chr($len) . $intBytes;
    }

    /**
     * DER length encoding (primitive, short form для length < 128).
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
     * Загрузить JWKS из кеша или сети. Возвращает массив документа.
     *
     * @return array<string, mixed>
     */
    private static function jwksFromUri(string $jwksUri): array
    {
        $cacheKey = 'oauth_jwks_' . sha1($jwksUri);

        $cached = cache()->get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $response = Http::timeout(5)->get($jwksUri);
            if (! $response->successful()) {
                Log::warning('OAuth JWKS fetch failed', [
                    'jwks_uri' => $jwksUri,
                    'status'   => $response->status(),
                ]);
                return [];
            }

            $jwks = $response->json();
            if (! is_array($jwks) || empty($jwks['keys'] ?? null)) {
                Log::warning('OAuth invalid JWKS document', [
                    'jwks_uri' => $jwksUri,
                ]);
                return [];
            }

            cache()->put($cacheKey, $jwks, 3600);

            return $jwks;
        } catch (\Throwable $e) {
            Log::warning('OAuth JWKS network error', [
                'jwks_uri' => $jwksUri,
                'error'    => $e->getMessage(),
            ]);
            return [];
        }
    }
}
