<?php

declare(strict_types=1);

namespace Tests\Feature\OAuth;

use Illuminate\Support\Facades\Http;
use Nabilet\Modules\OAuth\Models\OAuthClient;
use Nabilet\Modules\OAuth\Support\CimdNetworkPolicy;
use Nabilet\Modules\OAuth\Support\OAuthClientJwtAuthentication;
use Tests\TestCase;

/**
 * Изолированные криптографические тесты private_key_jwt (client_assertion):
 * JWK → PEM (DER/SPKI), импорт через OpenSSL, проверка подписи, claims,
 * kid, срока действия, audience и одноразовости jti.
 */
final class OAuthClientJwtAuthenticationTest extends TestCase
{
    private const CLIENT_ID = 'https://chatgpt.test/oauth/client.json';
    private const JWKS_URI = 'https://chatgpt.test/oauth/jwks.json';
    private const ISSUER = 'https://test.example';
    private const KID = 'test-kid';

    /** @var array{private: \OpenSSLAsymmetricKey, public: string, n: string, e: string} */
    private array $keys;

    protected function setUp(): void
    {
        parent::setUp();
        cache()->flush();
        // JWKS-загрузчик проверяет публичность хоста через DNS; в тестах
        // сеть не используется.
        $this->app->instance(CimdNetworkPolicy::class, new class extends CimdNetworkPolicy {
            public function addresses(string $host): array
            {
                $host = strtolower(trim($host, '[]'));
                if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
                    return parent::addresses($host);
                }

                return str_ends_with($host, '.invalid') ? [] : ['93.184.216.34'];
            }
        });

        $key = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        $this->assertNotFalse($key, 'openssl_pkey_new должен создать RSA-ключ');
        $details = openssl_pkey_get_details($key);
        $this->assertIsArray($details);
        $this->assertArrayHasKey('rsa', $details);
        $this->assertIsString($details['key']);

        $this->keys = [
            'private' => $key,
            'public'  => $details['key'],
            'n'       => $details['rsa']['n'],
            'e'       => $details['rsa']['e'],
        ];
    }

    public function test_jwk_roundtrip_produces_importable_pem_and_verifies_signature(): void
    {
        $this->fakeJwks();
        $assertion = $this->assertion();

        // Прямая проверка преобразования JWK → PEM: DER совпадает с нативным
        // SPKI от OpenSSL, ключ импортируется, параметры n и e совпадают.
        $method = new \ReflectionMethod(OAuthClientJwtAuthentication::class, 'rsaPublicKeyPem');
        $method->setAccessible(true);
        $derivedPem = $method->invoke(
            null,
            self::base64urlEncode($this->keys['n']),
            self::base64urlEncode($this->keys['e']),
        );
        $this->assertIsString($derivedPem);
        $this->assertSame($this->pemBody($this->keys['public']), $this->pemBody($derivedPem), 'SPKI DER должен побайтно совпадать с OpenSSL');

        $imported = openssl_pkey_get_public($derivedPem);
        $this->assertNotFalse($imported, 'openssl_pkey_get_public должен импортировать восстановленный PEM');
        $importedDetails = openssl_pkey_get_details($imported);
        $this->assertIsArray($importedDetails);
        $this->assertArrayHasKey('rsa', $importedDetails);
        $this->assertSame($this->keys['n'], $importedDetails['rsa']['n']);
        $this->assertSame($this->keys['e'], $importedDetails['rsa']['e']);

        $result = OAuthClientJwtAuthentication::verify($this->client(), $assertion, self::ISSUER);
        $this->assertTrue($result['valid'], (string) ($result['reason'] ?? ''));
    }

    public function test_leading_zero_in_jwk_modulus_is_accepted(): void
    {
        $this->fakeJwks([
            'n' => self::base64urlEncode("\x00" . $this->keys['n']),
        ]);

        $result = OAuthClientJwtAuthentication::verify($this->client(), $this->assertion(), self::ISSUER);
        $this->assertTrue($result['valid'], (string) ($result['reason'] ?? ''));
    }

    public function test_invalid_signature_is_rejected(): void
    {
        $this->fakeJwks();
        $assertion = $this->assertion();
        $parts = explode('.', $assertion);
        $signature = self::base64urlDecode($parts[2]);
        $signature[0] = chr(ord($signature[0]) ^ 0xff);
        $tampered = $parts[0] . '.' . $parts[1] . '.' . self::base64urlEncode($signature);

        $result = OAuthClientJwtAuthentication::verify($this->client(), $tampered, self::ISSUER);
        $this->assertFalse($result['valid']);
        $this->assertSame('invalid_signature', $result['reason'] ?? null);
    }

    public function test_wrong_kid_is_rejected(): void
    {
        $this->fakeJwks();

        $result = OAuthClientJwtAuthentication::verify(
            $this->client(),
            $this->assertion(['kid' => 'another-kid']),
            self::ISSUER,
        );
        $this->assertFalse($result['valid']);
        $this->assertSame('key_not_found', $result['reason'] ?? null);
    }

    public function test_expired_jwt_is_rejected(): void
    {
        $this->fakeJwks();

        $result = OAuthClientJwtAuthentication::verify(
            $this->client(),
            $this->assertion([], ['exp' => time() - 120]),
            self::ISSUER,
        );
        $this->assertFalse($result['valid']);
        $this->assertSame('claims_expired', $result['reason'] ?? null);
    }

    public function test_wrong_audience_is_rejected(): void
    {
        $this->fakeJwks();

        $result = OAuthClientJwtAuthentication::verify(
            $this->client(),
            $this->assertion([], ['aud' => 'https://other.example/oauth/token']),
            self::ISSUER,
        );
        $this->assertFalse($result['valid']);
        $this->assertSame('claims_aud_mismatch', $result['reason'] ?? null);
    }

    public function test_audience_is_issuer_only_and_token_endpoint_or_multiple_audiences_are_rejected(): void
    {
        $this->fakeJwks();

        // RFC 10070: аудитория — issuer, а не URL token endpoint.
        $tokenEndpoint = OAuthClientJwtAuthentication::verify(
            $this->client(),
            $this->assertion([], ['aud' => self::ISSUER . '/oauth/token']),
            self::ISSUER,
        );
        $this->assertFalse($tokenEndpoint['valid']);
        $this->assertSame('claims_aud_mismatch', $tokenEndpoint['reason'] ?? null);

        $multiple = OAuthClientJwtAuthentication::verify(
            $this->client(),
            $this->assertion([], ['aud' => ['https://other.example', self::ISSUER]]),
            self::ISSUER,
        );
        $this->assertFalse($multiple['valid']);
        $this->assertSame('claims_aud_mismatch', $multiple['reason'] ?? null);

        $single = OAuthClientJwtAuthentication::verify(
            $this->client(),
            $this->assertion([], ['aud' => [self::ISSUER]]),
            self::ISSUER,
        );
        $this->assertTrue($single['valid'], (string) ($single['reason'] ?? ''));
    }

    public function test_wrong_issuer_and_subject_are_rejected(): void
    {
        $this->fakeJwks();

        $iss = OAuthClientJwtAuthentication::verify(
            $this->client(),
            $this->assertion([], ['iss' => 'https://evil.example/client.json']),
            self::ISSUER,
        );
        $this->assertFalse($iss['valid']);
        $this->assertSame('claims_iss_mismatch', $iss['reason'] ?? null);

        $sub = OAuthClientJwtAuthentication::verify(
            $this->client(),
            $this->assertion([], ['sub' => 'https://evil.example/client.json']),
            self::ISSUER,
        );
        $this->assertFalse($sub['valid']);
        $this->assertSame('claims_sub_mismatch', $sub['reason'] ?? null);
    }

    public function test_unsupported_algorithm_is_rejected(): void
    {
        $this->fakeJwks();

        $result = OAuthClientJwtAuthentication::verify(
            $this->client(),
            $this->assertion(['alg' => 'HS256']),
            self::ISSUER,
        );
        $this->assertFalse($result['valid']);
        $this->assertSame('unsupported_alg', $result['reason'] ?? null);
    }

    public function test_missing_jti_and_future_iat_are_rejected(): void
    {
        $this->fakeJwks();

        $noJti = OAuthClientJwtAuthentication::verify(
            $this->client(),
            $this->assertion([], ['jti' => null]),
            self::ISSUER,
        );
        $this->assertFalse($noJti['valid']);
        $this->assertSame('claims_jti_missing', $noJti['reason'] ?? null);

        $future = OAuthClientJwtAuthentication::verify(
            $this->client(),
            $this->assertion([], ['iat' => time() + 600]),
            self::ISSUER,
        );
        $this->assertFalse($future['valid']);
        $this->assertSame('claims_iat_future', $future['reason'] ?? null);
    }

    public function test_replayed_jti_is_rejected(): void
    {
        $this->fakeJwks();
        $assertion = $this->assertion();

        $first = OAuthClientJwtAuthentication::verify($this->client(), $assertion, self::ISSUER);
        $this->assertTrue($first['valid'], (string) ($first['reason'] ?? ''));

        $second = OAuthClientJwtAuthentication::verify($this->client(), $assertion, self::ISSUER);
        $this->assertFalse($second['valid']);
        $this->assertSame('replayed_jti', $second['reason'] ?? null);
    }

    public function test_invalid_signature_does_not_consume_jti(): void
    {
        $this->fakeJwks();
        $assertion = $this->assertion();
        $parts = explode('.', $assertion);
        $bad = $parts[0] . '.' . $parts[1] . '.' . self::base64urlEncode(str_repeat("\x01", 256));

        $rejected = OAuthClientJwtAuthentication::verify($this->client(), $bad, self::ISSUER);
        $this->assertFalse($rejected['valid']);

        $valid = OAuthClientJwtAuthentication::verify($this->client(), $assertion, self::ISSUER);
        $this->assertTrue($valid['valid'], (string) ($valid['reason'] ?? ''));
    }

    public function test_unavailable_jwks_is_rejected(): void
    {
        Http::fake([self::JWKS_URI => Http::response('unavailable', 503)]);

        $result = OAuthClientJwtAuthentication::verify($this->client(), $this->assertion(), self::ISSUER);
        $this->assertFalse($result['valid']);
        $this->assertSame('jwks_unavailable', $result['reason'] ?? null);
    }

    public function test_missing_jwks_uri_is_rejected(): void
    {
        $result = OAuthClientJwtAuthentication::verify(
            $this->client(''),
            $this->assertion(),
            self::ISSUER,
        );
        $this->assertFalse($result['valid']);
        $this->assertSame('jwks_uri_missing', $result['reason'] ?? null);
    }

    public function test_non_https_jwks_uri_is_rejected_without_network_call(): void
    {
        Http::fake();

        $result = OAuthClientJwtAuthentication::verify(
            $this->client('http://chatgpt.test/oauth/jwks.json'),
            $this->assertion(),
            self::ISSUER,
        );
        $this->assertFalse($result['valid']);
        $this->assertSame('jwks_uri_unsafe', $result['reason'] ?? null);
        Http::assertNothingSent();
    }

    public function test_jwks_uri_on_private_or_unresolvable_host_is_rejected_without_network_call(): void
    {
        Http::fake();

        foreach (['https://127.0.0.1/jwks.json', 'https://169.254.169.254/jwks.json', 'https://unresolvable.invalid/jwks.json'] as $uri) {
            $result = OAuthClientJwtAuthentication::verify(
                $this->client($uri),
                $this->assertion(),
                self::ISSUER,
            );
            $this->assertFalse($result['valid'], $uri);
            $this->assertSame('jwks_uri_unsafe', $result['reason'] ?? null, $uri);
        }
        Http::assertNothingSent();
    }

    public function test_signing_input_uses_exact_base64url_segments_with_nonstandard_json(): void
    {
        $this->fakeJwks();
        $now = time();

        // JOSE-библиотеки сериализуют JSON по-своему: другой порядок ключей,
        // пробелы, переводы строк и экранированные слэши. Пересборка
        // header/payload через json_encode давала другой signing input и
        // ложный invalid_signature — проверяем ровно исходные сегменты.
        $headerJson = "{\n  \"typ\": \"JWT\", \"alg\": \"RS256\", \"kid\": \"test-kid\"\n}";
        $payloadJson = '{"iss":' . json_encode(self::CLIENT_ID, JSON_UNESCAPED_SLASHES) . ','
            . '"aud":' . json_encode(self::ISSUER) . ','
            . '"exp":' . ($now + 300) . ','
            . '"sub":' . json_encode(self::CLIENT_ID, JSON_UNESCAPED_SLASHES) . ','
            . '"jti":"nonstandard-json-jti",'
            . '"iat":' . $now . '}';
        $signed = self::base64urlEncode($headerJson) . '.' . self::base64urlEncode($payloadJson);
        $signature = '';
        $this->assertTrue(openssl_sign($signed, $signature, $this->keys['private'], OPENSSL_ALGO_SHA256));
        $assertion = $signed . '.' . self::base64urlEncode($signature);

        $result = OAuthClientJwtAuthentication::verify($this->client(), $assertion, self::ISSUER);
        $this->assertTrue($result['valid'], (string) ($result['reason'] ?? ''));
    }

    public function test_signature_from_another_rsa_key_is_rejected(): void
    {
        $other = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        $this->assertNotFalse($other);
        $otherDetails = openssl_pkey_get_details($other);
        $this->assertIsArray($otherDetails);
        $this->assertArrayHasKey('rsa', $otherDetails);

        // JWKS содержит чужой ключ с тем же kid: подпись не сойдётся.
        $this->fakeJwks([
            'n' => self::base64urlEncode($otherDetails['rsa']['n']),
            'e' => self::base64urlEncode($otherDetails['rsa']['e']),
        ]);

        $result = OAuthClientJwtAuthentication::verify($this->client(), $this->assertion(), self::ISSUER);
        $this->assertFalse($result['valid']);
        $this->assertSame('invalid_signature', $result['reason'] ?? null);
    }

    public function test_padded_or_non_base64url_segments_are_rejected(): void
    {
        $this->fakeJwks();
        $assertion = $this->assertion();
        [$header, $payload, $signature] = explode('.', $assertion);

        foreach ([
            $header . '=.' . $payload . '.' . $signature,
            $header . '.' . $payload . '=.' . $signature,
            $header . '.' . $payload . '.' . $signature . '=',
            $header . '.' . $payload . '.' . str_replace('-', '+', $signature),
            ' ' . $header . '.' . $payload . '.' . $signature,
        ] as $malformed) {
            $result = OAuthClientJwtAuthentication::verify($this->client(), $malformed, self::ISSUER);
            $this->assertFalse($result['valid'], 'Должен быть отклонён: ' . substr($malformed, 0, 24));
            $this->assertSame('invalid_token', $result['reason'] ?? null);
        }
    }

    public function test_future_nbf_and_iat_as_numeric_strings_are_rejected(): void
    {
        $this->fakeJwks();
        $future = (string) (time() + 600);

        $nbf = OAuthClientJwtAuthentication::verify(
            $this->client(),
            $this->assertion([], ['nbf' => $future]),
            self::ISSUER,
        );
        $this->assertFalse($nbf['valid']);
        $this->assertSame('claims_nbf_future', $nbf['reason'] ?? null);

        $iat = OAuthClientJwtAuthentication::verify(
            $this->client(),
            $this->assertion([], ['iat' => $future]),
            self::ISSUER,
        );
        $this->assertFalse($iat['valid']);
        $this->assertSame('claims_iat_future', $iat['reason'] ?? null);
    }

    public function test_exp_too_far_in_future_and_missing_exp_are_rejected(): void
    {
        $this->fakeJwks();

        $tooLong = OAuthClientJwtAuthentication::verify(
            $this->client(),
            $this->assertion([], ['exp' => time() + 7200]),
            self::ISSUER,
        );
        $this->assertFalse($tooLong['valid']);
        $this->assertSame('claims_exp_too_long', $tooLong['reason'] ?? null);

        $missing = OAuthClientJwtAuthentication::verify(
            $this->client(),
            $this->assertion([], ['exp' => null]),
            self::ISSUER,
        );
        $this->assertFalse($missing['valid']);
        $this->assertSame('claims_exp_missing', $missing['reason'] ?? null);
    }

    public function test_unsupported_critical_header_extension_is_rejected(): void
    {
        $this->fakeJwks();

        $result = OAuthClientJwtAuthentication::verify(
            $this->client(),
            $this->assertion(['crit' => ['b64'], 'b64' => false]),
            self::ISSUER,
        );
        $this->assertFalse($result['valid']);
        $this->assertSame('unsupported_crit', $result['reason'] ?? null);
    }

    public function test_der_length_and_asn1_integer_boundaries(): void
    {
        $length = new \ReflectionMethod(OAuthClientJwtAuthentication::class, 'derLength');
        $length->setAccessible(true);
        $this->assertSame("\x7f", $length->invoke(null, 127));
        $this->assertSame("\x81\x80", $length->invoke(null, 128));
        $this->assertSame("\x81\xff", $length->invoke(null, 255));
        $this->assertSame("\x82\x01\x00", $length->invoke(null, 256));
        $this->assertSame("\x82\x01\x01", $length->invoke(null, 257));

        $integer = new \ReflectionMethod(OAuthClientJwtAuthentication::class, 'asn1Integer');
        $integer->setAccessible(true);
        // Положительное число без старшего бита — без лишнего нуля.
        $this->assertSame("\x02\x02\x01\x00", $integer->invoke(null, "\x01\x00"));
        // Старший бит установлен (как у 2048-битного RSA modulus) — DER
        // требует ведущий 0x00, иначе INTEGER трактуется как отрицательный.
        $this->assertSame("\x02\x03\x00\x80\x01", $integer->invoke(null, "\x80\x01"));
        // Длина содержимого 128+ байт кодируется длинной формой.
        $long = $integer->invoke(null, str_repeat("\x7f", 200));
        $this->assertSame("\x02\x81\xc8", substr((string) $long, 0, 3));
    }

    public function test_jwks_rotation_with_new_kid_force_refreshes_cache(): void
    {
        $old = [
            'kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig', 'kid' => self::KID,
            'n' => self::base64urlEncode($this->keys['n']),
            'e' => self::base64urlEncode($this->keys['e']),
        ];
        $rotatedKey = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        $this->assertNotFalse($rotatedKey);
        $rotatedDetails = openssl_pkey_get_details($rotatedKey);
        $this->assertIsArray($rotatedDetails);
        $this->assertArrayHasKey('rsa', $rotatedDetails);
        $rotated = [
            'kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig', 'kid' => 'rotated-kid',
            'n' => self::base64urlEncode($rotatedDetails['rsa']['n']),
            'e' => self::base64urlEncode($rotatedDetails['rsa']['e']),
        ];

        Http::fakeSequence()
            ->push(['keys' => [$old]])
            ->push(['keys' => [$old, $rotated]]);

        $first = OAuthClientJwtAuthentication::verify($this->client(), $this->assertion(), self::ISSUER);
        $this->assertTrue($first['valid'], (string) ($first['reason'] ?? ''));

        // Новый kid появляется до истечения кеша: документ перезагружается.
        $second = OAuthClientJwtAuthentication::verify(
            $this->client(),
            $this->assertionWithKey($rotatedKey, 'rotated-kid'),
            self::ISSUER,
        );
        $this->assertTrue($second['valid'], (string) ($second['reason'] ?? ''));
        Http::assertSentCount(2);
    }

    /**
     * @param array<string, mixed> $jwkOverrides
     */
    private function fakeJwks(array $jwkOverrides = []): void
    {
        Http::fake([
            self::JWKS_URI => Http::response([
                'keys' => [array_merge([
                    'kty' => 'RSA',
                    'alg' => 'RS256',
                    'use' => 'sig',
                    'kid' => self::KID,
                    'n'   => self::base64urlEncode($this->keys['n']),
                    'e'   => self::base64urlEncode($this->keys['e']),
                ], $jwkOverrides)],
            ]),
        ]);
    }

    private function client(string $jwksUri = self::JWKS_URI): OAuthClient
    {
        return new OAuthClient([
            'type' => 'cimd',
            'client_id' => self::CLIENT_ID,
            'client_id_hash' => hash('sha256', self::CLIENT_ID),
            'token_endpoint_auth_method' => OAuthClientJwtAuthentication::METHOD,
            'jwks_uri' => $jwksUri,
        ]);
    }

    /**
     * @param array<string, mixed> $headerOverrides
     * @param array<string, mixed> $payloadOverrides
     */
    /**
     * Assertion, подписанный отдельным ключом (для проверки ротации JWKS).
     *
     * @param \OpenSSLAsymmetricKey $key
     */
    private function assertionWithKey($key, string $kid): string
    {
        $now = time();
        $header = ['alg' => 'RS256', 'kid' => $kid, 'typ' => 'JWT'];
        $payload = [
            'iss' => self::CLIENT_ID,
            'sub' => self::CLIENT_ID,
            'aud' => self::ISSUER,
            'jti' => bin2hex(random_bytes(16)),
            'iat' => $now,
            'exp' => $now + 300,
        ];
        $signed = self::base64urlEncode((string) json_encode($header, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
            . '.'
            . self::base64urlEncode((string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $signature = '';
        $this->assertTrue(openssl_sign($signed, $signature, $key, OPENSSL_ALGO_SHA256));

        return $signed . '.' . self::base64urlEncode($signature);
    }

    private function assertion(array $headerOverrides = [], array $payloadOverrides = []): string
    {
        $now = time();
        $header = [
            'alg' => 'RS256',
            'kid' => self::KID,
            'typ' => 'JWT',
        ];
        $payload = [
            'iss' => self::CLIENT_ID,
            'sub' => self::CLIENT_ID,
            'aud' => self::ISSUER,
            'jti' => bin2hex(random_bytes(16)),
            'iat' => $now,
            'exp' => $now + 300,
        ];

        foreach ($headerOverrides as $key => $value) {
            $header[$key] = $value;
        }
        foreach ($payloadOverrides as $key => $value) {
            if ($value === null) {
                unset($payload[$key]);
                continue;
            }
            $payload[$key] = $value;
        }

        $signed = self::base64urlEncode((string) json_encode($header, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
            . '.'
            . self::base64urlEncode((string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        $signature = '';
        $this->assertTrue(openssl_sign($signed, $signature, $this->keys['private'], OPENSSL_ALGO_SHA256));

        return $signed . '.' . self::base64urlEncode($signature);
    }

    private function pemBody(string $pem): string
    {
        $body = preg_replace('/-----[^-]+-----|\s+/', '', $pem);
        $decoded = base64_decode((string) $body, true);
        $this->assertNotFalse($decoded);

        return $decoded;
    }

    private static function base64urlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function base64urlDecode(string $data): string
    {
        $base64 = strtr($data, '-_', '+/');
        $base64 .= str_repeat('=', (4 - (strlen($base64) % 4)) % 4);

        return (string) base64_decode($base64, true);
    }
}
