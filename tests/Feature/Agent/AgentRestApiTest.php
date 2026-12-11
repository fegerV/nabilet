<?php

declare(strict_types=1);

namespace Tests\Feature\Agent;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Nabilet\Modules\Agent\Support\AgentCapabilities;
use Nabilet\Modules\Core\Users\Models\User;
use Tests\TestCase;

/**
 * REST-API ИИ-агента для GPT Actions (персональный токен).
 */
final class AgentRestApiTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'agent-rest@example.test';
    private const PASSWORD = 'long-enough-password';

    protected function setUp(): void
    {
        parent::setUp();
        $this->staff();
    }

    public function test_requires_bearer_token(): void
    {
        $this->getJson('/api/v1/agent/ping')->assertStatus(401);
    }

    public function test_token_without_agent_abilities_is_forbidden(): void
    {
        $user = User::query()->where('email', self::EMAIL)->firstOrFail();
        $token = $user->createToken('plain', ['orders:read'])->plainTextToken;

        $this->getJson('/api/v1/agent/ping', ['Authorization' => 'Bearer '.$token])
            ->assertStatus(403);
    }

    public function test_read_only_endpoints_work_with_agent_read(): void
    {
        $user = User::query()->where('email', self::EMAIL)->firstOrFail();
        $token = $user->createToken('agent', [AgentCapabilities::READ])->plainTextToken;
        $h = ['Authorization' => 'Bearer '.$token];

        $this->getJson('/api/v1/agent/ping', $h)->assertOk()->assertJsonPath('data.pong', true);
        $this->getJson('/api/v1/agent/server-time', $h)->assertOk()->assertJsonPath('data.timezone', date_default_timezone_get());
        $this->getJson('/api/v1/agent/events', $h)->assertOk()->assertJsonPath('data.count', 0);
        $this->getJson('/api/v1/agent/orders', $h)->assertOk()->assertJsonPath('data.count', 0);

        $tools = $this->getJson('/api/v1/agent/tools', $h)->assertOk()->json('data.tools');
        $names = array_column($tools, 'name');
        $this->assertContains('search_events', $names);
        $this->assertNotContains('get_system_status', $names);
    }

    public function test_refund_prepares_action_and_requires_confirmation(): void
    {
        $user = User::query()->where('email', self::EMAIL)->firstOrFail();
        $token = $user->createToken('agent', [
            AgentCapabilities::READ,
            AgentCapabilities::REFUNDS_WRITE,
            AgentCapabilities::ACTIONS_CONFIRM,
        ])->plainTextToken;
        $h = ['Authorization' => 'Bearer '.$token];

        $orgId = (int) DB::table('user_organization')->where('user_id', $user->id)->value('organization_id');

        // Реальный заказ в организации (без него подготовка возврата невозможна).
        $orderPublicId = (string) Str::ulid()->toBase32();
        $now = now();
        DB::table('orders')->insert([
            'public_id' => $orderPublicId,
            'order_number' => 'NB-AGENT-001',
            'organization_id' => $orgId,
            'status' => 'paid',
            'payment_status' => 'succeeded',
            'currency' => 'RUB',
            'subtotal_amount' => 1000,
            'discount_amount' => 0,
            'bonus_amount' => 0,
            'fee_amount' => 0,
            'total_amount' => 1000,
            'customer_email' => 'buyer@example.test',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Подготовка — создаёт действие, ничего не списывает.
        $resp = $this->postJson('/api/v1/agent/actions/refund', [
            'order_public_id' => $orderPublicId,
            'reason' => 'тест',
            'organization_id' => $orgId,
        ], $h)->assertStatus(202)->json('data');

        $this->assertSame('pending_approval', $resp['status']);
        $this->assertNotEmpty($resp['action_public_id']);

        // Без одобрения человеком confirm обязан отказать.
        $this->postJson('/api/v1/agent/actions/'.$resp['action_public_id'].'/confirm', [], $h)
            ->assertStatus(422);
    }

    public function test_openapi_schema_is_generated_for_import(): void
    {
        $user = User::query()->where('email', self::EMAIL)->firstOrFail();
        $token = $user->createToken('agent', [AgentCapabilities::READ])->plainTextToken;

        $schema = $this->getJson('/api/v1/agent/openapi.json', ['Authorization' => 'Bearer '.$token])
            ->assertOk()->json();

        $this->assertSame('3.0.3', $schema['openapi']);
        $this->assertArrayHasKey('/ping', $schema['paths']);
        $this->assertArrayHasKey('/actions/refund', $schema['paths']);
        $this->assertArrayHasKey('BearerAuth', $schema['components']['securitySchemes']);
    }

    private function staff(): User
    {
        $orgId = (int) DB::table('organizations')->insertGetId([
            'public_id' => (string) Str::ulid()->toBase32(),
            'name' => 'Agent REST Org', 'slug' => 'agent-rest-'.Str::random(6),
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
