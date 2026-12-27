<?php

declare(strict_types=1);

namespace Tests\Feature\OAuth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Nabilet\Modules\Core\Users\Models\User;
use Nabilet\Modules\OAuth\Support\CimdNetworkPolicy;
use Nabilet\Modules\OAuth\Support\OAuthClientResolver;
use Tests\TestCase;

/** Админский раздел OAuth и CIMD. */
final class OAuthAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // CIMD резолвит хост реальным DNS до сетевого запроса; тесты должны
        // работать без сети. Подменяется только резолвер адресов.
        $this->app->instance(CimdNetworkPolicy::class, new class extends CimdNetworkPolicy {
            public function addresses(string $host): array
            {
                $host = strtolower(trim($host, '[]'));

                return str_ends_with($host, '.invalid') ? [] : ['93.184.216.34'];
            }
        });
    }

    public function test_platform_admin_can_manage_clients_and_diagnostics(): void
    {
        $user = $this->user('platform@oauth.test', true, ['platform@oauth.test']);
        $this->actingAs($user, 'api')
            ->getJson('/api/v1/admin/oauth/settings')->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.checks.token', true);

        $response = $this->actingAs($user, 'api')->postJson('/api/v1/admin/oauth/clients', [
            'name' => 'ChatGPT',
            'redirect_uris' => ['https://chatgpt.com/connector_platform_oauth_redirect'],
        ])->assertCreated();
        $this->assertNotEmpty($response->json('data.client_id'));
        $id = (int) $response->json('data.id');

        $this->actingAs($user, 'api')->getJson('/api/v1/admin/oauth/clients')->assertOk()
            ->assertJsonFragment(['name' => 'ChatGPT']);
        $this->actingAs($user, 'api')->getJson('/api/v1/admin/oauth/diagnostics')->assertOk()
            ->assertJsonPath('data.checks.pkce_s256', true);
        $this->actingAs($user, 'api')->getJson('/api/v1/admin/oauth/instructions')->assertOk()
            ->assertJsonPath('data.client_config.mcp.nabilet.oauth.pkce', 'S256');

        $this->actingAs($user, 'api')->deleteJson('/api/v1/admin/oauth/clients/' . $id)->assertOk();
        $this->assertDatabaseMissing('oauth_clients', ['id' => $id]);
    }

    public function test_ordinary_admin_cannot_change_oauth_server_settings(): void
    {
        $user = $this->user('ordinary@oauth.test', false, []);

        $this->actingAs($user, 'api')->getJson('/api/v1/admin/oauth/settings')->assertStatus(403);
        $this->actingAs($user, 'api')->postJson('/api/v1/admin/oauth/clients', [
            'name' => 'Evil', 'redirect_uris' => ['https://evil.example/cb'],
        ])->assertStatus(403);

        // Обзор выданных авторизаций и журнал доступны админу организации.
        $this->actingAs($user, 'api')->getJson('/api/v1/admin/oauth/authorizations')->assertOk();
        $this->actingAs($user, 'api')->getJson('/api/v1/admin/oauth/audit')->assertOk();
    }

    public function test_cimd_client_is_resolved_from_its_metadata_document(): void
    {
        $documentUrl = 'https://chatgpt.com/oauth/client.json';
        \Illuminate\Support\Facades\Http::fake([
            $documentUrl => \Illuminate\Support\Facades\Http::response([
                'client_id' => $documentUrl,
                'client_name' => 'ChatGPT MCP',
                'redirect_uris' => ['https://chatgpt.com/connector_platform_oauth_redirect'],
                'grant_types' => ['authorization_code'],
                'response_types' => ['code'],
                'token_endpoint_auth_method' => 'none',
                'token_endpoint_auth_methods_supported' => ['none'],
            ]),
        ]);

        $client = OAuthClientResolver::resolve($documentUrl);
        $this->assertNotNull($client);
        $this->assertSame('cimd', $client->type);
        $this->assertSame('ChatGPT MCP', $client->name);
        $this->assertSame(
            ['https://chatgpt.com/connector_platform_oauth_redirect'],
            $client->redirect_uris,
        );
        // Повторное разрешение не делает второй сетевой запрос.
        $this->assertSame($client->id, OAuthClientResolver::resolve($documentUrl)?->id);
        \Illuminate\Support\Facades\Http::assertSentCount(1);
    }

    public function test_admin_can_toggle_registration_methods_and_probe_cimd_without_secrets(): void
    {
        $user = $this->user('probe@oauth.test', true, ['probe@oauth.test']);
        $settings = $this->actingAs($user, 'api')->patchJson('/api/v1/admin/oauth/settings', [
            'cimd_enabled' => false,
            'dcr_enabled' => true,
        ])->assertOk()->json('data');
        $this->assertFalse($settings['cimd_enabled']);
        $this->assertTrue($settings['dcr_enabled']);

        $url = 'https://chatgpt.com/oauth/client.json';
        \Illuminate\Support\Facades\Http::fake([
            $url => \Illuminate\Support\Facades\Http::response([
                'client_id' => $url,
                'client_name' => 'ChatGPT',
                'redirect_uris' => ['https://chatgpt.com/connector_platform_oauth_redirect'],
            ]),
        ]);
        $probe = $this->actingAs($user, 'api')->postJson('/api/v1/admin/oauth/cimd/probe', ['url' => $url])
            ->assertOk()->json('data');
        $this->assertFalse($probe['enabled']);
        $this->assertSame('feature_disabled', $probe['error']);
        $this->assertStringNotContainsString('token', json_encode($probe));

        $this->actingAs($user, 'api')->patchJson('/api/v1/admin/oauth/settings', [
            'cimd_enabled' => true,
            'dcr_enabled' => true,
        ])->assertOk();
    }

    public function test_cimd_redirect_to_private_host_is_rejected_before_request(): void
    {
        $url = 'https://chatgpt.com/oauth/client.json';
        \Illuminate\Support\Facades\Http::fakeSequence()
            ->push('', 302, ['Location' => 'http://127.0.0.1/admin/secret.json'])
            ->push('{"client_id":"https://chatgpt.com/oauth/client.json","redirect_uris":["https://chatgpt.com/cb"]}', 200);

        $this->assertNull(OAuthClientResolver::resolve($url));
        $this->assertDatabaseHas('oauth_audit', [
            'event' => 'cimd.unsafe_host',
        ]);
    }

    public function test_cimd_document_with_mismatched_client_id_is_rejected(): void
    {
        $url = 'https://chatgpt.com/oauth/evil.json';
        \Illuminate\Support\Facades\Http::fake([
            $url => \Illuminate\Support\Facades\Http::response([
                'client_id' => 'https://evil.example/client.json',
                'redirect_uris' => ['https://chatgpt.com/cb'],
            ]),
        ]);

        $this->assertNull(OAuthClientResolver::resolve($url));
    }

    public function test_cimd_dns_failure_is_closed_even_with_legacy_unsafe_options(): void
    {
        config(['oauth.cimd_dns_check' => false, 'oauth.cimd_allow_unresolvable_hosts' => true]);
        \Illuminate\Support\Facades\Http::fake();
        $this->assertNull(OAuthClientResolver::resolve('https://unresolvable.invalid/client.json'));
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_cimd_expired_metadata_is_refreshed_without_changing_identity(): void
    {
        $url = 'https://chatgpt.com/oauth/client.json';
        \Illuminate\Support\Facades\Http::fakeSequence()
            ->push([
                'client_id' => $url,
                'redirect_uris' => ['https://chatgpt.com/old'],
                'token_endpoint_auth_method' => 'none',
                'token_endpoint_auth_methods_supported' => ['none'],
            ])
            ->push([
                'client_id' => $url,
                'redirect_uris' => ['https://chatgpt.com/new'],
                'token_endpoint_auth_method' => 'none',
                'token_endpoint_auth_methods_supported' => ['none'],
            ]);
        $first = OAuthClientResolver::resolve($url);
        $this->assertNotNull($first);
        $this->travel(2)->hours();
        $second = OAuthClientResolver::resolve($url);
        $this->assertSame($first->id, $second?->id);
        $this->assertSame($first->public_id, $second?->public_id);
        $this->assertSame(['https://chatgpt.com/new'], $second?->redirect_uris);
        \Illuminate\Support\Facades\Http::assertSentCount(2);
        $this->travelBack();
    }

    public function test_cimd_private_key_jwt_is_preferred_from_supported_methods_and_kept_on_refresh(): void
    {
        $url = 'https://chatgpt.com/oauth/client.json';
        $jwks = 'https://chatgpt.com/oauth/jwks.json';
        $document = [
            'client_id' => $url,
            'client_name' => 'ChatGPT Private Key JWT',
            'redirect_uris' => ['https://chatgpt.com/connector_platform_oauth_redirect'],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            // Явный token_endpoint_auth_method не задан: выбор идёт по списку,
            // и private_key_jwt приоритетнее none.
            'token_endpoint_auth_methods_supported' => ['none', 'private_key_jwt'],
            'jwks_uri' => $jwks,
        ];
        \Illuminate\Support\Facades\Http::fakeSequence()
            ->push($document)
            ->push($document);

        $first = OAuthClientResolver::resolve($url);
        $this->assertNotNull($first);
        $this->assertSame('private_key_jwt', $first->token_endpoint_auth_method);
        $this->assertSame($jwks, $first->jwks_uri);

        // Повторное разрешение после истечения кеша не сбрасывает метод на none.
        $this->travel(2)->hours();
        $second = OAuthClientResolver::resolve($url);
        $this->assertSame($first->id, $second?->id);
        $this->assertSame('private_key_jwt', $second?->token_endpoint_auth_method);
        \Illuminate\Support\Facades\Http::assertSentCount(2);
        $this->travelBack();
    }

    public function test_cimd_rejects_unsafe_jwks_uri_and_incompatible_auth_method(): void
    {
        $unsafeUrl = 'https://chatgpt.com/oauth/unsafe.json';
        $incompatibleUrl = 'https://chatgpt.com/oauth/incompatible.json';
        \Illuminate\Support\Facades\Http::fake([
            $unsafeUrl => \Illuminate\Support\Facades\Http::response([
                'client_id' => $unsafeUrl,
                'redirect_uris' => ['https://chatgpt.com/connector_platform_oauth_redirect'],
                'token_endpoint_auth_method' => 'private_key_jwt',
                'jwks_uri' => 'http://127.0.0.1/jwks.json',
            ]),
            $incompatibleUrl => \Illuminate\Support\Facades\Http::response([
                'client_id' => $incompatibleUrl,
                'redirect_uris' => ['https://chatgpt.com/connector_platform_oauth_redirect'],
                'token_endpoint_auth_methods_supported' => ['client_secret_basic'],
            ]),
        ]);

        $this->assertNull(OAuthClientResolver::resolve($unsafeUrl));
        $unsafeAudit = DB::table('oauth_audit')
            ->where('event', 'cimd.invalid_document')
            ->where('client_id_hash', OAuthClientResolver::hash($unsafeUrl))
            ->first();
        $this->assertNotNull($unsafeAudit);
        $unsafeDetails = json_decode((string) $unsafeAudit->details, true);
        $this->assertSame('unsafe_jwks_uri', $unsafeDetails['error']);
        $this->assertSame('cimd.invalid_document', $unsafeDetails['result']);
        $this->assertStringNotContainsString('127.0.0.1', (string) $unsafeAudit->details);

        $this->assertNull(OAuthClientResolver::resolve($incompatibleUrl));
        $incompatibleAudit = DB::table('oauth_audit')
            ->where('event', 'cimd.invalid_document')
            ->where('client_id_hash', OAuthClientResolver::hash($incompatibleUrl))
            ->first();
        $this->assertNotNull($incompatibleAudit);
        $incompatibleDetails = json_decode((string) $incompatibleAudit->details, true);
        $this->assertSame('auth_method_incompatible', $incompatibleDetails['error']);
        \Illuminate\Support\Facades\Http::assertSentCount(2);
    }

    public function test_cimd_probe_reports_safe_failure_stage_and_parsed_method(): void
    {
        $url = 'https://chatgpt.com/oauth/probe.json';
        \Illuminate\Support\Facades\Http::fakeSequence()
            ->push('', 503)
            ->push([
                'client_id' => $url,
                'client_name' => 'Probed Client',
                'redirect_uris' => ['https://chatgpt.com/connector_platform_oauth_redirect'],
                'token_endpoint_auth_method' => 'private_key_jwt',
                'token_endpoint_auth_methods_supported' => ['none', 'private_key_jwt'],
                'jwks_uri' => 'https://chatgpt.com/oauth/jwks.json',
            ]);

        $failed = OAuthClientResolver::probe($url);
        $this->assertFalse($failed['loaded']);
        $this->assertSame('fetch_or_validation_failed', $failed['error']);
        $this->assertSame('http_503', $failed['stage']);

        $ok = OAuthClientResolver::probe($url);
        $this->assertTrue($ok['loaded']);
        $this->assertTrue($ok['document_valid']);
        $this->assertSame('private_key_jwt', $ok['auth_method']);
        $this->assertTrue($ok['jwks_uri_present']);
        $this->assertSame(['https://chatgpt.com/connector_platform_oauth_redirect'], $ok['redirect_uris']);
        $this->assertNull($ok['error']);
        $this->assertNull($ok['stage']);

        $invalid = OAuthClientResolver::probe('http://insecure.example/client.json');
        $this->assertSame('invalid_cimd_url', $invalid['error']);
        $this->assertSame('url_check', $invalid['stage']);
    }

    public function test_platform_admin_can_create_serve_and_delete_ephemeral_qa_cimd_fixture(): void
    {
        config(['app.url' => 'https://staging.example']);
        $user = $this->user('fixture@oauth.test', true, ['fixture@oauth.test']);
        $n = rtrim(strtr(base64_encode(random_bytes(256)), '+/', '-_'), '=');
        $e = rtrim(strtr(base64_encode("\x01\x00\x01"), '+/', '-_'), '=');

        $created = $this->actingAs($user, 'api')->postJson('/api/v1/admin/oauth/qa-fixture', [
            'stamp' => 'cimd-test-123456',
            'redirect_uris' => ['https://chatgpt.com/connector_platform_oauth_redirect'],
            'jwks' => [['kty' => 'RSA', 'kid' => 'qa-kid', 'n' => $n, 'e' => $e]],
        ])->assertStatus(201)->json('data');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', (string) $created['id']);
        $this->assertSame(
            'https://staging.example/oauth/qa-fixtures/' . $created['id'] . '/client.json',
            $created['client_id'],
        );

        $document = $this->getJson('/oauth/qa-fixtures/' . $created['id'] . '/client.json')->assertOk()->json();
        $this->assertSame($created['client_id'], $document['client_id']);
        $this->assertSame('private_key_jwt', $document['token_endpoint_auth_method']);
        $this->assertSame(['private_key_jwt'], $document['token_endpoint_auth_methods_supported']);
        $this->assertSame($created['jwks_uri'], $document['jwks_uri']);
        $this->assertStringStartsWith('QA Staging OAuth CIMD ', (string) $document['client_name']);

        $jwks = $this->getJson('/oauth/qa-fixtures/' . $created['id'] . '/jwks.json')->assertOk()->json();
        $this->assertSame('RSA', $jwks['keys'][0]['kty']);
        $this->assertSame('qa-kid', $jwks['keys'][0]['kid']);
        $this->assertArrayNotHasKey('d', $jwks['keys'][0]);

        $this->actingAs($user, 'api')
            ->deleteJson('/api/v1/admin/oauth/qa-fixture/' . $created['id'])
            ->assertOk()
            ->assertJsonPath('data.deleted', true);
        $this->getJson('/oauth/qa-fixtures/' . $created['id'] . '/client.json')->assertStatus(404);

        // Приватные компоненты JWK отклоняются.
        $this->actingAs($user, 'api')->postJson('/api/v1/admin/oauth/qa-fixture', [
            'stamp' => 'cimd-test-123456',
            'redirect_uris' => ['https://chatgpt.com/connector_platform_oauth_redirect'],
            'jwks' => [['kty' => 'RSA', 'kid' => 'qa-kid', 'n' => $n, 'e' => $e, 'd' => $n]],
        ])->assertStatus(422);

        // Обычный админ организации не может создавать QA-фикстуры.
        $ordinary = $this->user('ordinary-fixture@oauth.test', false, ['fixture@oauth.test']);
        $this->actingAs($ordinary, 'api')->postJson('/api/v1/admin/oauth/qa-fixture', [
            'stamp' => 'cimd-test-123456',
            'redirect_uris' => ['https://chatgpt.com/connector_platform_oauth_redirect'],
            'jwks' => [['kty' => 'RSA', 'kid' => 'qa-kid', 'n' => $n, 'e' => $e]],
        ])->assertStatus(403);
    }

    private function user(string $email, bool $platform, array $admins): User
    {
        config(['nabilet.platform_admins' => $admins, 'nabilet.single_tenant_admin' => false]);
        $now = now()->toDateTimeString();
        $orgId = (int) DB::table('organizations')->insertGetId([
            'public_id' => (string) Str::ulid()->toBase32(),
            'name' => 'OAuth Admin Org', 'slug' => 'oauth-admin-' . Str::random(6),
            'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $userId = (int) DB::table('users')->insertGetId([
            'public_id' => (string) Str::ulid()->toBase32(),
            'email' => $email, 'password' => Hash::make('password123'),
            'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $roleId = (int) (DB::table('roles')->where('slug', 'admin')->value('id')
            ?? DB::table('roles')->insertGetId(['name' => 'Администратор', 'slug' => 'admin']));
        DB::table('user_roles')->insert([
            'user_id' => $userId, 'organization_id' => $orgId, 'role_id' => $roleId, 'created_at' => $now,
        ]);
        DB::table('user_organization')->insert([
            'user_id' => $userId, 'organization_id' => $orgId, 'role_id' => $roleId, 'created_at' => $now,
        ]);

        /** @var User $user */
        $user = User::query()->findOrFail($userId);

        return $user;
    }
}
