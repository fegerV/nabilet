<?php

declare(strict_types=1);

namespace Tests\Feature\OAuth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Nabilet\Modules\Core\Users\Models\User;
use Nabilet\Modules\OAuth\Domain\Pkce;
use Nabilet\Modules\OAuth\Support\CimdNetworkPolicy;
use Nabilet\Modules\OAuth\Support\OAuthClientJwtAuthentication;
use Nabilet\Modules\OAuth\Support\OAuthClientResolver;
use Nabilet\Modules\OAuth\Support\OAuthSettings;
use Nabilet\Modules\OAuth\Support\OAuthIssuer;
use Nabilet\Modules\OAuth\Support\OAuthTokenService;
use Tests\TestCase;

/**
 * OAuth 2.1 для MCP: discovery, DCR, PKCE, одноразовый код, ротация refresh,
 * отзыв, audience и обратная совместимость с Sanctum-токенами.
 */
final class OAuthFlowTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'oauth-owner@example.test';
    private const PASSWORD = 'long-enough-password';
    private const REDIRECT = 'https://chatgpt.com/connector_platform_oauth_redirect';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.url' => 'https://test.example',
            'nabilet.platform_admins' => [self::EMAIL],
            'nabilet.single_tenant_admin' => false,
        ]);
        // CIMD резолвит хост реальным DNS до сетевого запроса. Тесты не должны
        // зависеть от сети CI: подменяем только резолвер, HTTPS-транспорт остаётся
        // на Http::fake.
        $this->app->instance(CimdNetworkPolicy::class, new class extends CimdNetworkPolicy {
            public function addresses(string $host): array
            {
                $host = strtolower(trim($host, '[]'));

                return str_ends_with($host, '.invalid') ? [] : ['93.184.216.34'];
            }
        });
        $this->staff();
    }

    public function test_discovery_documents_are_public_and_built_from_app_url(): void
    {
        $resource = $this->getJson('/.well-known/oauth-protected-resource')->assertOk()->json();
        $this->assertSame(OAuthIssuer::resource(), $resource['resource']);
        $this->assertSame([OAuthIssuer::issuer()], $resource['authorization_servers']);
        $this->assertContains('mcp:read', $resource['scopes_supported']);

        $server = $this->getJson('/.well-known/oauth-authorization-server')->assertOk()->json();
        $this->assertSame(OAuthIssuer::issuer(), $server['issuer']);
        $this->assertSame(['S256'], $server['code_challenge_methods_supported']);
        $this->assertTrue($server['authorization_response_iss_parameter_supported']);
        $this->assertTrue($server['client_id_metadata_document_supported']);
        $this->assertSame(OAuthIssuer::tokenEndpoint(), $server['token_endpoint']);
        $this->assertSame(['none', OAuthClientJwtAuthentication::METHOD], $server['token_endpoint_auth_methods_supported']);
        $this->assertSame(['none', OAuthClientJwtAuthentication::METHOD], $server['revocation_endpoint_auth_methods_supported']);
        $this->assertSame(['RS256'], $server['token_endpoint_auth_signing_alg_values_supported']);
        $this->assertSame(['RS256'], $server['revocation_endpoint_auth_signing_alg_values_supported']);
    }

    public function test_revocation_endpoint_accepts_private_key_jwt_advertised_in_metadata(): void
    {
        [$clientIdUrl, $jwksUri, $privateKeyPem, $publicKeyPem] = $this->cimdPrivateKeyJwtCircuit();
        Http::fake([
            $clientIdUrl => Http::response([
                'client_id' => $clientIdUrl,
                'client_name' => 'Revoke Client',
                'redirect_uris' => [self::REDIRECT],
                'token_endpoint_auth_method' => OAuthClientJwtAuthentication::METHOD,
                'token_endpoint_auth_methods_supported' => ['none', OAuthClientJwtAuthentication::METHOD],
                'jwks_uri' => $jwksUri,
            ]),
            $jwksUri => Http::response(['keys' => [[
                'kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig', 'kid' => 'test-kid',
                'n' => $this->jwkModulusFromPem($publicKeyPem),
                'e' => $this->jwkExponentFromPem($publicKeyPem),
            ]]]),
        ]);

        $client = OAuthClientResolver::resolve($clientIdUrl);
        $this->assertNotNull($client);
        $userId = (int) User::query()->where('email', self::EMAIL)->value('id');
        $issued = OAuthTokenService::issue((string) $client->client_id_hash, $userId, ['mcp:read'], OAuthIssuer::resource());

        // private_key_jwt подписывается тем же временным QA-ключом.
        $key = openssl_pkey_get_private($privateKeyPem);
        $this->assertNotFalse($key);
        $now = time();
        $header = self::base64urlEncode((string) json_encode(['alg' => 'RS256', 'kid' => 'test-kid', 'typ' => 'JWT']));
        $payload = self::base64urlEncode((string) json_encode([
            'iss' => $clientIdUrl, 'sub' => $clientIdUrl, 'aud' => OAuthIssuer::issuer(),
            'jti' => \Illuminate\Support\Str::ulid()->toBase32(), 'iat' => $now, 'exp' => $now + 300,
        ], JSON_UNESCAPED_SLASHES));
        $signature = '';
        $this->assertTrue(openssl_sign($header . '.' . $payload, $signature, $key, OPENSSL_ALGO_SHA256));
        $assertion = $header . '.' . $payload . '.' . self::base64urlEncode($signature);

        $this->postJson('/oauth/revoke', [
            'token' => $issued['access_token'],
            'client_id' => $clientIdUrl,
            'client_assertion_type' => 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer',
            'client_assertion' => $assertion,
        ])->assertOk();

        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->mcp($issued['access_token'], 'tools/list', [])->assertStatus(401);
    }

    public function test_hosting_htaccess_permits_oauth_discovery_but_blocks_secrets(): void
    {
        $htaccess = (string) file_get_contents(dirname(__DIR__, 3) . '/public_html/.htaccess');

        // Apache-level 403 на /.well-known/* ломает discovery раньше Laravel —
        // именно это произошло на battle-хостинге после релиза 1.17.0.
        $this->assertStringContainsString('\\.well-known/oauth-', $htaccess);
        $this->assertStringNotContainsString('<FilesMatch "^\\.">', $htaccess);
        $this->assertStringContainsString('\\.env', $htaccess);
        $this->assertStringContainsString('Require all denied', $htaccess);
    }

    public function test_cimd_client_with_private_key_jwt_completes_authorization_and_token_exchange(): void
    {
        [$clientIdUrl, $jwksUri, $privateKeyPem, $publicKeyPem, $clientAssertion] = $this->cimdPrivateKeyJwtCircuit();

        Http::fake([
            $clientIdUrl => Http::response([
                'client_id' => $clientIdUrl,
                'client_name' => 'ChatGPT',
                'redirect_uris' => [self::REDIRECT],
                'grant_types' => ['authorization_code', 'refresh_token'],
                'response_types' => ['code'],
                'token_endpoint_auth_method' => OAuthClientJwtAuthentication::METHOD,
                'token_endpoint_auth_methods_supported' => ['none', OAuthClientJwtAuthentication::METHOD],
                'jwks_uri' => $jwksUri,
            ]),
            $jwksUri => Http::response([
                'keys' => [[
                    'kty' => 'RSA',
                    'alg' => 'RS256',
                    'use' => 'sig',
                    'kid' => 'test-kid',
                    'n' => $this->jwkModulusFromPem($publicKeyPem),
                    'e' => $this->jwkExponentFromPem($publicKeyPem),
                ]],
            ]),
        ]);

        // Аудит private_key_jwt: подпись, JWKS, алгоритмы, audience, issuer,
        // subject, expiration, защита от повторного использования jti.
        $client = OAuthClientResolver::resolve($clientIdUrl);
        $this->assertNotNull($client);
        $this->assertSame('cimd', $client->type);
        $this->assertSame(OAuthClientJwtAuthentication::METHOD, $client->token_endpoint_auth_method);
        $this->assertSame($jwksUri, $client->jwks_uri);
        Http::assertSentCount(1); // Только CIMD-документ; JWKS запрашивается позже при обмене токена

        $verifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        [$nonce, $params] = $this->startAuthorization(['client_id' => $clientIdUrl], Pkce::challenge($verifier), 'mcp:read offline_access');
        $this->login($nonce);
        $location = $this->approve($nonce, $params);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame(OAuthIssuer::issuer(), $query['iss']);

        // Обмен кода с client_assertion (private_key_jwt).
        $tokens = $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientIdUrl,
            'code' => $query['code'],
            'code_verifier' => $verifier,
            'redirect_uri' => self::REDIRECT,
            'resource' => $params['resource'],
            'client_assertion_type' => 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer',
            'client_assertion' => $clientAssertion,
        ])->assertOk()->json();
        $this->assertNotEmpty($tokens['access_token']);
        $this->assertNotEmpty($tokens['refresh_token']);
        // JWKS-запрос должен был произойти во время обмена токена (проверка,
        // что Http::fake вернул закэшированный или подделанный ответ).
        Http::assertSentCount(2);
    }

    /**
     * Сгенерировать RSA ключи, JWKS и client_assertion JWT для CIMD-клиента.
     *
     * @return array{0: string, 1: string, 2: string, 3: string, 4: string}
     */
    private function cimdPrivateKeyJwtCircuit(): array
    {
        $clientIdUrl = 'https://test-chatgpt.example/oauth/client.json';
        $jwksUri = 'https://test-chatgpt.example/oauth/jwks.json';

        $conf = [];
        $cnf = (string) ini_get('openssl.cnf');
        if ($cnf !== '' && is_file($cnf)) {
            $conf = ['config' => $cnf];
        }
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA] + $conf);
        $this->assertTrue(is_object($key), 'openssl_pkey_new должен вернуть объект ключа');
        $privateKeyPem = '';
        $this->assertTrue(openssl_pkey_export($key, $privateKeyPem, null, $conf));
        $publicKeyPem = openssl_pkey_get_details($key)['key'];
        $this->assertIsString($publicKeyPem);

        $kid = 'test-kid';
        $now = time();
        $header = json_encode([
            'alg' => 'RS256',
            'kid' => $kid,
            'typ' => 'JWT',
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $payload = json_encode([
            'iss' => $clientIdUrl,
            'sub' => $clientIdUrl,
            'aud' => OAuthIssuer::issuer(),
            'jti' => Str::ulid()->toBase32(),
            'exp' => $now + 300,
            'iat' => $now,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $signed = self::base64urlEncode($header) . '.' . self::base64urlEncode($payload);
        $signature = '';
        $ok = openssl_sign($signed, $signature, $key, OPENSSL_ALGO_SHA256);
        $this->assertTrue($ok);
        $clientAssertion = $signed . '.' . self::base64urlEncode($signature);

        return [$clientIdUrl, $jwksUri, $privateKeyPem, $publicKeyPem, $clientAssertion];
    }

    /**
     * JWK-атрибуты из PEM-ключа.
     */
    private function jwkModulusFromPem(string $pem): string
    {
        $key = openssl_pkey_get_public($pem);
        $this->assertTrue(is_object($key) || is_resource($key), 'openssl_pkey_get_public должен вернуть ключ');
        $details = openssl_pkey_get_details($key);
        $this->assertArrayHasKey('rsa', $details);

        return self::base64urlEncode($details['rsa']['n']);
    }

    private function jwkExponentFromPem(string $pem): string
    {
        $key = openssl_pkey_get_public($pem);
        $this->assertTrue(is_object($key) || is_resource($key), 'openssl_pkey_get_public должен вернуть ключ');
        $details = openssl_pkey_get_details($key);

        return self::base64urlEncode($details['rsa']['e']);
    }

    private static function base64urlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    public function test_lost_pending_session_is_not_reported_as_unknown_client(): void
    {
        $response = $this->get('/oauth/authorize?nonce=' . str_repeat('a', 32));
        $response->assertOk();
        $this->assertStringContainsString('Сессия авторизации истекла', (string) $response->getContent());
        $this->assertStringNotContainsString('Неизвестный OAuth-клиент', (string) $response->getContent());
        $this->assertStringContainsString(OAuthIssuer::issuer(), (string) $response->getContent());
        $this->assertDatabaseHas('oauth_audit', ['event' => 'authorize.session_lost']);
    }

    public function test_expired_post_requests_do_not_redirect_without_authorization_context(): void
    {
        foreach (['/oauth/authorize/login', '/oauth/authorize'] as $endpoint) {
            $this->post($endpoint, ['nonce' => str_repeat('b', 32), 'decision' => 'approve'])
                ->assertOk()
                ->assertSee('Сессия авторизации истекла')
                ->assertHeaderMissing('Location');
        }
        $this->assertDatabaseHas('oauth_audit', ['event' => 'authorize.session_lost']);
    }

    public function test_preregistered_public_client_completes_full_pkce_flow(): void
    {
        $clientId = 'nbc_preregistered_' . bin2hex(random_bytes(6));
        $client = \Nabilet\Modules\OAuth\Models\OAuthClient::query()->create([
            'public_id' => \Nabilet\Modules\Core\Support\PublicId::generate(),
            'client_id' => $clientId,
            'client_id_hash' => OAuthClientResolver::hash($clientId),
            'name' => 'Pre-registered',
            'type' => 'registered',
            'redirect_uris' => [self::REDIRECT],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
        ]);

        // Тот же хэш, что и у клиента из запроса, — проверка сохранения.
        $this->assertSame(
            $client->client_id_hash,
            OAuthClientResolver::hash((string) $client->client_id),
        );

        $verifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        [$nonce, $params] = $this->startAuthorization(['client_id' => $clientId], Pkce::challenge($verifier), 'mcp:read');
        $this->login($nonce);
        $location = $this->approve($nonce, $params);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        $tokens = $this->exchange(['client_id' => $clientId], (string) $query['code'], $verifier, $params['resource'])
            ->assertOk()->json();
        $this->assertNotEmpty($tokens['access_token']);

        // В журнале нет ни кода, ни токена, ни пароля.
        $journal = json_encode(DB::table('oauth_audit')->get(['details'])->all());
        $this->assertStringNotContainsString((string) $query['code'], (string) $journal);
        $this->assertStringNotContainsString($tokens['access_token'], (string) $journal);
        $this->assertStringNotContainsString(self::PASSWORD, (string) $journal);
    }

    public function test_cimd_and_dcr_toggles_change_advertised_metadata(): void
    {
        OAuthSettings::set(OAuthSettings::CIMD, false);
        OAuthSettings::set(OAuthSettings::DCR, false);

        $server = $this->getJson('/.well-known/oauth-authorization-server')->assertOk()->json();
        $this->assertArrayNotHasKey('client_id_metadata_document_supported', $server);
        $this->assertArrayNotHasKey('registration_endpoint', $server);

        $this->postJson('/oauth/register', [
            'client_name' => 'Disabled', 'redirect_uris' => [self::REDIRECT],
        ])->assertStatus(400)->assertJsonPath('error', 'invalid_request');

        OAuthSettings::set(OAuthSettings::CIMD, true);
        OAuthSettings::set(OAuthSettings::DCR, true);
        $server = $this->getJson('/.well-known/oauth-authorization-server')->assertOk()->json();
        $this->assertTrue($server['client_id_metadata_document_supported']);
        $this->assertSame(OAuthIssuer::registerEndpoint(), $server['registration_endpoint']);
    }

    public function test_unauthenticated_mcp_request_carries_resource_metadata_challenge(): void
    {
        config('app.url', 'https://test.example');

        $response = $this->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => new \stdClass(),
        ], ['Accept' => 'application/json, text/event-stream']);

        $response->assertStatus(401);
        $this->assertStringContainsString(
            OAuthIssuer::protectedResourceMetadata(),
            (string) $response->headers->get('WWW-Authenticate'),
        );
    }

    public function test_dynamic_client_registration_and_full_authorization_code_flow(): void
    {
        [$client, $verifier, $challenge] = $this->newClient();

        [$nonce, $params] = $this->startAuthorization($client, $challenge, 'mcp:read mcp:content:read offline_access');
        $this->login($nonce);
        $location = $this->approve($nonce, $params);

        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertNotEmpty($query['code']);
        $this->assertSame('xyz', $query['state']);
        $this->assertSame(OAuthIssuer::issuer(), $query['iss']);

        $tokens = $this->exchange($client, (string) $query['code'], $verifier, $params['resource'])->assertOk()->json();
        $this->assertNotEmpty($tokens['access_token']);
        $this->assertNotEmpty($tokens['refresh_token']);
        $this->assertSame('Bearer', $tokens['token_type']);

        // Инструменты видны вместе с объявленной схемой безопасности.
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $tools = $this->mcp($tokens['access_token'], 'tools/list', []);
        $tools->assertOk();
        $names = array_column((array) $tools->json('result.tools'), 'name');
        $this->assertContains('sales_summary', $names);
        $this->assertContains('search_pages', $names);
        $this->assertNotContains('get_system_status', $names);
        $first = $tools->json('result.tools.0');
        $this->assertSame('oauth2', $first['_meta']['securitySchemes'][0]['type']);
        $this->assertContains('mcp:read', $first['_meta']['securitySchemes'][0]['scopes']);

        // Повтор кода не даёт второй токен.
        $this->exchange($client, (string) $query['code'], $verifier, $params['resource'])
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_grant');
    }

    public function test_refresh_token_rotates_and_old_refresh_cannot_be_reused(): void
    {
        [$client, $verifier, $challenge] = $this->newClient();
        [$nonce, $params] = $this->startAuthorization($client, $challenge, 'mcp:read offline_access');
        $this->login($nonce);
        $location = $this->approve($nonce, $params);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $first = $this->exchange($client, (string) $query['code'], $verifier, $params['resource']);

        $second = $this->postJson('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $client['client_id'],
            'refresh_token' => $first['refresh_token'],
            'resource' => $params['resource'],
        ])->assertOk()->json();
        $this->assertNotEmpty($second['access_token']);

        $this->postJson('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $client['client_id'],
            'refresh_token' => $first['refresh_token'],
            'resource' => $params['resource'],
        ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->mcp($first['access_token'], 'tools/list', [])->assertStatus(401)
            ->assertHeader('WWW-Authenticate');
    }

    public function test_revoked_access_token_is_no_longer_accepted(): void
    {
        [$client, $verifier, $challenge] = $this->newClient();
        [$nonce, $params] = $this->startAuthorization($client, $challenge, 'mcp:read');
        $this->login($nonce);
        $location = $this->approve($nonce, $params);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $tokens = $this->exchange($client, (string) $query['code'], $verifier, $params['resource'])->assertOk()->json();

        $this->postJson('/oauth/revoke', [
            'token' => $tokens['access_token'],
            'client_id' => $client['client_id'],
        ])->assertOk();

        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->mcp($tokens['access_token'], 'tools/list', [])->assertStatus(401);
    }

    public function test_revoke_requires_client_authentication_and_token_ownership(): void
    {
        [$client, $verifier, $challenge] = $this->newClient();
        [$nonce, $params] = $this->startAuthorization($client, $challenge, 'mcp:read');
        $this->login($nonce);
        $location = $this->approve($nonce, $params);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $tokens = $this->exchange($client, (string) $query['code'], $verifier, $params['resource'])->assertOk()->json();

        // Без client_id и без аутентификации отзыв отклоняется.
        $this->postJson('/oauth/revoke', [
            'token' => $tokens['access_token'],
        ])->assertStatus(401)->assertJsonPath('error', 'invalid_client');

        // Другой клиент не может отозвать чужой токен: 200 no-op, токен жив.
        $other = $this->newClient()[0];
        $this->postJson('/oauth/revoke', [
            'token' => $tokens['access_token'],
            'client_id' => $other['client_id'],
        ])->assertOk();

        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->mcp($tokens['access_token'], 'tools/list', [])->assertOk();

        // Владелец отзывает токен — после этого MCP его не принимает.
        $this->postJson('/oauth/revoke', [
            'token' => $tokens['access_token'],
            'client_id' => $client['client_id'],
        ])->assertOk();

        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->mcp($tokens['access_token'], 'tools/list', [])->assertStatus(401);
    }

    public function test_wrong_audience_is_rejected(): void
    {
        [$client, $verifier, $challenge] = $this->newClient();
        [$nonce, $params] = $this->startAuthorization($client, $challenge, 'mcp:read');
        $this->login($nonce);
        $location = $this->approve($nonce, $params);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $tokens = $this->exchange($client, (string) $query['code'], $verifier, $params['resource'])->assertOk()->json();

        DB::table('oauth_access_tokens')
            ->where('token_hash', OAuthTokenService::hash($tokens['access_token']))
            ->update(['audience' => 'https://evil.example/mcp']);

        // Токен выдан для другого ресурса — MCP обязан отвергнуть его.
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client['client_id'],
            'resource' => $params['resource'],
        ])->assertStatus(400);

        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->mcp($tokens['access_token'], 'tools/list', [])->assertStatus(401);
    }

    public function test_ordinary_org_admin_cannot_get_system_scope(): void
    {
        config(['nabilet.platform_admins' => [], 'nabilet.single_tenant_admin' => false]);
        [$client, $verifier, $challenge] = $this->newClient();

        [$nonce, $params] = $this->startAuthorization($client, $challenge, 'mcp:read mcp:system:read');
        $this->login($nonce);
        $location = $this->approve($nonce, $params);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $tokens = $this->exchange($client, (string) $query['code'], $verifier, $params['resource'])->assertOk()->json();

        $this->assertSame('mcp:read', $tokens['scope']);
        $this->assertStringNotContainsString('mcp:system:read', $tokens['scope']);
    }

    public function test_platform_admin_oauth_token_with_test_scopes_can_list_and_call_qa_tools(): void
    {
        [$client, $verifier, $challenge] = $this->newClient();
        [$nonce, $params] = $this->startAuthorization($client, $challenge, 'mcp:tests:read mcp:tests:run');
        $this->login($nonce);
        $location = $this->approve($nonce, $params);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $tokens = $this->exchange($client, (string) $query['code'], $verifier, $params['resource'])->assertOk()->json();

        $this->assertStringContainsString('mcp:tests:read', $tokens['scope']);
        $this->assertStringContainsString('mcp:tests:run', $tokens['scope']);

        \Illuminate\Support\Facades\Auth::forgetGuards();
        $list = $this->mcp($tokens['access_token'], 'tools/list', [])->assertOk();
        $this->assertStringContainsString('list_test_scenarios', (string) $list->getContent());

        $call = $this->mcp($tokens['access_token'], 'tools/call', [
            'name' => 'list_test_scenarios',
            'arguments' => new \stdClass(),
        ])->assertOk();
        $this->assertStringContainsString('diagnostics.homepage', (string) $call->getContent());
    }

    public function test_ordinary_org_admin_cannot_get_test_scopes(): void
    {
        config(['nabilet.platform_admins' => [], 'nabilet.single_tenant_admin' => false]);
        [$client, $verifier, $challenge] = $this->newClient();
        // Запрос содержит и базовый scope: обычный админ получает его, а
        // платформенные `mcp:tests:*` сервер обязан отбросить.
        [$nonce, $params] = $this->startAuthorization($client, $challenge, 'mcp:read mcp:tests:read mcp:tests:run');
        $this->login($nonce);
        $location = $this->approve($nonce, $params);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $tokens = $this->exchange($client, (string) $query['code'], $verifier, $params['resource'])->assertOk()->json();

        $this->assertStringNotContainsString('mcp:tests:', $tokens['scope']);
    }

    public function test_token_without_any_capability_is_forbidden_with_challenge(): void
    {
        $client = $this->newClient()[0];
        $clientHash = OAuthClientResolver::hash((string) $client['client_id']);
        $plain = OAuthTokenService::issue($clientHash, (int) User::query()->where('email', self::EMAIL)->value('id'), [], OAuthIssuer::resource());
        \Illuminate\Support\Facades\Auth::forgetGuards();

        $response = $this->mcp($plain['access_token'], 'tools/list', []);
        $response->assertStatus(403);
        $this->assertStringContainsString('insufficient_scope', (string) $response->headers->get('WWW-Authenticate'));
    }

    public function test_sanctum_bearer_tokens_still_work(): void
    {
        $user = User::query()->where('email', self::EMAIL)->firstOrFail();
        $token = $user->createToken('legacy', ['agent:read'])->plainTextToken;
        \Illuminate\Support\Facades\Auth::forgetGuards();

        $this->mcp($token, 'tools/list', [])->assertOk();
    }

    public function test_authorization_request_status_is_exchanged_after_token_exchange(): void
    {
        [$client, $verifier, $challenge] = $this->newClient();
        [$nonce, $params] = $this->startAuthorization($client, $challenge, 'mcp:read');
        $this->login($nonce);
        $location = $this->approve($nonce, $params);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        $nonceHash = \Nabilet\Core\Support\Sha256Hex::of($nonce);
        $before = \Nabilet\Modules\OAuth\Models\OAuthAuthorizationRequest::query()
            ->where('nonce_hash', $nonceHash)->first();
        $this->assertNotNull($before);
        $this->assertSame(\Nabilet\Modules\OAuth\Models\OAuthAuthorizationRequest::STATUS_CODE_ISSUED, $before->status);

        $this->exchange($client, (string) $query['code'], $verifier, $params['resource'])->assertOk();

        $after = \Nabilet\Modules\OAuth\Models\OAuthAuthorizationRequest::query()
            ->where('nonce_hash', $nonceHash)->first();
        $this->assertNotNull($after);
        $this->assertSame(\Nabilet\Modules\OAuth\Models\OAuthAuthorizationRequest::STATUS_EXCHANGED, $after->status);
    }

    /** @return array{0: array<string, mixed>, 1: string, 2: string} */
    private function newClient(): array
    {
        $response = $this->postJson('/oauth/register', [
            'client_name' => 'Test MCP client',
            'redirect_uris' => [self::REDIRECT],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_method' => 'none',
        ])->assertCreated()->json();

        $verifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $challenge = Pkce::challenge($verifier);

        return [$response, $verifier, $challenge];
    }

    /** @return array{0: string, 1: array<string, string>} */
    private function startAuthorization(array $client, string $challenge, string $scopes): array
    {
        $params = [
            'client_id' => (string) $client['client_id'],
            'redirect_uri' => self::REDIRECT,
            'response_type' => 'code',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'resource' => OAuthIssuer::resource(),
            'scope' => $scopes,
            'state' => 'xyz',
        ];
        $response = $this->get('/oauth/authorize?' . http_build_query($params))->assertOk();
        preg_match('/name="nonce" value="([a-f0-9]{32})"/', (string) $response->getContent(), $match);
        $this->assertNotEmpty($match[1], 'nonce not rendered');

        return [$match[1], $params];
    }

    private function login(string $nonce): void
    {
        $this->post('/oauth/authorize/login', [
            'nonce' => $nonce,
            'email' => self::EMAIL,
            'password' => self::PASSWORD,
        ])->assertRedirect();
    }

    /** @param array<string, string> $params */
    private function approve(string $nonce, array $params): string
    {
        $response = $this->post('/oauth/authorize', [
            'nonce' => $nonce,
            'decision' => 'approve',
        ]);
        $response->assertRedirect();
        $location = (string) $response->headers->get('Location');
        $this->assertStringStartsWith(self::REDIRECT, $location);

        return $location;
    }

    private function exchange(array $client, string $code, string $verifier, string $resource): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client['client_id'],
            'code' => $code,
            'code_verifier' => $verifier,
            'redirect_uri' => self::REDIRECT,
            'resource' => $resource,
        ]);
    }

    private function mcp(string $token, string $method, array $params): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => random_int(100, 999), 'method' => $method,
            'params' => $params === [] ? new \stdClass() : $params,
        ], [
            'Authorization' => 'Bearer ' . $token,
            'Accept' => 'application/json, text/event-stream',
        ]);
    }

    private function staff(): User
    {
        $orgId = (int) DB::table('organizations')->insertGetId([
            'public_id' => (string) Str::ulid()->toBase32(),
            'name' => 'OAuth Org', 'slug' => 'oauth-org-' . Str::random(6),
            'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $userId = (int) DB::table('users')->insertGetId([
            'public_id' => (string) Str::ulid()->toBase32(),
            'email' => self::EMAIL, 'password' => Hash::make(self::PASSWORD),
            'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $roleId = (int) (DB::table('roles')->where('slug', 'admin')->value('id')
            ?? DB::table('roles')->insertGetId(['name' => 'Администратор', 'slug' => 'admin']));
        DB::table('user_roles')->insert([
            'user_id' => $userId, 'organization_id' => $orgId, 'role_id' => $roleId, 'created_at' => now(),
        ]);
        DB::table('user_organization')->insert([
            'user_id' => $userId, 'organization_id' => $orgId, 'role_id' => $roleId, 'created_at' => now(),
        ]);

        /** @var User $user */
        $user = User::query()->findOrFail($userId);

        return $user;
    }
}
