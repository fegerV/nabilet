<?php

declare(strict_types=1);

namespace Tests\Feature\OAuth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Nabilet\Modules\Core\Users\Models\User;
use Nabilet\Modules\OAuth\Support\OAuthClientResolver;
use Tests\TestCase;

/** Админский раздел OAuth и CIMD. */
final class OAuthAdminTest extends TestCase
{
    use RefreshDatabase;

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
