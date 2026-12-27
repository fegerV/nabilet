<?php

declare(strict_types=1);

namespace Tests\Feature\Agent;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Nabilet\Modules\Agent\Mcp\NabiletAgentServer;
use Nabilet\Modules\Agent\Mcp\Tools\GetApiCapabilitiesTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetApplicationVersionTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetBackupStatusTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetErrorStatisticsTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetLastRestoreTool;
use Nabilet\Modules\Agent\Mcp\Tools\DiagnosticsTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetMcpDiagnosticsTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetMigrationStatusTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetOAuthDiagnosticsTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetReleaseIdentityTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetSchedulerStatusTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetStorageStatusTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetSystemDiagnosticReportTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetTestCapabilitiesTool;
use Nabilet\Modules\Agent\Mcp\Tools\SearchErrorsTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetRestorePlanTool;
use Nabilet\Modules\Agent\Mcp\Tools\ListBackupsTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetCronStatusTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetDatabaseStatusTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetFailedJobsTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetInstallationReportTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetIntegrationStatusTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetModuleStatusTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetQueueStatusTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetRecentErrorsTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetRouteStatusTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetSystemRequirementsTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetSystemStatusTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetUpdateStatusTool;
use Nabilet\Modules\Agent\Mcp\Tools\RunReadonlySelfcheckTool;
use Nabilet\Modules\Core\Users\Models\User;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/**
 * Диагностические инструменты MCP: состав, аннотации и обезличенность.
 *
 * Все инструменты этой группы обязаны быть read-only — клиент вызывает их без
 * подтверждения человека, поэтому любая запись или утечка секрета здесь
 * недопустима. Тест проверяет и объявление, и фактический ответ.
 */
class AgentDiagnosticsToolsTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<class-string> */
    private const DIAGNOSTICS = [
        GetApplicationVersionTool::class,
        GetSystemStatusTool::class,
        GetSystemRequirementsTool::class,
        GetCronStatusTool::class,
        GetQueueStatusTool::class,
        GetRecentErrorsTool::class,
        GetFailedJobsTool::class,
        GetDatabaseStatusTool::class,
        GetModuleStatusTool::class,
        GetIntegrationStatusTool::class,
        GetBackupStatusTool::class,
        ListBackupsTool::class,
        GetLastRestoreTool::class,
        GetRestorePlanTool::class,
        GetUpdateStatusTool::class,
        GetApiCapabilitiesTool::class,
        GetInstallationReportTool::class,
        RunReadonlySelfcheckTool::class,
        GetRouteStatusTool::class,
        GetReleaseIdentityTool::class,
        GetMigrationStatusTool::class,
        GetStorageStatusTool::class,
        GetSchedulerStatusTool::class,
        GetOAuthDiagnosticsTool::class,
        GetMcpDiagnosticsTool::class,
        GetErrorStatisticsTool::class,
        SearchErrorsTool::class,
        GetTestCapabilitiesTool::class,
        GetSystemDiagnosticReportTool::class,
    ];

    public function test_all_diagnostic_tools_are_registered_and_annotated_read_only(): void
    {
        $user = $this->seedStaff();

        NabiletAgentServer::actingAs($user)->tools()->assertRegistered(self::DIAGNOSTICS);

        foreach (self::DIAGNOSTICS as $toolClass) {
            $attributes = (new \ReflectionClass($toolClass))->getAttributes(IsReadOnly::class);
            $this->assertNotEmpty($attributes, "{$toolClass} должен быть #[IsReadOnly].");
        }
    }

    public function test_version_and_requirements_report_no_secrets(): void
    {
        $user = $this->seedStaff();

        NabiletAgentServer::actingAs($user)
            ->tool(GetApplicationVersionTool::class)
            ->assertOk()
            ->assertStructuredContentPath('data.version', (string) config('nabilet.version'))
            ->assertStructuredContentMissingPaths([
                'data.env',
                'data.app_key',
            ]);

        NabiletAgentServer::actingAs($user)
            ->tool(GetSystemRequirementsTool::class)
            ->assertOk()
            ->assertStructuredContentPath('data.php.minimum', '8.3.0')
            ->assertStructuredContentMissingPaths([
                'data.env',
                'data.db_password',
            ]);
    }

    public function test_system_status_and_selfcheck_are_read_only(): void
    {
        $user = $this->seedStaff();

        NabiletAgentServer::actingAs($user)
            ->tool(GetSystemStatusTool::class)
            ->assertOk()
            ->assertStructuredContentPath('data.status', fn (string $status) => in_array($status, ['ok', 'degraded', 'down'], true));

        NabiletAgentServer::actingAs($user)
            ->tool(RunReadonlySelfcheckTool::class)
            ->assertOk()
            ->assertStructuredContentPath('data.ok', fn (bool $ok) => is_bool($ok));
    }

    public function test_queue_and_failed_jobs_never_expose_payloads(): void
    {
        $user = $this->seedStaff();

        // В проваленной задаче лежат секреты: агент не должен их увидеть.
        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(),
            'connection' => 'database',
            'queue' => 'default',
            'payload' => json_encode(['email' => 'secret@example.test', 'token' => 'secret-token-123']),
            'exception' => 'RuntimeException: secret-token-123',
            'failed_at' => now()->toDateTimeString(),
        ]);

        NabiletAgentServer::actingAs($user)
            ->tool(GetQueueStatusTool::class)
            ->assertOk()
            ->assertStructuredContentPath('data.pending_jobs', fn ($value) => is_int($value));

        NabiletAgentServer::actingAs($user)
            ->tool(GetFailedJobsTool::class, ['limit' => 50])
            ->assertOk()
            ->assertStructuredContentPath('data.entries.0.queue', 'default')
            ->assertStructuredContentMissingPaths([
                'data.entries.0.payload',
                'data.entries.0.exception',
            ]);
    }

    public function test_installation_report_is_anonymous(): void
    {
        $user = $this->seedStaff();

        NabiletAgentServer::actingAs($user)
            ->tool(GetInstallationReportTool::class)
            ->assertOk()
            ->assertStructuredContentPath('data.application.version', (string) config('nabilet.version'))
            ->assertStructuredContentMissingPaths([
                'data.integrations.payments.yookassa.secret_key',
                'data.integrations.smtp.password',
                'data.database.password',
            ]);

        NabiletAgentServer::actingAs($user)
            ->tool(GetApiCapabilitiesTool::class)
            ->assertOk()
            ->assertStructuredContentPath('data.transport', 'Streamable HTTP');
    }

    public function test_route_status_reports_critical_routes_without_calling_them(): void
    {
        $user = $this->seedStaff();

        NabiletAgentServer::actingAs($user)
            ->tool(GetRouteStatusTool::class)
            ->assertOk()
            ->assertStructuredContentCount(4, 'data.critical')
            ->assertStructuredContentPath('data.critical.0.present', true)
            ->assertStructuredContentPath('data.critical.1.present', true);
    }

    public function test_admin_connection_endpoint_lists_real_tools_and_checks_route(): void
    {
        $user = $this->seedStaff();

        $response = $this->actingAs($user, 'api')
            ->getJson('/api/v1/admin/agent/connection')
            ->assertOk()
            ->assertJsonPath('data.checks.route_registered', true)
            ->assertJsonPath('data.checks.active_tokens', 0)
            ->assertJsonPath('data.transport', 'Streamable HTTP');

        $groups = $response->json('data.groups');
        $this->assertContains('sales_summary', array_column($groups['core'], 'name'));
        // Состав берётся из реестра сервера: жёсткое число расходилось при
        // каждом добавлении инструмента.
        $registry = (new \ReflectionProperty(NabiletAgentServer::class, 'tools'))->getDefaultValue();
        $diagnostics = array_filter(
            $registry,
            static fn (string $class): bool => is_subclass_of($class, DiagnosticsTool::class),
        );
        $this->assertCount(count($diagnostics), $groups['diagnostics']);
        $this->assertGreaterThanOrEqual(18, count($groups['diagnostics']));
        $this->assertTrue($groups['diagnostics'][0]['read_only']);
    }

    public function test_connection_check_sees_an_active_agent_token(): void
    {
        $user = $this->seedStaff();
        $user->createToken('agent', ['agent:read']);

        $this->actingAs($user, 'api')
            ->getJson('/api/v1/admin/agent/connection')
            ->assertOk()
            ->assertJsonPath('data.checks.active_tokens', 1)
            ->assertJsonPath('data.checks.ok', true);
    }

    public function test_backup_list_and_restore_plan_are_read_only_and_anonymous(): void
    {
        $user = $this->seedStaff();
        config(['nabilet.platform_admins' => [$user->email], 'nabilet.single_tenant_admin' => false]);

        $dir = storage_path('app/backups');
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $name = 'db_' . date('Y-m-d_H-i-s') . '_mcp_test.sql';
        file_put_contents($dir . '/' . $name, 'CREATE TABLE t (id INT);');

        try {
            NabiletAgentServer::actingAs($user)
                ->tool(ListBackupsTool::class, ['limit' => 5])
                ->assertOk()
                ->assertStructuredContentPath('data.available', true)
                ->assertStructuredContentPath('data.count', fn ($v) => is_int($v) && $v >= 1)
                ->assertStructuredContentMissingPaths([
                    'data.items.0.content',
                    'data.items.0.hash',
                ]);

            NabiletAgentServer::actingAs($user)
                ->tool(GetLastRestoreTool::class)
                ->assertOk()
                ->assertStructuredContentPath('data.available', true);

            // План для несуществующей копии: отказ без исполнения и без утечек.
            NabiletAgentServer::actingAs($user)
                ->tool(GetRestorePlanTool::class, ['file' => $name . '.missing.zip', 'target' => 'full'])
                ->assertOk()
                ->assertStructuredContentPath('ok', false);
        } finally {
            @unlink($dir . '/' . $name);
        }
    }

    public function test_readiness_reports_local_checks_without_http_or_secrets(): void
    {
        $user = $this->seedStaff();
        \Illuminate\Support\Facades\Http::fake();

        $response = $this->actingAs($user, 'api')
            ->getJson('/api/v1/admin/agent/readiness')
            ->assertOk()
            ->assertJsonPath('data.ok', true)
            ->assertJsonStructure([
                'data' => [
                    'ok', 'checked_at', 'message',
                    'checks' => [['key', 'label', 'ok', 'detail']],
                    'steps' => [['key', 'label', 'description', 'done']],
                    'summary' => ['connected_apps', 'last_authorization_attempt'],
                ],
            ]);

        $checks = collect($response->json('data.checks'))->keyBy('key');
        // Ни один обязательный пункт не должен падать на тестовой конфигурации:
        // APP_URL https, миграции применены, discovery и метаданные на месте.
        $this->assertTrue((bool) $checks['mcp_route']['ok']);
        $this->assertTrue((bool) $checks['mcp_oauth_guard']['ok']);
        $this->assertTrue((bool) $checks['discovery_routes']['ok']);
        $this->assertTrue((bool) $checks['protected_resource_metadata']['ok']);
        $this->assertTrue((bool) $checks['authorization_server_metadata']['ok']);
        $this->assertTrue((bool) $checks['https']['ok']);
        $this->assertTrue((bool) $checks['oauth_tables']['ok']);
        $this->assertTrue((bool) $checks['client_registration']['ok']);

        $steps = collect($response->json('data.steps'))->keyBy('key');
        $this->assertSame(['endpoint', 'oauth', 'client', 'verified'], array_keys($steps->all()));
        $this->assertTrue((bool) $steps['endpoint']['done']);
        $this->assertTrue((bool) $steps['oauth']['done']);
        $this->assertFalse((bool) $steps['client']['done']);
        $this->assertFalse((bool) $steps['verified']['done']);

        $body = (string) $response->getContent();
        $this->assertStringNotContainsString((string) config('app.key'), $body);
        $this->assertStringNotContainsString((string) config('database.connections.mysql.password'), $body);
        $this->assertStringNotContainsString('APP_KEY', $body);
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_oauth_overview_lists_only_active_deduplicated_apps_and_safe_attempts(): void
    {
        $user = $this->seedStaff();
        $now = now();
        $clientOne = str_repeat('a', 64);
        $clientTwo = str_repeat('b', 64);

        DB::table('oauth_clients')->insert([
            [
                'public_id' => (string) Str::ulid()->toBase32(),
                'client_id' => 'https://chatgpt.test/oauth/client.json',
                'client_id_hash' => $clientOne,
                'name' => 'ChatGPT',
                'type' => 'cimd',
                'redirect_uris' => json_encode(['https://chatgpt.com/connector_platform_oauth_redirect']),
                'token_endpoint_auth_method' => 'private_key_jwt',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'public_id' => (string) Str::ulid()->toBase32(),
                'client_id' => 'https://other.test/oauth/client.json',
                'client_id_hash' => $clientTwo,
                'name' => 'Other App',
                'type' => 'cimd',
                'redirect_uris' => json_encode(['https://other.test/callback']),
                'token_endpoint_auth_method' => 'none',
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        $tokenRow = static function (string $hash, string $client, ?string $revoked, string $expires) use ($user, $now): array {
            return [
                'token_hash' => hash('sha256', $hash),
                'client_id_hash' => $client,
                'user_id' => (int) $user->id,
                'scopes' => json_encode(['mcp:read']),
                'audience' => url('/mcp'),
                'expires_at' => $expires,
                'revoked_at' => $revoked,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        };
        DB::table('oauth_access_tokens')->insert([
            // Две активные записи одного приложения и пользователя (ротация
            // refresh-токена) сворачиваются в одну строку.
            $tokenRow('t1', $clientOne, null, $now->copy()->addHour()->toDateTimeString()),
            $tokenRow('t2', $clientOne, null, $now->copy()->addHours(2)->toDateTimeString()),
            // Второе приложение — отдельная строка.
            $tokenRow('t3', $clientTwo, null, $now->copy()->addHour()->toDateTimeString()),
            // Отозванный и просроченный токены не считаются подключениями.
            $tokenRow('t4', $clientTwo, $now->toDateTimeString(), $now->copy()->addHour()->toDateTimeString()),
            $tokenRow('t5', $clientTwo, null, $now->copy()->subMinute()->toDateTimeString()),
        ]);

        $auditRow = static function (string $event, array $details, ?string $clientHash = null) use ($now): void {
            DB::table('oauth_audit')->insert([
                'user_id' => null,
                'client_id_hash' => $clientHash,
                'event' => $event,
                'details' => json_encode($details),
                'created_at' => $now,
            ]);
        };
        $auditRow('authorize.started', ['scopes' => 'mcp:read'], $clientOne);
        $auditRow('token.exchange_failed', [
            'error' => 'invalid_client',
            'reason' => 'client_assertion_missing',
            // Запрещённые поля: даже если запись попала в журнал в обход
            // whitelist, API не должен их отдавать.
            'access_token' => 'secret-access-token-value',
            'refresh_token' => 'secret-refresh-token-value',
            'code' => 'mcp_code_secret_value',
            'client_secret' => 'secret-client-secret-value',
        ], $clientOne);

        $response = $this->actingAs($user, 'api')
            ->getJson('/api/v1/admin/agent/oauth-overview')
            ->assertOk()
            ->assertJsonPath('data.connected_apps_count', 2)
            ->assertJsonCount(2, 'data.connected_apps')
            ->assertJsonPath('data.mcp_status.connected', true)
            ->assertJsonPath('data.mcp_status.tools_verified', false)
            ->assertJsonPath('data.last_authorization_attempt.event', 'token.exchange_failed')
            ->assertJsonPath('data.last_authorization_attempt.result', 'error')
            ->assertJsonPath('data.last_authorization_attempt.details.reason', 'client_assertion_missing')
            ->assertJsonPath('data.last_authorization_attempt.client_name', 'ChatGPT');

        $apps = collect($response->json('data.connected_apps'))->keyBy('client_name');
        $this->assertSame(['mcp:read'], $apps['ChatGPT']['scopes']);
        $this->assertSame('connected', $apps['ChatGPT']['status']);
        $this->assertNotNull($apps['Other App'] ?? null);

        // Ни токенов, ни кодов, ни секретов — ни в одном из полей ответа.
        $body = (string) $response->getContent();
        foreach ([
            'secret-access-token-value',
            'secret-refresh-token-value',
            'mcp_code_secret_value',
            'secret-client-secret-value',
        ] as $secret) {
            $this->assertStringNotContainsString($secret, $body);
        }
        $details = $response->json('data.last_authorization_attempt.details');
        $this->assertArrayNotHasKey('access_token', $details);
        $this->assertArrayNotHasKey('code', $details);
        $this->assertArrayNotHasKey('client_secret', $details);
        $recent = $response->json('data.recent_attempts');
        $this->assertIsArray($recent);
        $this->assertArrayNotHasKey('access_token', $recent[0]['details']);

        $steps = collect($response->json('data.steps'))->keyBy('key');
        $this->assertTrue((bool) $steps['client']['done']);
        $this->assertFalse((bool) $steps['verified']['done']);
    }

    public function test_mcp_tools_status_is_separate_from_connected_token_status(): void
    {
        $user = $this->seedStaff();
        $now = now();
        $insertAudit = static function (string $event, array $details) use ($now): void {
            DB::table('oauth_audit')->insert([
                'user_id' => null,
                'client_id_hash' => null,
                'event' => $event,
                'details' => json_encode($details),
                'created_at' => $now,
            ]);
        };

        // Токена нет: нет ни подключения, ни проверенных инструментов.
        $empty = $this->actingAs($user, 'api')->getJson('/api/v1/admin/agent/oauth-overview')->assertOk();
        $this->assertFalse((bool) $empty->json('data.mcp_status.connected'));
        $this->assertFalse((bool) $empty->json('data.mcp_status.tools_verified'));
        $this->assertNull($empty->json('data.mcp_status.last_tool_call_at'));
        $emptySteps = collect($empty->json('data.steps'))->keyBy('key');
        $this->assertFalse((bool) $emptySteps['client']['done']);
        $this->assertFalse((bool) $emptySteps['verified']['done']);

        // tools/list без вызова инструмента не доказывает работоспособность.
        $insertAudit('mcp.tools_list', ['method' => 'tools/list', 'result' => 'ok', 'request_id' => 'req-mcp-0001']);
        $listed = $this->actingAs($user, 'api')->getJson('/api/v1/admin/agent/oauth-overview')->assertOk();
        $this->assertFalse((bool) $listed->json('data.mcp_status.tools_verified'));

        // Успешный tools/call — отдельный зелёный статус.
        $insertAudit('mcp.tools_call', ['method' => 'tools/call', 'result' => 'ok', 'request_id' => 'req-mcp-0002']);
        $called = $this->actingAs($user, 'api')->getJson('/api/v1/admin/agent/oauth-overview')->assertOk();
        $this->assertTrue((bool) $called->json('data.mcp_status.tools_verified'));
        $this->assertNotNull($called->json('data.mcp_status.last_tool_call_at'));
        $calledSteps = collect($called->json('data.steps'))->keyBy('key');
        $this->assertTrue((bool) $calledSteps['verified']['done']);
    }

    public function test_last_authorization_attempt_classifies_stages_safely(): void
    {
        $user = $this->seedStaff();
        $now = now();
        $insert = static function (string $event, array $details) use ($now): void {
            DB::table('oauth_audit')->insert([
                'user_id' => null,
                'client_id_hash' => null,
                'event' => $event,
                'details' => json_encode($details),
                'created_at' => $now,
            ]);
        };
        $result = fn (): ?string => $this->actingAs($user, 'api')
            ->getJson('/api/v1/admin/agent/oauth-overview')
            ->assertOk()
            ->json('data.last_authorization_attempt.result');

        $insert('authorize.started', ['scopes' => 'mcp:read']);
        $this->assertSame('in_progress', $result());

        $insert('authorize.approved', ['result' => 'approved']);
        $this->assertSame('ok', $result());

        $insert('authorize.code_issued', ['transaction_id' => str_repeat('a', 16)]);
        $this->assertSame('ok', $result());

        $insert('authorize.repeated', ['result' => 'already_issued']);
        $this->assertSame('ok', $result());

        $insert('authorize.session_lost', ['error' => 'request_expired']);
        $this->assertSame('error', $result());

        $insert('cimd.loaded', ['result' => 'cimd.loaded']);
        $this->assertSame('ok', $result());

        $insert('cimd.invalid_document', ['error' => 'unsafe_jwks_uri']);
        $this->assertSame('error', $result());

        // Обычные MCP-события не считаются попыткой авторизации: последняя
        // попытка остаётся за cimd.invalid_document.
        $insert('mcp.tools_call', ['result' => 'ok']);
        $this->actingAs($user, 'api')
            ->getJson('/api/v1/admin/agent/oauth-overview')
            ->assertOk()
            ->assertJsonPath('data.last_authorization_attempt.event', 'cimd.invalid_document');
    }

    public function test_diagnostic_report_wraps_payload_and_embeds_connection_readiness(): void
    {
        $user = $this->seedStaff();

        $response = $this->actingAs($user, 'api')
            ->getJson('/api/v1/admin/agent/diagnostic-report')
            ->assertOk()
            ->assertJsonPath('data.agent_connection.endpoint', url('/mcp'))
            ->assertJsonPath('data.agent_connection.readiness.ok', true)
            ->assertJsonStructure([
                'data' => [
                    'agent_connection' => [
                        'endpoint',
                        'readiness' => ['ok', 'checks', 'steps', 'summary'],
                        'oauth_overview' => ['last_authorization_attempt'],
                    ],
                ],
            ]);

        // Отчёт обезличен: нет ключей приложения и паролей БД.
        $body = (string) $response->getContent();
        $this->assertStringNotContainsString((string) config('app.key'), $body);
        $this->assertStringNotContainsString((string) config('database.connections.mysql.password'), $body);
    }

    private function seedStaff(): User
    {
        $now = now()->toDateTimeString();
        $organizationId = (int) DB::table('organizations')->insertGetId([
            'public_id' => (string) Str::ulid()->toBase32(),
            'name' => 'MCP Diagnostics Org',
            'slug' => 'org-mcp-' . Str::random(5),
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $userId = (int) DB::table('users')->insertGetId([
            'public_id' => (string) Str::ulid()->toBase32(),
            'email' => 'mcp-diag-' . Str::random(5) . '@example.test',
            'first_name' => 'Diagnostics',
            'last_name' => 'User',
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $roleId = (int) (DB::table('roles')->where('slug', 'admin')->value('id')
            ?? DB::table('roles')->insertGetId(['name' => 'Администратор', 'slug' => 'admin']));
        DB::table('user_roles')->insert([
            'user_id' => $userId,
            'organization_id' => $organizationId,
            'role_id' => $roleId,
            'created_at' => $now,
        ]);
        DB::table('user_organization')->insert([
            'user_id' => $userId,
            'organization_id' => $organizationId,
            'role_id' => $roleId,
            'created_at' => $now,
        ]);

        /** @var User $user */
        $user = User::query()->findOrFail($userId);
        $user->withAccessToken(new PersonalAccessToken(['name' => 'test', 'token' => hash('sha256', 'test'), 'abilities' => [
            'agent:read', 'agent:system:read', 'agent:content:read', 'agent:events:write',
            'agent:schemas:publish', 'agent:refunds:write', 'agent:actions:confirm', 'agent:content:write',
            ]]));

        return $user;
    }
}
