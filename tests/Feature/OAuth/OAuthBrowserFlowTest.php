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
use Nabilet\Modules\OAuth\Support\OAuthClientResolver;
use Nabilet\Modules\OAuth\Support\OAuthIssuer;
use Tests\TestCase;

final class OAuthBrowserFlowTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'browser-oauth@example.test';
    private const PASSWORD = 'long-enough-password';
    private const REDIRECT = 'https://chatgpt.com/connector_platform_oauth_redirect';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'nabilet.platform_admins' => [self::EMAIL],
            'nabilet.single_tenant_admin' => false,
        ]);
        $this->app->instance(CimdNetworkPolicy::class, new class extends CimdNetworkPolicy {
            public function addresses(string $host): array
            {
                $host = strtolower(trim($host, '[]'));
                return str_ends_with($host, '.invalid') ? [] : ['93.184.216.34'];
            }
        });
        $this->staff();
    }

    public function test_browser_flow_with_long_state_and_replayed_code(): void
    {
        list($client, $verifier, $challenge) = $this->newClient();
        $longState = str_repeat('s', 1500);

        $params = [
            'client_id' => (string) $client['client_id'],
            'redirect_uri' => self::REDIRECT,
            'response_type' => 'code',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'resource' => OAuthIssuer::resource(),
            'scope' => 'mcp:read offline_access',
            'state' => $longState,
        ];
        $response = $this->get('/oauth/authorize?' . http_build_query($params))->assertOk();
        preg_match('/name="nonce" value="([a-f0-9]{32})"/', (string) $response->getContent(), $match);
        $nonce = $match[1];

        $this->post('/oauth/authorize/login', [
            'nonce' => $nonce,
            'email' => self::EMAIL,
            'password' => self::PASSWORD,
        ])->assertRedirect();

        $location = $this->post('/oauth/authorize', [
            'nonce' => $nonce,
            'decision' => 'approve',
        ])->assertRedirect()->headers->get('Location');

        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame($longState, $query['state']);
        $this->assertSame(OAuthIssuer::issuer(), $query['iss']);

        $tokens = $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client['client_id'],
            'code' => $query['code'],
            'code_verifier' => $verifier,
            'redirect_uri' => self::REDIRECT,
            'resource' => $params['resource'],
        ])->assertOk()->json();
        $this->assertNotEmpty($tokens['access_token']);

        $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client['client_id'],
            'code' => $query['code'],
            'code_verifier' => $verifier,
            'redirect_uri' => self::REDIRECT,
            'resource' => $params['resource'],
        ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_cimd_client_browser_flow(): void
    {
        $url = 'https://chatgpt.com/oauth/client.json';
        Http::fake([
            $url => Http::response([
                'client_id' => $url,
                'client_name' => 'ChatGPT',
                'redirect_uris' => [self::REDIRECT],
                'grant_types' => ['authorization_code', 'refresh_token'],
                'response_types' => ['code'],
                'token_endpoint_auth_method' => 'none',
                'token_endpoint_auth_methods_supported' => ['none'],
            ]),
        ]);

        $client = OAuthClientResolver::resolve($url);
        $this->assertNotNull($client);

        $verifier = str_repeat('a', 64);
        $challenge = Pkce::challenge($verifier);

        $params = [
            'client_id' => $url,
            'redirect_uri' => self::REDIRECT,
            'response_type' => 'code',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'resource' => OAuthIssuer::resource(),
            'scope' => 'mcp:read',
            'state' => 'xyz',
        ];
        $response = $this->get('/oauth/authorize?' . http_build_query($params))->assertOk();
        preg_match('/name="nonce" value="([a-f0-9]{32})"/', (string) $response->getContent(), $match);
        $nonce = $match[1];

        $this->post('/oauth/authorize/login', [
            'nonce' => $nonce,
            'email' => self::EMAIL,
            'password' => self::PASSWORD,
        ])->assertRedirect();

        $location = $this->post('/oauth/authorize', [
            'nonce' => $nonce,
            'decision' => 'approve',
        ])->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $url,
            'code' => $query['code'],
            'code_verifier' => $verifier,
            'redirect_uri' => self::REDIRECT,
            'resource' => $params['resource'],
        ])->assertOk()->assertJsonStructure(['access_token']);
    }

    /**
     * Регрессия сценария «authorize.approved → session_lost»: после успешного
     * одобрения повторный GET/POST с тем же nonce (обновление страницы,
     * двойной клик, ретрай MCP-клиента) не должен писать session_lost —
     * транзакция живёт на сервере, а не в PHP-сессии. Даже после потери
     * сессии (новый процесс/другой воркер) запрос находит транзакцию и
     * отвечает «уже обработан», а не «сессия потеряна».
     */
    public function test_approved_authorization_does_not_record_session_lost_on_revisit(): void
    {
        list($client, $verifier, $challenge) = $this->newClient();

        $params = [
            'client_id' => (string) $client['client_id'],
            'redirect_uri' => self::REDIRECT,
            'response_type' => 'code',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'resource' => OAuthIssuer::resource(),
            'scope' => 'mcp:read offline_access',
            'state' => 'regression-state',
        ];
        $response = $this->get('/oauth/authorize?' . http_build_query($params))->assertOk();
        preg_match('/name="nonce" value="([a-f0-9]{32})"/', (string) $response->getContent(), $match);
        $nonce = $match[1];

        $this->post('/oauth/authorize/login', [
            'nonce' => $nonce,
            'email' => self::EMAIL,
            'password' => self::PASSWORD,
        ])->assertRedirect();

        $location = $this->post('/oauth/authorize', [
            'nonce' => $nonce,
            'decision' => 'approve',
        ])->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url((string) $location, PHP_URL_QUERY), $query);
        $this->assertNotEmpty($query['code'] ?? '');
        $this->assertSame(1, (int) DB::table('oauth_audit')->where('event', 'authorize.approved')->count());

        // Повторный GET с тем же nonce после одобрения.
        $this->get('/oauth/authorize?nonce=' . $nonce)->assertOk();
        $this->assertSame(0, (int) DB::table('oauth_audit')->where('event', 'authorize.session_lost')->count());

        // «Новый процесс»: PHP-сессия потеряна, но серверная транзакция — нет.
        $this->flushSession();
        $this->get('/oauth/authorize?nonce=' . $nonce)->assertOk();
        $this->assertSame(0, (int) DB::table('oauth_audit')->where('event', 'authorize.session_lost')->count());

        // Повторная отправка approve без сессии после выдачи кода: завершённая
        // страница без ложного редиректа login_required на callback ChatGPT,
        // второй код не выпускается и session_lost не пишется.
        $repeat = $this->post('/oauth/authorize', ['nonce' => $nonce, 'decision' => 'approve'])
            ->assertOk()
            ->assertHeaderMissing('Location');
        $this->assertStringContainsString('уже обработан', (string) $repeat->getContent());
        $this->assertSame(0, (int) DB::table('oauth_audit')->where('event', 'authorize.session_lost')->count());
        $this->assertSame(1, (int) DB::table('oauth_audit')->where('event', 'authorize.approved')->count());
        $this->assertSame(1, (int) DB::table('oauth_authorization_codes')->count());
    }

    /**
     * Повторная авторизация существующего CIMD-клиента с сохранённым
     * согласием: страница входа разрешает origin callback, после входа код
     * выдаётся автоматически без второго экрана согласия.
     */
    public function test_cimd_client_repeat_authorization_uses_saved_consent(): void
    {
        $url = 'https://chatgpt.com/oauth/client.json';
        Http::fake([
            $url => Http::response([
                'client_id' => $url,
                'client_name' => 'ChatGPT',
                'redirect_uris' => [self::REDIRECT],
                'grant_types' => ['authorization_code', 'refresh_token'],
                'response_types' => ['code'],
                'token_endpoint_auth_method' => 'none',
                'token_endpoint_auth_methods_supported' => ['none'],
            ]),
        ]);

        $client = OAuthClientResolver::resolve($url);
        $this->assertNotNull($client);
        $verifier = str_repeat('b', 64);
        $challenge = Pkce::challenge($verifier);
        $params = [
            'client_id' => $url,
            'redirect_uri' => self::REDIRECT,
            'response_type' => 'code',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'resource' => OAuthIssuer::resource(),
            'scope' => 'mcp:read offline_access',
            'state' => 'cimd-state',
        ];

        // Первое подключение: вход → согласие → approve → код.
        $first = $this->get('/oauth/authorize?' . http_build_query($params))->assertOk();
        $firstCsp = (string) $first->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("form-action 'self' https://chatgpt.com;", $firstCsp);
        preg_match('/name="nonce" value="([a-f0-9]{32})"/', (string) $first->getContent(), $match);
        $nonce = $match[1];
        $this->post('/oauth/authorize/login', [
            'nonce' => $nonce,
            'email' => self::EMAIL,
            'password' => self::PASSWORD,
        ])->assertStatus(303);
        $consent = $this->get('/oauth/authorize?nonce=' . $nonce)->assertOk();
        $this->assertStringContainsString("form-action 'self' https://chatgpt.com;", (string) $consent->headers->get('Content-Security-Policy'));
        $location = $this->post('/oauth/authorize', ['nonce' => $nonce, 'decision' => 'approve'])
            ->assertStatus(303)->headers->get('Location');
        parse_str((string) parse_url((string) $location, PHP_URL_QUERY), $query);
        $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $url,
            'code' => $query['code'],
            'code_verifier' => $verifier,
            'redirect_uri' => self::REDIRECT,
        ])->assertOk();

        // Повторное подключение того же CIMD-клиента: согласие уже сохранено.
        $second = $this->get('/oauth/authorize?' . http_build_query($params))->assertOk();
        preg_match('/name="nonce" value="([a-f0-9]{32})"/', (string) $second->getContent(), $match);
        $secondNonce = $match[1];
        $secondCsp = (string) $second->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("form-action 'self' https://chatgpt.com;", $secondCsp);
        $loginPost = $this->post('/oauth/authorize/login', [
            'nonce' => $secondNonce,
            'email' => self::EMAIL,
            'password' => self::PASSWORD,
        ])->assertStatus(303);
        $this->assertSame(
            rtrim((string) config('app.url'), '/') . '/oauth/authorize?nonce=' . $secondNonce,
            (string) $loginPost->headers->get('Location'),
        );
        $auto = $this->get('/oauth/authorize?nonce=' . $secondNonce)->assertStatus(303);
        $autoLocation = (string) $auto->headers->get('Location');
        $this->assertStringStartsWith(self::REDIRECT, $autoLocation);
        $autoQuery = [];
        parse_str((string) parse_url($autoLocation, PHP_URL_QUERY), $autoQuery);
        $this->assertNotEmpty($autoQuery['code'] ?? '');
        $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $url,
            'code' => $autoQuery['code'],
            'code_verifier' => $verifier,
            'redirect_uri' => self::REDIRECT,
        ])->assertOk()->assertJsonStructure(['access_token', 'refresh_token']);
    }

    private function newClient(): array
    {
        $response = $this->postJson('/oauth/register', [
            'client_name' => 'Browser MCP client',
            'redirect_uris' => [self::REDIRECT],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_method' => 'none',
        ])->assertCreated()->json();

        $verifier = str_repeat("a", 64);
        $challenge = Pkce::challenge($verifier);

        return [$response, $verifier, $challenge];
    }

    private function staff(): void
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
    }
}
