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

        // MCP-этапы попадают в журнал с request_id и хэшем клиента, но без
        // access token и иных секретов.
        foreach (['mcp.tools_list', 'mcp.tools_call'] as $expected) {
            $row = DB::table('oauth_audit')->where('event', $expected)->orderByDesc('id')->first();
            $this->assertNotNull($row, 'missing audit event ' . $expected);
            $this->assertNotNull($row->client_id_hash);
            $details = json_decode((string) $row->details, true);
            $this->assertNotEmpty($details['request_id'] ?? null, $expected . ' has no request_id');
        }
        $mcpJournal = (string) DB::table('oauth_audit')->where('event', 'like', 'mcp.%')->pluck('details')->implode("\n");
        $this->assertStringNotContainsString((string) $tokens['access_token'], $mcpJournal);
        $this->assertStringNotContainsString((string) $tokens['refresh_token'], $mcpJournal);
    }

    public function test_expired_code_is_rejected_with_safe_reason(): void
    {
        [$client, $verifier, $challenge] = $this->newClient();
        $nonce = $this->startAuthorization($client, $challenge, 'mcp:read');
        $this->login($nonce);
        $location = $this->approve($nonce);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $code = (string) $query['code'];

        DB::table('oauth_authorization_codes')
            ->where('code_hash', \Nabilet\Modules\OAuth\Support\OAuthAuthorizationService::hash($code))
            ->update(['expires_at' => now()->subMinute()]);

        $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client['client_id'],
            'code' => $code,
            'code_verifier' => $verifier,
            'redirect_uri' => self::REDIRECT,
        ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        $row = DB::table('oauth_audit')->where('event', 'token.exchange_failed')->orderByDesc('id')->first();
        $details = json_decode((string) $row->details, true);
        $this->assertSame('code_expired', $details['reason'] ?? null);
        $this->assertSame('400', $details['http_status'] ?? null);
        $this->assertStringNotContainsString($code, (string) $row->details);
    }

    public function test_wrong_pkce_verifier_and_redirect_uri_are_rejected_without_burning_code(): void
    {
        [$client, $verifier, $challenge] = $this->newClient();
        $nonce = $this->startAuthorization($client, $challenge, 'mcp:read');
        $this->login($nonce);
        $location = $this->approve($nonce);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $code = (string) $query['code'];

        // Неверный code_verifier: отказ PKCE, код не погашен.
        $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client['client_id'],
            'code' => $code,
            'code_verifier' => 'wrong-verifier-value',
            'redirect_uri' => self::REDIRECT,
        ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        $row = DB::table('oauth_audit')->where('event', 'token.exchange_failed')->orderByDesc('id')->first();
        $details = json_decode((string) $row->details, true);
        $this->assertSame('pkce_failed', $details['reason'] ?? null);
        $this->assertStringNotContainsString('wrong-verifier-value', (string) $row->details);
        $this->assertStringNotContainsString($verifier, (string) $row->details);

        // Неверный redirect_uri: отказ, код всё ещё не погашен.
        $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client['client_id'],
            'code' => $code,
            'code_verifier' => $verifier,
            'redirect_uri' => 'https://chatgpt.com/another-callback',
        ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        $row = DB::table('oauth_audit')->where('event', 'token.exchange_failed')->orderByDesc('id')->first();
        $details = json_decode((string) $row->details, true);
        $this->assertSame('redirect_uri_mismatch', $details['reason'] ?? null);
        $this->assertStringNotContainsString('another-callback', (string) $row->details);

        // Корректный обмен после отклонённых попыток проходит.
        $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client['client_id'],
            'code' => $code,
            'code_verifier' => $verifier,
            'redirect_uri' => self::REDIRECT,
        ])->assertOk()->assertJsonStructure(['access_token', 'refresh_token']);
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

    public function test_expired_pending_deny_is_reported_expired_not_completed(): void
    {
        [$client, , $challenge] = $this->newClient();
        $nonce = $this->startAuthorization($client, $challenge, 'mcp:read');
        $this->login($nonce);
        $nonceHash = \Nabilet\Modules\OAuth\Support\OAuthAuthorizationService::hash($nonce);

        // TTL истёк между логином и отказом; статус ещё authenticated.
        DB::table('oauth_authorization_requests')
            ->where('nonce_hash', $nonceHash)
            ->update(['expires_at' => now()->subMinute()]);

        $response = $this->post('/oauth/authorize', ['nonce' => $nonce, 'decision' => 'deny']);
        $response->assertOk()->assertHeaderMissing('Location');
        $content = (string) $response->getContent();
        $this->assertStringContainsString('истекло', $content);
        $this->assertStringNotContainsString('уже завершено', $content);
        $this->assertSame('expired', DB::table('oauth_authorization_requests')->where('nonce_hash', $nonceHash)->value('status'));
        $this->assertSame(0, (int) DB::table('oauth_audit')->where('event', 'authorize.denied')->count());
        $this->assertDatabaseHas('oauth_audit', ['event' => 'authorize.session_lost']);
    }

    public function test_approval_and_denial_states_are_distinct_under_lock(): void
    {
        [$client, , $challenge] = $this->newClient();
        $user = User::query()->where('email', self::EMAIL)->firstOrFail();
        $clientModel = \Nabilet\Modules\OAuth\Models\OAuthClient::query()
            ->where('client_id_hash', \Nabilet\Modules\OAuth\Support\OAuthClientResolver::hash((string) $client['client_id']))
            ->firstOrFail();

        $make = function (string $status, ?\DateTimeInterface $expiresAt = null) use ($clientModel, $user): \Nabilet\Modules\OAuth\Models\OAuthAuthorizationRequest {
            $nonce = bin2hex(random_bytes(16));
            $tx = \Nabilet\Modules\OAuth\Support\OAuthAuthorizationService::createRequest($nonce, [
                'client_id_hash' => (string) $clientModel->client_id_hash,
                'redirect_uri' => self::REDIRECT,
                'code_challenge' => Pkce::challenge(str_repeat('a', 64)),
                'resource' => \Nabilet\Modules\OAuth\Support\OAuthIssuer::resource(),
                'scopes' => ['mcp:read'],
                'state' => 'state',
            ], null);
            $tx->forceFill(['status' => $status, 'user_id' => $user->id, 'expires_at' => $expiresAt ?? now()->addMinutes(10)])->save();

            return $tx;
        };

        // Просроченный pending: approve не выпускает код, deny не пишет denied.
        $expiredApprove = $make('authenticated', now()->subMinute());
        $out = \Nabilet\Modules\OAuth\Support\OAuthAuthorizationService::approveAndIssueCode(
            $expiredApprove, $clientModel, (int) $user->id, ['mcp:read']
        );
        $this->assertSame('expired', $out['outcome']);
        $this->assertSame('expired', $expiredApprove->fresh()?->status);
        $this->assertSame(0, (int) DB::table('oauth_authorization_codes')->count());

        $expiredDeny = $make('pending', now()->subMinute());
        $denyOut = \Nabilet\Modules\OAuth\Support\OAuthAuthorizationService::denyRequest($expiredDeny);
        $this->assertSame('expired', $denyOut['outcome']);
        $this->assertSame('expired', $expiredDeny->fresh()?->status);

        // denied: повторный deny — already_denied, approve — denied (без второго решения).
        $denied = $make('denied');
        $this->assertSame('already_denied', \Nabilet\Modules\OAuth\Support\OAuthAuthorizationService::denyRequest($denied)['outcome']);
        $this->assertSame('denied', \Nabilet\Modules\OAuth\Support\OAuthAuthorizationService::approveAndIssueCode(
            $denied, $clientModel, (int) $user->id, ['mcp:read']
        )['outcome']);

        // code_issued: approve — already, deny — code_issued, повторный код не создаётся.
        $issued = $make('authenticated');
        $first = \Nabilet\Modules\OAuth\Support\OAuthAuthorizationService::approveAndIssueCode(
            $issued, $clientModel, (int) $user->id, ['mcp:read']
        );
        $this->assertSame('issued', $first['outcome']);
        $this->assertNotEmpty($first['code'] ?? '');
        $this->assertSame('already', \Nabilet\Modules\OAuth\Support\OAuthAuthorizationService::approveAndIssueCode(
            $issued, $clientModel, (int) $user->id, ['mcp:read']
        )['outcome']);
        $this->assertSame('code_issued', \Nabilet\Modules\OAuth\Support\OAuthAuthorizationService::denyRequest($issued)['outcome']);
        $this->assertSame(1, (int) DB::table('oauth_authorization_codes')->count());

        // missing: строки нет.
        $missing = new OAuthAuthorizationRequest();
        $missing->id = 99999999;
        $this->assertSame('missing', \Nabilet\Modules\OAuth\Support\OAuthAuthorizationService::denyRequest($missing)['outcome']);
        $this->assertSame('missing', \Nabilet\Modules\OAuth\Support\OAuthAuthorizationService::approveAndIssueCode(
            $missing, $clientModel, (int) $user->id, ['mcp:read']
        )['outcome']);
    }

    public function test_exchange_rolls_back_code_consumption_when_token_creation_fails(): void
    {
        [$client, $verifier, $challenge] = $this->newClient();
        $nonce = $this->startAuthorization($client, $challenge, 'mcp:read');
        $this->login($nonce);
        $location = $this->approve($nonce);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $code = (string) $query['code'];
        $codeHash = \Nabilet\Modules\OAuth\Support\OAuthAuthorizationService::hash($code);

        // Искусственный сбой между погашением кода и созданием access token.
        $failOnce = true;
        DB::listen(static function ($query) use (&$failOnce): void {
            if ($failOnce && str_starts_with(strtolower($query->sql), 'insert into `oauth_access_tokens`')) {
                $failOnce = false;
                throw new \RuntimeException('simulated token creation failure');
            }
        });

        $this->withoutExceptionHandling();
        try {
            $this->postJson('/oauth/token', [
                'grant_type' => 'authorization_code',
                'client_id' => $client['client_id'],
                'code' => $code,
                'code_verifier' => $verifier,
                'redirect_uri' => self::REDIRECT,
            ]);
            $this->fail('Ожидалось исключение при создании токена');
        } catch (\RuntimeException $e) {
            $this->assertSame('simulated token creation failure', $e->getMessage());
        }

        // Транзакция откатилась: код не погашен, токен не создан.
        $this->assertNull(DB::table('oauth_authorization_codes')->where('code_hash', $codeHash)->value('used_at'));
        $this->assertSame(0, (int) DB::table('oauth_access_tokens')->count());

        // Корректный повторный обмен тем же кодом проходит.
        $tokens = $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client['client_id'],
            'code' => $code,
            'code_verifier' => $verifier,
            'redirect_uri' => self::REDIRECT,
        ])->assertOk()->json();
        $this->assertNotEmpty($tokens['access_token'] ?? null);
        $this->assertNotNull(DB::table('oauth_authorization_codes')->where('code_hash', $codeHash)->value('used_at'));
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

    /**
     * Регрессия authorize.approved → authorize.session_lost: истёкший TTL
     * ожидания не отменяет уже выпущенный код. Повторные GET/POST после TTL
     * отвечают «уже обработан», не выпускают второй код и не меняют решение.
     */
    public function test_completed_authorization_survives_ttl_and_repeat_submits_are_idempotent(): void
    {
        [$client, $verifier, $challenge] = $this->newClient();
        $nonce = $this->startAuthorization($client, $challenge, 'mcp:read');
        $this->login($nonce);

        $location = $this->approve($nonce);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertNotEmpty($query['code'] ?? '');
        $this->assertSame(1, (int) DB::table('oauth_authorization_codes')->count());

        $nonceHash = \Nabilet\Modules\OAuth\Support\OAuthAuthorizationService::hash($nonce);
        $expectedTx = substr($nonceHash, 0, 16);
        $this->assertDatabaseHas('oauth_audit', [
            'event' => 'authorize.approved',
            'client_id_hash' => $client['client_id_hash'] ?? \Nabilet\Modules\OAuth\Support\OAuthClientResolver::hash((string) $client['client_id']),
        ]);
        $approved = DB::table('oauth_audit')->where('event', 'authorize.approved')->first();
        $approvedDetails = json_decode((string) $approved->details, true);
        $this->assertSame($expectedTx, $approvedDetails['transaction_id']);
        $this->assertStringNotContainsString(substr($nonce, 0, 12), (string) $approved->details);

        // TTL ожидания истёк уже после выпуска кода.
        DB::table('oauth_authorization_requests')
            ->where('nonce_hash', $nonceHash)
            ->update(['expires_at' => now()->subMinute()]);

        $get = $this->get('/oauth/authorize?nonce=' . $nonce)->assertOk();
        $this->assertStringContainsString('уже обработан', (string) $get->getContent());
        $get->assertHeaderMissing('Location');
        $this->assertSame('code_issued', DB::table('oauth_authorization_requests')->where('nonce_hash', $nonceHash)->value('status'));
        $this->assertSame(1, DB::table('oauth_authorization_codes')->count());
        $this->assertSame(0, (int) DB::table('oauth_audit')->where('event', 'authorize.session_lost')->count());

        $post = $this->post('/oauth/authorize', ['nonce' => $nonce, 'decision' => 'approve'])->assertOk();
        $this->assertStringContainsString('уже обработан', (string) $post->getContent());
        $this->assertSame(1, DB::table('oauth_authorization_codes')->count());
        $this->assertSame(1, (int) DB::table('oauth_audit')->where('event', 'authorize.repeated')->count());

        // Повторный deny не перезаписывает уже принятое решение.
        $this->post('/oauth/authorize', ['nonce' => $nonce, 'decision' => 'deny'])->assertOk();
        $this->assertSame('code_issued', DB::table('oauth_authorization_requests')->where('nonce_hash', $nonceHash)->value('status'));
        $this->assertSame(0, (int) DB::table('oauth_audit')->where('event', 'authorize.denied')->count());
        $this->assertSame(0, (int) DB::table('oauth_audit')->where('event', 'authorize.session_lost')->count());

        // Код из первого редиректа всё ещё обменивается.
        $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client['client_id'],
            'code' => $query['code'],
            'code_verifier' => $verifier,
            'redirect_uri' => self::REDIRECT,
        ])->assertOk()->assertJsonStructure(['access_token', 'refresh_token']);
    }

    public function test_expired_pending_transaction_keeps_client_and_user_context_with_hashed_transaction_id(): void
    {
        [$client, , $challenge] = $this->newClient();
        $nonce = $this->startAuthorization($client, $challenge, 'mcp:read');
        $this->login($nonce);
        $nonceHash = \Nabilet\Modules\OAuth\Support\OAuthAuthorizationService::hash($nonce);
        DB::table('oauth_authorization_requests')
            ->where('nonce_hash', $nonceHash)
            ->update(['expires_at' => now()->subMinute()]);

        $response = $this->get('/oauth/authorize?nonce=' . $nonce)->assertOk();
        $this->assertStringContainsString('истекло', (string) $response->getContent());

        $row = DB::table('oauth_audit')->where('event', 'authorize.session_lost')->orderByDesc('id')->first();
        $this->assertNotNull($row);
        $this->assertNotNull($row->client_id_hash);
        $this->assertNotNull($row->user_id);
        $details = json_decode((string) $row->details, true);
        $this->assertSame('request_expired', $details['error']);
        $this->assertSame(substr($nonceHash, 0, 16), $details['transaction_id']);
        $this->assertSame(16, strlen((string) $details['transaction_id']));
        $this->assertStringNotContainsString(substr($nonce, 0, 12), (string) $row->details);
        $this->assertSame('expired', DB::table('oauth_authorization_requests')->where('nonce_hash', $nonceHash)->value('status'));

        // POST по истёкшей транзакции — та же понятная страница без редиректа.
        $this->post('/oauth/authorize', ['nonce' => $nonce, 'decision' => 'approve'])
            ->assertOk()
            ->assertHeaderMissing('Location')
            ->assertSee('истекло');
        $this->assertSame(0, (int) DB::table('oauth_authorization_codes')->count());
    }

    public function test_missing_transaction_is_reported_as_pending_request_missing_without_client_context(): void
    {
        $nonce = str_repeat('c', 32);
        $response = $this->get('/oauth/authorize?nonce=' . $nonce)->assertOk();
        $this->assertStringContainsString('Сессия авторизации истекла', (string) $response->getContent());
        $this->assertStringNotContainsString('Неизвестный OAuth-клиент', (string) $response->getContent());

        $row = DB::table('oauth_audit')->where('event', 'authorize.session_lost')->orderByDesc('id')->first();
        $this->assertNotNull($row);
        $this->assertNull($row->client_id_hash);
        $this->assertNull($row->user_id);
        $details = json_decode((string) $row->details, true);
        $this->assertSame('pending_request_missing', $details['error']);
        $this->assertSame(
            substr(\Nabilet\Modules\OAuth\Support\OAuthAuthorizationService::hash($nonce), 0, 16),
            $details['transaction_id'],
        );
    }

    public function test_denied_transaction_is_terminal_for_later_get_and_approve(): void
    {
        [$client, , $challenge] = $this->newClient();
        $nonce = $this->startAuthorization($client, $challenge, 'mcp:read');
        $this->login($nonce);

        $deny = $this->post('/oauth/authorize', ['nonce' => $nonce, 'decision' => 'deny']);
        $deny->assertRedirect();
        $this->assertStringContainsString('access_denied', (string) $deny->headers->get('Location'));

        $nonceHash = \Nabilet\Modules\OAuth\Support\OAuthAuthorizationService::hash($nonce);
        $this->assertSame('denied', DB::table('oauth_authorization_requests')->where('nonce_hash', $nonceHash)->value('status'));

        DB::table('oauth_authorization_requests')
            ->where('nonce_hash', $nonceHash)
            ->update(['expires_at' => now()->subMinute()]);

        $get = $this->get('/oauth/authorize?nonce=' . $nonce)->assertOk();
        $this->assertStringContainsString('отклонён', (string) $get->getContent());
        $get->assertHeaderMissing('Location');

        $approveAgain = $this->post('/oauth/authorize', ['nonce' => $nonce, 'decision' => 'approve'])->assertOk();
        $this->assertStringContainsString('отклонён', (string) $approveAgain->getContent());
        $this->assertSame('denied', DB::table('oauth_authorization_requests')->where('nonce_hash', $nonceHash)->value('status'));
        $this->assertSame(0, (int) DB::table('oauth_authorization_codes')->count());
        $this->assertSame(1, (int) DB::table('oauth_audit')->where('event', 'authorize.denied')->count());
        $this->assertSame(0, (int) DB::table('oauth_audit')->where('event', 'authorize.session_lost')->count());
    }

    public function test_saved_consent_auto_issues_code_with_approved_audit(): void
    {
        [$client, $verifier, $challenge] = $this->newClient();
        $nonce = $this->startAuthorization($client, $challenge, 'mcp:read');
        $this->login($nonce);
        $this->approve($nonce);
        $this->assertSame(1, (int) DB::table('oauth_audit')->where('event', 'authorize.approved')->count());

        // Второе подключение того же клиента с теми же правами: после входа
        // согласие уже есть, код выпускается сразу (issueAndRedirect).
        $secondNonce = $this->startAuthorization($client, $challenge, 'mcp:read');
        $this->login($secondNonce);
        $response = $this->get('/oauth/authorize?nonce=' . $secondNonce);
        $response->assertRedirect();
        $location = (string) $response->headers->get('Location');
        $this->assertStringStartsWith(self::REDIRECT, $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertNotEmpty($query['code'] ?? '');
        $this->assertSame(2, (int) DB::table('oauth_audit')->where('event', 'authorize.approved')->count());
        $this->assertSame(2, (int) DB::table('oauth_audit')->where('event', 'authorize.code_issued')->count());

        // Повторный GET с nonce после авто-выпуска — «уже обработан», без второго кода.
        $repeat = $this->get('/oauth/authorize?nonce=' . $secondNonce)->assertOk();
        $this->assertStringContainsString('уже обработан', (string) $repeat->getContent());
        $this->assertSame(2, (int) DB::table('oauth_authorization_codes')->count());
        $this->assertSame(0, (int) DB::table('oauth_audit')->where('event', 'authorize.session_lost')->count());

        $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client['client_id'],
            'code' => $query['code'],
            'code_verifier' => $verifier,
            'redirect_uri' => self::REDIRECT,
        ])->assertOk();
    }

    /**
     * Регрессия первопричины: Chrome блокирует redirect после form POST,
     * если CSP страницы согласия не разрешает origin callback в form-action.
     * Проверяем, что:
     *  - на экране согласия ровно проверенный origin redirect_uri;
     *  - остальные страницы сохраняют строгий form-action 'self';
     *  - подменённый redirect_uri не попадает в CSP;
     *  - OAuth-страницы не рвут window.opener (COOP unsafe-none).
     */
    public function test_consent_csp_allows_only_verified_redirect_origin_and_preserves_opener(): void
    {
        [$client, , $challenge] = $this->newClient();

        // Обычная страница вне OAuth — прежняя политика.
        $home = $this->get('/up')->assertOk();
        $homeCsp = (string) $home->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("form-action 'self';", $homeCsp);
        $this->assertStringNotContainsString('chatgpt.com', $homeCsp);
        $this->assertSame('same-origin', $home->headers->get('Cross-Origin-Opener-Policy'));

        $params = [
            'client_id' => (string) $client['client_id'],
            'redirect_uri' => self::REDIRECT,
            'response_type' => 'code',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'resource' => \Nabilet\Modules\OAuth\Support\OAuthIssuer::resource(),
            'scope' => 'mcp:read',
            'state' => 'csp-state',
        ];
        $loginPage = $this->get('/oauth/authorize?' . http_build_query($params))->assertOk();
        $this->assertSame('unsafe-none', $loginPage->headers->get('Cross-Origin-Opener-Policy'));
        // Страница входа тоже обязана разрешать origin callback: при уже
        // сохранённом согласии цепочка POST login → 303 → GET authorize → 303
        // → callback блокировалась Chrome из-за form-action 'self'.
        $loginCsp = (string) $loginPage->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("form-action 'self' https://chatgpt.com;", $loginCsp);
        $this->assertStringNotContainsString('form-action *', $loginCsp);
        preg_match('/name="nonce" value="([a-f0-9]{32})"/', (string) $loginPage->getContent(), $match);
        $nonce = $match[1];

        $this->login($nonce);

        $consent = $this->get('/oauth/authorize?nonce=' . $nonce)->assertOk();
        $csp = (string) $consent->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("form-action 'self' https://chatgpt.com;", $csp);
        $this->assertStringNotContainsString('form-action *', $csp);
        $this->assertSame('unsafe-none', $consent->headers->get('Cross-Origin-Opener-Policy'));
        $this->assertStringContainsString('no-store', (string) $consent->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-cache', (string) $consent->headers->get('Pragma'));

        // Подменённый redirect_uri отклоняется до создания транзакции и не
        // попадает в CSP.
        $bad = $params;
        $bad['redirect_uri'] = 'https://evil.example/steal';
        $badPage = $this->get('/oauth/authorize?' . http_build_query($bad))->assertOk();
        $badCsp = (string) $badPage->headers->get('Content-Security-Policy');
        $this->assertStringNotContainsString('evil.example', $badCsp);
        $this->assertStringContainsString("form-action 'self';", $badCsp);
        $this->assertStringContainsString('Недопустимый redirect_uri', (string) $badPage->getContent());
    }

    /**
     * Повторное подключение уже существующего клиента с сохранённым
     * согласием: страница входа должна нести разрешённый origin redirect_uri,
     * а неверный вход — возвращать на форму входа с nonce и понятной ошибкой
     * (без зависимости от Referer).
     */
    public function test_login_page_csp_and_saved_consent_repeat_flow(): void
    {
        [$client, $verifier, $challenge] = $this->newClient();
        $nonce = $this->startAuthorization($client, $challenge, 'mcp:read');
        $loginPage = $this->get('/oauth/authorize?nonce=' . $nonce)->assertOk();
        $loginCsp = (string) $loginPage->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("form-action 'self' https://chatgpt.com;", $loginCsp);

        // Неверный вход: 303 обратно на форму входа с тем же nonce и ошибкой.
        $failed = $this->post('/oauth/authorize/login', [
            'nonce' => $nonce,
            'email' => self::EMAIL,
            'password' => 'wrong-password',
        ])->assertStatus(303);
        $this->assertSame(
            rtrim((string) config('app.url'), '/') . '/oauth/authorize?nonce=' . $nonce,
            (string) $failed->headers->get('Location'),
        );
        $this->assertStringContainsString('no-store', (string) $failed->headers->get('Cache-Control'));
        $again = $this->get('/oauth/authorize?nonce=' . $nonce)->assertOk();
        $this->assertStringContainsString('Неверные данные', (string) $again->getContent());
        $this->assertStringContainsString('Не удалось перейти', (string) $again->getContent());

        $this->login($nonce);
        $location = $this->approve($nonce);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertNotEmpty($query['code'] ?? '');
        $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client['client_id'],
            'code' => $query['code'],
            'code_verifier' => $verifier,
            'redirect_uri' => self::REDIRECT,
        ])->assertOk();

        // Повторное подключение того же клиента: login-страница снова с CSP,
        // POST login редиректит на nonce, а GET сразу выпускает код (согласие
        // уже сохранено) без экрана подтверждения.
        $repeatNonce = $this->startAuthorization($client, $challenge, 'mcp:read');
        $repeatLogin = $this->get('/oauth/authorize?nonce=' . $repeatNonce)->assertOk();
        $repeatCsp = (string) $repeatLogin->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("form-action 'self' https://chatgpt.com;", $repeatCsp);
        $post = $this->post('/oauth/authorize/login', [
            'nonce' => $repeatNonce,
            'email' => self::EMAIL,
            'password' => self::PASSWORD,
        ])->assertStatus(303);
        $this->assertSame(
            rtrim((string) config('app.url'), '/') . '/oauth/authorize?nonce=' . $repeatNonce,
            (string) $post->headers->get('Location'),
        );
        $auto = $this->get('/oauth/authorize?nonce=' . $repeatNonce);
        $auto->assertStatus(303);
        $autoLocation = (string) $auto->headers->get('Location');
        $this->assertStringStartsWith(self::REDIRECT, $autoLocation);
        $autoQuery = [];
        parse_str((string) parse_url($autoLocation, PHP_URL_QUERY), $autoQuery);
        $this->assertNotEmpty($autoQuery['code'] ?? '');
        $this->assertSame('unsafe-none', $auto->headers->get('Cross-Origin-Opener-Policy'));
        $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client['client_id'],
            'code' => $autoQuery['code'],
            'code_verifier' => $verifier,
            'redirect_uri' => self::REDIRECT,
        ])->assertOk()->assertJsonStructure(['access_token', 'refresh_token']);
    }

    /**
     * Регрессия E2E-падения на повторном подключении: OAuth-вход хранит
     * subject в сессии (`oauth.subject_user_id`), поэтому `$request->user()`
     * в throttle всегда null. Раньше все запросы делили IP-бакет 10/мин,
     * и после первого подключения повторный GET nonce получал 429.
     * Теперь подтверждённый subject считается отдельным бакетом, а гостевой
     * IP-лимит (перебор формы входа) остаётся в силе.
     */
    public function test_authorize_rate_limit_separates_authenticated_subject_from_guest_ip_bucket(): void
    {
        [$client, , $challenge] = $this->newClient();
        $params = [
            'client_id' => (string) $client['client_id'],
            'redirect_uri' => self::REDIRECT,
            'response_type' => 'code',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'resource' => \Nabilet\Modules\OAuth\Support\OAuthIssuer::resource(),
            'scope' => 'mcp:read',
            'state' => 'rate-limit-state',
        ];
        $authorizeUrl = '/oauth/authorize?' . http_build_query($params);

        // 8 гостевых открытий формы входа + 9-е для нужного nonce.
        for ($i = 0; $i < 8; $i++) {
            $this->get($authorizeUrl)->assertOk();
        }
        $loginPage = $this->get($authorizeUrl)->assertOk();
        preg_match('/name="nonce" value="([a-f0-9]{32})"/', (string) $loginPage->getContent(), $match);
        $nonce = (string) ($match[1] ?? '');
        $this->assertNotSame('', $nonce);

        // 10-й гостевой запрос — POST входа: исчерпывает гостевой бакет 10/мин.
        $this->post('/oauth/authorize/login', [
            'nonce' => $nonce,
            'email' => self::EMAIL,
            'password' => self::PASSWORD,
        ])->assertStatus(303);

        // После входа nonce-запрос идёт в персональный бакет subject, а не в
        // исчерпанный гостевой IP-бакет: должен открыться экран согласия.
        $consent = $this->get('/oauth/authorize?nonce=' . $nonce);
        $consent->assertOk();
        $this->assertStringContainsString('decision', (string) $consent->getContent());

        // Гостевой лимит не ослаблен: новый анонимный запрос с того же IP
        // по-прежнему получает 429.
        $this->flushSession();
        $this->get($authorizeUrl)->assertStatus(429);
    }

    public function test_approve_returns_303_no_store_and_writes_correlated_safe_stages(): void
    {
        [$client, $verifier, $challenge] = $this->newClient();
        $requestId = 'req-oauth-cycle-001';

        $params = [
            'client_id' => (string) $client['client_id'],
            'redirect_uri' => self::REDIRECT,
            'response_type' => 'code',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'resource' => \Nabilet\Modules\OAuth\Support\OAuthIssuer::resource(),
            'scope' => 'mcp:read',
            'state' => 'corr-state',
        ];
        $start = $this->get('/oauth/authorize?' . http_build_query($params), ['X-Request-Id' => $requestId])->assertOk();
        $this->assertSame($requestId, $start->headers->get('X-Request-Id'));
        preg_match('/name="nonce" value="([a-f0-9]{32})"/', (string) $start->getContent(), $match);
        $nonce = $match[1];

        $login = $this->post('/oauth/authorize/login', [
            'nonce' => $nonce,
            'email' => self::EMAIL,
            'password' => self::PASSWORD,
        ], ['X-Request-Id' => $requestId])->assertStatus(303);
        $this->assertSame(
            rtrim((string) config('app.url'), '/') . '/oauth/authorize?nonce=' . $nonce,
            $login->headers->get('Location'),
        );

        // Браузер после 303 открывает экран согласия (это фиксируется в журнале
        // как authorize.consent_shown и несёт CSP с origin callback).
        $consent = $this->get('/oauth/authorize?nonce=' . $nonce, ['X-Request-Id' => $requestId])->assertOk();
        $this->assertStringContainsString('Разрешить', (string) $consent->getContent());

        $approve = $this->post('/oauth/authorize', [
            'nonce' => $nonce,
            'decision' => 'approve',
        ], ['X-Request-Id' => $requestId]);
        $approve->assertStatus(303);
        $location = (string) $approve->headers->get('Location');
        $this->assertStringContainsString('no-store', (string) $approve->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-cache', (string) $approve->headers->get('Pragma'));
        $this->assertSame('unsafe-none', $approve->headers->get('Cross-Origin-Opener-Policy'));

        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $code = (string) ($query['code'] ?? '');
        $this->assertNotSame('', $code);

        // Повторная отправка формы после выдачи кода — та же completed-страница,
        // без второго кода и без редиректа с ошибкой.
        $repeat = $this->post('/oauth/authorize', [
            'nonce' => $nonce,
            'decision' => 'approve',
        ], ['X-Request-Id' => $requestId])->assertOk()->assertHeaderMissing('Location');
        $this->assertStringContainsString('уже обработан', (string) $repeat->getContent());
        $this->assertSame(1, (int) DB::table('oauth_authorization_codes')->count());

        $tokens = $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client['client_id'],
            'code' => $code,
            'code_verifier' => $verifier,
            'redirect_uri' => self::REDIRECT,
        ], ['X-Request-Id' => $requestId])->assertOk()->json();
        $this->assertNotEmpty($tokens['access_token'] ?? null);

        // Сквозные этапы с одним request_id и transaction_id.
        $events = DB::table('oauth_audit')->orderBy('id')->pluck('event')->all();
        foreach ([
            'authorize.started',
            'authorize.client_resolved',
            'authorize.login',
            'authorize.consent_shown',
            'authorize.approved',
            'authorize.code_issued',
            'authorize.redirect_sent',
            'authorize.repeated',
            'token.request_received',
            'token.validation_passed',
            'token.issued',
        ] as $expected) {
            $this->assertContains($expected, $events, 'missing audit event ' . $expected);
        }

        $approved = DB::table('oauth_audit')->where('event', 'authorize.approved')->first();
        $approvedDetails = json_decode((string) $approved->details, true);
        $this->assertSame($requestId, $approvedDetails['request_id'] ?? null);
        $this->assertNotEmpty($approvedDetails['transaction_id'] ?? null);
        $tokenReceived = DB::table('oauth_audit')->where('event', 'token.request_received')->first();
        $tokenDetails = json_decode((string) $tokenReceived->details, true);
        $this->assertSame($requestId, $tokenDetails['request_id'] ?? null);

        // Секреты и код не должны попасть в журнал ни в одном событии.
        $allDetails = (string) DB::table('oauth_audit')->pluck('details')->implode("\n");
        foreach ([
            $code,
            $verifier,
            (string) $tokens['access_token'],
            (string) ($tokens['refresh_token'] ?? ''),
            $nonce,
        ] as $secret) {
            if ($secret === '') {
                continue;
            }
            $this->assertStringNotContainsString($secret, $allDetails);
        }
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
