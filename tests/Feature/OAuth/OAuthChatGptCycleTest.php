<?php

declare(strict_types=1);

namespace Tests\Feature\OAuth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Nabilet\Modules\Core\Users\Models\User;
use Nabilet\Modules\OAuth\Domain\Pkce;
use Nabilet\Modules\OAuth\Models\OAuthAuthorizationRequest;
use Tests\TestCase;

/**
 * Реальный HTTP-цикл подключения ChatGPT через MCP (OAuth 2.1).
 *
 * Два сценария:
 *  1. Полный цикл: DCR → GET authorize → login → approve → редирект на
 *     https://chatgpt.com/connector_platform_oauth_redirect → обмен кода
 *     (без параметра resource — как это делает ChatGPT) → tools/list через
 *     MCP с полученным access token.
 *  2. Отказоустойчивость: повторный POST approve (двойной клик), повторный GET
 *     с nonce после одобрения, повторный обмен кода, истёкшая транзакция.
 *
 * Тесты идут через реальные HTTP-маршруты с сохранением сессии (cookie jar),
 * а не через прямые вызовы методов контроллеров.
 */
final class OAuthChatGptCycleTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'chatgpt-owner@example.test';
    private const PASSWORD = 'long-enough-password';
    private const REDIRECT = 'https://chatgpt.com/connector_platform_oauth_redirect';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'nabilet.platform_admins' => [self::EMAIL],
            'nabilet.single_tenant_admin' => false,
        ]);
        $this->staff();
    }

    public function test_full_chatgpt_cycle_without_resource_on_exchange(): void
    {
        [$client, $verifier, $challenge] = $this->newClient();
        $nonce = $this->startAuthorization($client, $challenge, 'mcp:read mcp:system:read mcp:tests:read offline_access');
        $this->login($nonce);
        $this->assertConsentScreen($nonce);

        $location = $this->approve($nonce);
        $query = [];
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertArrayHasKey('code', $query);
        $this->assertSame('xyz', $query['state'] ?? null);
        $this->assertSame(\Nabilet\Modules\OAuth\Support\OAuthIssuer::issuer(), $query['iss'] ?? null);

        // Обмен без resource — допустим: audience берётся из authorization code.
        $tokens = $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client['client_id'],
            'code' => $query['code'],
            'code_verifier' => $verifier,
            'redirect_uri' => self::REDIRECT,
        ])->assertOk()->json();

        $this->assertArrayHasKey('access_token', $tokens);
        $this->assertArrayHasKey('refresh_token', $tokens);
        $this->assertStringContainsString('mcp:read', $tokens['scope'] ?? '');

        // Запрошенный scope должен давать и видимость инструмента в
        // tools/list, и право на вызов — иначе клиент видит то, что не может
        // вызвать.
        $list = $this->mcp($tokens['access_token'], 'tools/list', [])->assertOk();
        $this->assertStringContainsString('get_application_version', (string) $list->getContent());

        // MCP handshake: клиент подтверждает инициализацию.
        $notification = $this->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'method' => 'notifications/initialized',
            'params' => new \stdClass(),
        ], [
            'Authorization' => 'Bearer ' . $tokens['access_token'],
            'Accept' => 'application/json, text/event-stream',
        ]);
        $this->assertTrue(in_array($notification->status(), [200, 202, 204], true), 'unexpected status ' . $notification->status());

        foreach ([
            'list_test_scenarios',
            'get_application_version',
            'get_system_status',
            'get_mcp_diagnostics',
            'get_oauth_diagnostics',
            'get_api_capabilities',
        ] as $tool) {
            $response = $this->mcp($tokens['access_token'], 'tools/call', [
                'name' => $tool,
                'arguments' => new \stdClass(),
            ])->assertOk();
            $this->assertArrayNotHasKey('error', $response->json() ?? []);
            $result = $response->json('result') ?? [];
            $this->assertFalse((bool) ($result['isError'] ?? false), $tool . ' returned isError=true');
        }
    }

    public function test_double_approve_submit_issues_single_code_and_does_not_lose_context(): void
    {
        [$client, , $challenge] = $this->newClient();
        $nonce = $this->startAuthorization($client, $challenge, 'mcp:read');
        $this->login($nonce);

        $first = $this->approve($nonce);
        $codes = DB::table('oauth_authorization_codes')->count();
        $this->assertSame(1, $codes);

        // Второй клик по кнопке «Разрешить»: не должен создавать второй код и
        // не должен падать с «потерянной сессией».
        $second = $this->post('/oauth/authorize', [
            'nonce' => $nonce,
            'decision' => 'approve',
        ]);
        $second->assertOk();
        $this->assertSame(1, DB::table('oauth_authorization_codes')->count());

        // Повторный GET с nonce тоже не теряет контекст.
        $third = $this->get('/oauth/authorize?nonce=' . $nonce);
        $third->assertOk();

        // Первый редирект содержал код.
        $query = [];
        parse_str((string) parse_url($first, PHP_URL_QUERY), $query);
        $this->assertArrayHasKey('code', $query);
    }

    public function test_repeated_code_exchange_is_rejected(): void
    {
        [$client, $verifier, $challenge] = $this->newClient();
        $nonce = $this->startAuthorization($client, $challenge, 'mcp:read');
        $this->login($nonce);
        $location = $this->approve($nonce);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client['client_id'],
            'code' => $query['code'],
            'code_verifier' => $verifier,
            'redirect_uri' => self::REDIRECT,
        ])->assertOk();

        $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client['client_id'],
            'code' => $query['code'],
            'code_verifier' => $verifier,
            'redirect_uri' => self::REDIRECT,
        ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_wrong_resource_on_exchange_is_rejected(): void
    {
        [$client, $verifier, $challenge] = $this->newClient();
        $nonce = $this->startAuthorization($client, $challenge, 'mcp:read');
        $this->login($nonce);
        $location = $this->approve($nonce);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client['client_id'],
            'code' => $query['code'],
            'code_verifier' => $verifier,
            'redirect_uri' => self::REDIRECT,
            'resource' => 'https://evil.example/not-this-server',
        ])->assertStatus(400)->assertJsonPath('error', 'invalid_request');
    }

    public function test_expired_transaction_is_reported_without_panic(): void
    {
        [$client, , $challenge] = $this->newClient();
        $nonce = $this->startAuthorization($client, $challenge, 'mcp:read');
        $this->login($nonce);

        DB::table('oauth_authorization_requests')
            ->where('nonce_hash', \Nabilet\Modules\OAuth\Support\OAuthAuthorizationService::hash($nonce))
            ->update(['expires_at' => now()->subMinute()]);

        $response = $this->get('/oauth/authorize?nonce=' . $nonce);
        $response->assertOk();
        $this->assertStringContainsString('истекло', (string) $response->getContent());
    }

    public function test_pending_transaction_state_is_serializable(): void
    {
        [$client, , $challenge] = $this->newClient();
        $nonce = $this->startAuthorization($client, $challenge, 'mcp:read');
        $tx = OAuthAuthorizationRequest::query()
            ->where('nonce_hash', \Nabilet\Modules\OAuth\Support\OAuthAuthorizationService::hash($nonce))
            ->first();
        $this->assertNotNull($tx);
        $this->assertSame('pending', $tx->status);
        $this->assertSame(self::REDIRECT, $tx->redirect_uri);
        $this->assertSame(['mcp:read'], $tx->scopes);
        $this->assertSame('xyz', $tx->state);
    }

    /** @return array{0: array<string, mixed>, 1: string, 2: string} */
    private function newClient(): array
    {
        $response = $this->postJson('/oauth/register', [
            'client_name' => 'ChatGPT test client',
            'redirect_uris' => [self::REDIRECT],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_method' => 'none',
        ])->assertCreated()->json();

        $verifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $challenge = Pkce::challenge($verifier);

        return [$response, $verifier, $challenge];
    }

    private function startAuthorization(array $client, string $challenge, string $scopes): string
    {
        $params = [
            'client_id' => (string) $client['client_id'],
            'redirect_uri' => self::REDIRECT,
            'response_type' => 'code',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'resource' => \Nabilet\Modules\OAuth\Support\OAuthIssuer::resource(),
            'scope' => $scopes,
            'state' => 'xyz',
        ];
        $response = $this->get('/oauth/authorize?' . http_build_query($params))->assertOk();
        preg_match('/name="nonce" value="([a-f0-9]{32})"/', (string) $response->getContent(), $match);
        $this->assertNotEmpty($match[1] ?? '', 'nonce not rendered');

        return $match[1];
    }

    private function login(string $nonce): void
    {
        $this->post('/oauth/authorize/login', [
            'nonce' => $nonce,
            'email' => self::EMAIL,
            'password' => self::PASSWORD,
        ])->assertRedirect();
    }

    private function assertConsentScreen(string $nonce): void
    {
        $response = $this->get('/oauth/authorize?nonce=' . $nonce)->assertOk();
        $this->assertStringContainsString('decision', (string) $response->getContent());
    }

    private function approve(string $nonce): string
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
