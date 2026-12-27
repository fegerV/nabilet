<?php

declare(strict_types=1);

namespace Tests\Feature\OAuth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Nabilet\Modules\Core\Support\PublicId;
use Nabilet\Modules\OAuth\Models\OAuthClient;
use Nabilet\Modules\OAuth\Support\OAuthClientResolver;
use Nabilet\Modules\OAuth\Support\OAuthClientJwtAuthentication;
use Tests\TestCase;

/**
 * Аутентификация клиента на /oauth/token: private_key_jwt без assertion,
 * битый assertion и неподдерживаемый метод отклоняются, а в журнал пишется
 * только безопасный код причины без самого assertion/кода/секретов.
 */
final class OAuthTokenClientAuthTest extends TestCase
{
    use RefreshDatabase;

    private const REDIRECT = 'https://chatgpt.com/connector_platform_oauth_redirect';
    private const CLIENT_ID = 'https://chatgpt.test/oauth/client.json';

    public function test_missing_or_malformed_assertion_is_rejected_with_safe_reason(): void
    {
        Http::fake();
        $this->client(OAuthClientJwtAuthentication::METHOD);

        $missing = $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => self::CLIENT_ID,
            'code' => 'mcp_code_do_not_log_me',
            'code_verifier' => str_repeat('v', 64),
            'redirect_uri' => self::REDIRECT,
        ])->assertStatus(401)->assertJsonPath('error', 'invalid_client');

        $this->assertStringNotContainsString('mcp_code_do_not_log_me', (string) $missing->getContent());
        $this->assertReason('client_assertion_missing');

        $malformed = $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => self::CLIENT_ID,
            'code' => 'mcp_code_do_not_log_me',
            'code_verifier' => str_repeat('v', 64),
            'redirect_uri' => self::REDIRECT,
            'client_assertion_type' => 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer',
            'client_assertion' => 'not-a-jwt.assertion-value',
        ])->assertStatus(401)->assertJsonPath('error', 'invalid_client');

        $this->assertStringNotContainsString('assertion-value', (string) $malformed->getContent());
        $this->assertReason('invalid_token');

        $journal = (string) json_encode(DB::table('oauth_audit')->get(['details'])->all());
        $this->assertStringNotContainsString('assertion-value', $journal);
        $this->assertStringNotContainsString('mcp_code_do_not_log_me', $journal);
        Http::assertNothingSent();
    }

    public function test_unsupported_client_auth_method_is_rejected_with_reason(): void
    {
        Http::fake();
        $this->client('unsupported_method');

        $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => self::CLIENT_ID,
            'code' => 'mcp_code_x',
            'code_verifier' => str_repeat('v', 64),
            'redirect_uri' => self::REDIRECT,
        ])->assertStatus(401)->assertJsonPath('error', 'invalid_client');

        $this->assertReason('unsupported_auth_method');
        Http::assertNothingSent();
    }

    public function test_dcr_issues_only_public_clients_matching_advertised_methods(): void
    {
        Http::fake();

        $this->postJson('/oauth/register', [
            'client_name' => 'Secret Client',
            'redirect_uris' => [self::REDIRECT],
            'token_endpoint_auth_method' => 'client_secret_post',
        ])->assertStatus(400)->assertJsonPath('error', 'invalid_client_metadata');

        $this->postJson('/oauth/register', [
            'client_name' => 'Basic Client',
            'redirect_uris' => [self::REDIRECT],
            'token_endpoint_auth_method' => 'client_secret_basic',
        ])->assertStatus(400)->assertJsonPath('error', 'invalid_client_metadata');

        $public = $this->postJson('/oauth/register', [
            'client_name' => 'Public Client',
            'redirect_uris' => [self::REDIRECT],
            'token_endpoint_auth_method' => 'none',
        ])->assertCreated()->json();
        $this->assertArrayNotHasKey('client_secret', $public);
        $this->assertSame('none', $public['token_endpoint_auth_method']);
        $this->assertSame(0, (int) DB::table('oauth_clients')->whereNotNull('client_secret_hash')->count());
        Http::assertNothingSent();
    }

    public function test_legacy_client_secret_client_can_still_authenticate_at_token_endpoint(): void
    {
        Http::fake();
        $client = $this->client('client_secret_post');
        $client->forceFill(['client_secret_hash' => hash('sha256', 'legacy-secret')])->save();

        // Неверный секрет отклоняется до выдачи grant.
        $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => self::CLIENT_ID,
            'client_secret' => 'wrong-secret',
            'code' => 'mcp_code_x',
            'code_verifier' => str_repeat('v', 64),
            'redirect_uri' => self::REDIRECT,
        ])->assertStatus(401)->assertJsonPath('error', 'invalid_client');
        $this->assertReason('invalid_client_secret');

        // Верный секрет проходит аутентификацию клиента и дальше падает уже на
        // неизвестном коде (invalid_grant), а не на invalid_client.
        $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => self::CLIENT_ID,
            'client_secret' => 'legacy-secret',
            'code' => 'mcp_code_x',
            'code_verifier' => str_repeat('v', 64),
            'redirect_uri' => self::REDIRECT,
        ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    private function assertReason(string $reason): void
    {
        $row = DB::table('oauth_audit')
            ->where('event', 'token.exchange_failed')
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($row);
        $details = json_decode((string) $row->details, true);
        $this->assertSame('invalid_client', $details['error']);
        $this->assertSame($reason, $details['reason']);
    }

    private function client(string $method): OAuthClient
    {
        /** @var OAuthClient */
        return OAuthClient::query()->create([
            'public_id' => PublicId::generate(),
            'client_id' => self::CLIENT_ID,
            'client_id_hash' => OAuthClientResolver::hash(self::CLIENT_ID),
            'name' => 'Token Auth Test Client',
            'type' => 'cimd',
            'redirect_uris' => [self::REDIRECT],
            'grant_types' => ['authorization_code'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => $method,
            'jwks_uri' => 'https://chatgpt.test/oauth/jwks.json',
            // Кеш CIMD свежий: resolve() берёт клиента из БД без сети.
            'metadata' => ['_fetched_at' => now()->timestamp],
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
