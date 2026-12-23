<?php

declare(strict_types=1);

namespace Tests\Feature\QA;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Nabilet\Modules\QA\Jobs\RunTestScenarioJob;
use Nabilet\Modules\QA\Services\TestRunner;
use Nabilet\Modules\QA\Support\TestRunStore;
use Nabilet\Modules\QA\Support\TestScenarioRegistry;
use Nabilet\Tests\Support\StaffAuth;
use Tests\TestCase;

/**
 * QA / Testing Center: реестр сценариев, хранилище запусков, режимы
 * diagnostics/sandbox и безопасность админских маршрутов.
 */
final class QATest extends TestCase
{
    use RefreshDatabase;
    use StaffAuth;

    protected function tearDown(): void
    {
        $dir = TestRunStore::dir();
        foreach (glob($dir . '/*.json') ?: [] as $f) {
            @unlink($f);
        }
        parent::tearDown();
    }

    public function test_registry_is_stable_and_mutating_scenarios_are_sandbox_only(): void
    {
        $ids = TestScenarioRegistry::ids();
        $this->assertContains('diagnostics.homepage', $ids);
        $this->assertContains('sandbox.ticket_purchase', $ids);
        $this->assertNotEmpty($ids);

        foreach ($ids as $id) {
            $scenario = TestScenarioRegistry::get($id);
            $this->assertNotEmpty($scenario['steps'], $id . ': шаги не пусты');
            $this->assertContains($scenario['mode'], [TestScenarioRegistry::MODE_DIAGNOSTICS, TestScenarioRegistry::MODE_SANDBOX]);
            if ($scenario['mutates']) {
                $this->assertSame(TestScenarioRegistry::MODE_SANDBOX, $scenario['mode'], $id . ': изменение данных только в sandbox');
            }
        }
    }

    public function test_run_store_roundtrip(): void
    {
        $run = TestRunStore::create('diagnostics.storage_writable', [
            ['label' => 'storage', 'state' => 'pending', 'detail' => ''],
            ['label' => 'bootstrap/cache', 'state' => 'pending', 'detail' => ''],
        ], 'diagnostics');

        $this->assertSame(TestRunStore::STATE_QUEUED, $run['state']);
        $this->assertSame('diagnostics.storage_writable', $run['scenario']);

        $run['state'] = TestRunStore::STATE_RUNNING;
        $run['steps'][0]['state'] = 'done';
        TestRunStore::write($run);

        $reloaded = TestRunStore::read($run['id']);
        $this->assertNotNull($reloaded);
        $this->assertSame(TestRunStore::STATE_RUNNING, $reloaded['state']);
        $this->assertSame('done', $reloaded['steps'][0]['state']);

        $this->assertTrue(TestRunStore::delete($run['id']));
        $this->assertNull(TestRunStore::read($run['id']));
    }

    public function test_run_store_counts_created_within_window(): void
    {
        $run = TestRunStore::create('diagnostics.storage_writable', [
            ['label' => 'storage', 'state' => 'pending', 'detail' => ''],
        ], 'diagnostics');
        $this->assertGreaterThanOrEqual(1, TestRunStore::countCreatedWithin(3600));
        $this->assertSame(0, TestRunStore::countCreatedWithin(-1));
        TestRunStore::delete($run['id']);
    }

    public function test_diagnostics_scenario_runs_without_mutating_data(): void
    {
        $runner = app(TestRunner::class);
        $result = $runner->run('diagnostics.storage_writable', static function (): void {
        });

        $this->assertCount(3, $result['steps']);
        $this->assertSame('diagnostics', $result['mode']);
        $this->assertIsBool($result['ok']);
        $this->assertNull($result['error']);
    }

    public function test_sandbox_scenario_is_rejected_when_sandbox_not_configured(): void
    {
        Config::set('qa.sandbox_enabled', false);
        $runner = app(TestRunner::class);

        $result = $runner->run('sandbox.ticket_purchase', static function (): void {
        });

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('SANDBOX_NOT_CONFIGURED', (string) ($result['error_message'] ?? $result['error'] ?? ''));
    }

    public function test_admin_qa_routes_require_platform_admin(): void
    {
        $this->getJson('/api/v1/admin/qa/scenarios')->assertStatus(401);
        $this->getJson('/api/v1/admin/qa/report')->assertStatus(401);

        $orgId = (int) \Illuminate\Support\Facades\DB::table('organizations')->insertGetId([
            'public_id' => (string) \Illuminate\Support\Str::ulid()->toBase32(),
            'name' => 'Org',
            'slug' => 'org-' . \Illuminate\Support\Str::random(6),
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $userId = $this->organizationAdmin($orgId);
        $this->actingAs(\Nabilet\Modules\Core\Users\Models\User::query()->findOrFail($userId), 'api')
            ->getJson('/api/v1/admin/qa/scenarios')
            ->assertStatus(403);
        $this->getJson('/api/v1/admin/qa/report')->assertStatus(403);
    }

    public function test_platform_admin_can_export_sanitized_qa_report(): void
    {
        $orgId = $this->organization();
        $this->actingAsStaff($orgId);

        $response = $this->getJson('/api/v1/admin/qa/report')->assertOk();
        $disposition = (string) $response->headers->get('Content-Disposition');
        $this->assertStringContainsString('attachment', $disposition);
        $this->assertStringContainsString('nabilet-qa-report-', $disposition);

        $report = $response->json();
        $this->assertIsArray($report);
        foreach (['version', 'commit_sha', 'database', 'modules', 'routes', 'cron', 'queue', 'updates', 'tests', 'qa'] as $key) {
            $this->assertArrayHasKey($key, $report, 'В отчёте нет раздела ' . $key);
        }
        $this->assertArrayHasKey('sandbox', $report['qa']);
        $this->assertArrayHasKey('scenarios', $report['qa']);
        $this->assertArrayHasKey('runs', $report['qa']);

        $json = (string) json_encode($report, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString((string) config('app.key'), $json, 'APP_KEY не должен попадать в отчёт');
    }

    public function test_platform_admin_can_run_a_diagnostic_scenario(): void
    {
        Queue::fake();
        $orgId = $this->organization();
        $this->actingAsStaff($orgId);

        $response = $this->postJson('/api/v1/admin/qa/runs', [
            'scenario' => 'diagnostics.storage_writable',
        ])->assertStatus(202);

        $runId = $response->json('data.id');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{16}$/', $runId ?: '');
        Queue::assertPushed(RunTestScenarioJob::class, static fn (RunTestScenarioJob $job): bool => $job->scenario === 'diagnostics.storage_writable');

        $this->getJson('/api/v1/admin/qa/runs/' . $runId)->assertOk();
    }

    public function test_store_sanitize_removes_nested_secrets(): void
    {
        $value = [
            'steps' => [
                ['label' => 'db', 'state' => 'failed', 'detail' => 'DB_PASSWORD=rootpass на хосте db.example.com'],
            ],
            'error_message' => 'buyer@example.com заказал билет с токеном abc123',
            'nested' => ['token' => 'super-secret-token-value'],
        ];

        $sanitized = TestRunStore::sanitize($value);
        $json = json_encode($sanitized, JSON_UNESCAPED_UNICODE);

        $this->assertStringNotContainsString('rootpass', $json);
        $this->assertStringNotContainsString('super-secret-token-value', $json);
        $this->assertStringNotContainsString('buyer@example.com', $json);
    }

    public function test_unknown_scenario_is_rejected(): void
    {
        $orgId = $this->organization();
        $this->actingAsStaff($orgId);

        $this->postJson('/api/v1/admin/qa/runs', [
            'scenario' => 'diagnostics.unknown',
        ])->assertStatus(422);
    }

    /** Организация + staff-админ (не platform admin). */
    private function organization(): int
    {
        return (int) \Illuminate\Support\Facades\DB::table('organizations')->insertGetId([
            'public_id' => (string) \Illuminate\Support\Str::ulid()->toBase32(),
            'name' => 'Org',
            'slug' => 'org-' . \Illuminate\Support\Str::random(6),
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function organizationAdmin(int $orgId): int
    {
        $roleId = (int) \Illuminate\Support\Facades\DB::table('roles')->insertGetId([
            'name' => 'Admin',
            'slug' => 'admin',
            'description' => 'Admin',
        ]);
        $userId = (int) \Illuminate\Support\Facades\DB::table('users')->insertGetId([
            'public_id' => (string) \Illuminate\Support\Str::ulid()->toBase32(),
            'status' => 'active',
            'locale' => 'ru',
            'timezone' => 'UTC',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        \Illuminate\Support\Facades\DB::table('user_roles')->insert([
            'user_id' => $userId,
            'organization_id' => $orgId,
            'role_id' => $roleId,
            'granted_by' => null,
            'created_at' => now(),
        ]);

        return $userId;
    }
}
