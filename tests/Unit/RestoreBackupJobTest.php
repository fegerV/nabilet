<?php

declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Contracts\Foundation\MaintenanceMode;
use Nabilet\Modules\Backups\Jobs\RestoreBackupJob;
use Nabilet\Modules\Backups\Services\BackupRestoreGuard;
use Nabilet\Modules\Backups\Services\BackupRestoreService;
use Nabilet\Modules\Backups\Services\BackupRestoreStatus;
use Nabilet\Modules\Updater\Services\UpdateStorage;
use RuntimeException;
use Tests\TestCase;

/**
 * Оркестрация восстановления из бэкапа без реальной БД и внешних команд.
 *
 * Проверяются три блокирующих сценария:
 *   1. Параллельный запуск: если глобальный лок занят, второе задание не
 *      перезаписывает статус активного восстановления и не трогает журнал.
 *   2. Прерывание: восстановление, оборванное во время наката БД, фиксируется
 *      как ошибка с рекомендацией действий и не повторяет накат автоматически.
 *   3. Безопасный откат: сбой после начала наката БД откатывает БД из
 *      страховочной копии; при успешном откате обслуживание снимается, при
 *      неудачном — остаётся включённым, а рекомендация сохраняется в статусе.
 */
final class RestoreBackupJobTest extends TestCase
{
    private const STATUS = 'framework/backups/restore-status.json';
    private const JOURNAL = 'framework/backups/restore-journal.json';

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanup();
    }

    protected function tearDown(): void
    {
        $this->setLockHeld(false);
        $this->cleanup();
        parent::tearDown();
    }

    private function cleanup(): void
    {
        foreach ([self::STATUS, self::JOURNAL, self::STATUS . '.tmp', self::JOURNAL . '.tmp'] as $file) {
            @unlink(storage_path($file));
        }
    }

    private function setLockHeld(bool $held): void
    {
        $property = new \ReflectionProperty(UpdateStorage::class, 'lockHeld');
        $property->setAccessible(true);
        $property->setValue(null, $held);
    }

    public function test_parallel_job_does_not_overwrite_active_restore_status_when_lock_is_busy(): void
    {
        $status = app(BackupRestoreStatus::class);
        $status->begin('active_restore.zip', 'full', [
            ['verify', 'Проверка архива'],
            ['database', 'Восстановление базы данных'],
            ['files', 'Восстановление файлов'],
            ['cache', 'Сброс кешей'],
        ]);
        $before = $status->read();
        self::assertSame('running', $before['state']);

        $service = new ScriptedRestoreService();
        $guard = new ScriptedRestoreGuard();
        $maintenance = new FakeMaintenanceMode();
        $this->app->instance(MaintenanceMode::class, $maintenance);

        $this->setLockHeld(true);
        try {
            (new RestoreBackupJob('second_restore.zip', 'full', 7))->handle($service, $status, $guard);
        } finally {
            $this->setLockHeld(false);
        }

        $after = $status->read();
        self::assertSame('running', $after['state'], 'Параллельное задание не должно закрывать активный статус');
        self::assertSame('active_restore.zip', $after['file'], 'Параллельное задание не должно подменять файл активного восстановления');
        self::assertSame('full', $after['target']);
        self::assertSame(0, $service->calls, 'Восстановление не должно запускаться без лока');
        self::assertSame(0, $guard->safetyCalls);
        self::assertSame(0, $maintenance->activations);
        self::assertNull($guard->readJournal(), 'Журнал активной операции не должен перезаписываться');
    }

    public function test_interrupted_database_restore_is_reported_with_next_action_and_not_retried(): void
    {
        $status = app(BackupRestoreStatus::class);
        $service = new ScriptedRestoreService();
        $guard = new ScriptedRestoreGuard();
        $maintenance = new FakeMaintenanceMode();
        $this->app->instance(MaintenanceMode::class, $maintenance);

        $guard->beginJournal('run-old', 'full_old.zip', 'full');
        $guard->markStage('verify', 'done', 'архив проверен');
        $guard->markStage('database', 'running', 'накат дампа');

        (new RestoreBackupJob('full_old.zip', 'full', 1))->handle($service, $status, $guard);

        $read = $status->read();
        self::assertNotNull($read);
        self::assertSame('failed', $read['state']);
        self::assertStringContainsString('прервано', (string) $read['error']);
        self::assertStringContainsString('вручную', (string) $read['next_action']);
        self::assertNull($read['result']);

        self::assertSame(0, $service->calls, 'Прерванный накат БД не должен повторяться автоматически');
        self::assertSame(0, $maintenance->activations);
        self::assertSame(0, $guard->safetyCalls);

        $journal = $guard->readJournal();
        self::assertNotNull($journal);
        self::assertSame('failed', $journal['state'], 'Журнал прерванного восстановления должен быть закрыт ошибкой');
    }

    public function test_failure_after_database_write_rolls_back_and_deactivates_maintenance_on_success(): void
    {
        $status = app(BackupRestoreStatus::class);
        $guard = new ScriptedRestoreGuard();
        $service = new ScriptedRestoreService();
        $service->onRestore = static function (string $file, string $scope, ?callable $onProgress): array {
            if ($onProgress !== null) {
                $onProgress(BackupRestoreStatus::STAGE_VERIFY, 100, 'done', 'архив проверен');
                $onProgress(BackupRestoreStatus::STAGE_DATABASE, 40, 'running', 'накат дампа');
            }

            throw new RuntimeException('dump failed mid-way');
        };
        $maintenance = new FakeMaintenanceMode();
        $this->app->instance(MaintenanceMode::class, $maintenance);

        (new RestoreBackupJob('full_rollback.zip', 'full', 3))->handle($service, $status, $guard);

        $read = $status->read();
        self::assertNotNull($read);
        self::assertSame('failed', $read['state']);
        self::assertSame('dump failed mid-way', $read['error']);
        self::assertSame('ok', $read['rollback']);
        self::assertSame('safety_fake.sql', $read['safety_backup']);
        self::assertStringContainsString('База возвращена', (string) $read['next_action']);
        self::assertNull($read['result']);

        self::assertSame(['/tmp/safety_fake.sql'], $guard->rolledBack, 'Откат должен использовать страховочную копию');
        self::assertSame(1, $maintenance->activations);
        self::assertSame(1, $maintenance->deactivations, 'После успешного отката обслуживание снимается');
        self::assertFalse($maintenance->active);

        $journal = $guard->readJournal();
        self::assertNotNull($journal);
        self::assertSame('failed', $journal['state']);
        self::assertSame('safety_fake.sql', $journal['safety']['name'] ?? null);
        self::assertStringContainsString('rollback=ok', (string) ($journal['error'] ?? ''));
    }

    public function test_failed_rollback_keeps_maintenance_on_and_preserves_next_action(): void
    {
        $status = app(BackupRestoreStatus::class);
        $guard = new ScriptedRestoreGuard();
        $guard->rollbackResult = false;
        $service = new ScriptedRestoreService();
        $service->onRestore = static function (string $file, string $scope, ?callable $onProgress): array {
            if ($onProgress !== null) {
                $onProgress(BackupRestoreStatus::STAGE_VERIFY, 100, 'done', 'архив проверен');
                $onProgress(BackupRestoreStatus::STAGE_DATABASE, 40, 'running', 'накат дампа');
            }

            throw new RuntimeException('dump failed and rollback failed');
        };
        $maintenance = new FakeMaintenanceMode();
        $this->app->instance(MaintenanceMode::class, $maintenance);

        (new RestoreBackupJob('full_rollback_fail.zip', 'full', 3))->handle($service, $status, $guard);

        $read = $status->read();
        self::assertNotNull($read);
        self::assertSame('failed', $read['state']);
        self::assertSame('failed', $read['rollback']);
        self::assertStringContainsString('обслуживания', (string) $read['next_action']);
        self::assertSame('safety_fake.sql', $read['safety_backup']);

        self::assertSame(1, $maintenance->activations);
        self::assertSame(0, $maintenance->deactivations, 'При неудачном откате обслуживание не снимается');
        self::assertTrue($maintenance->active);
    }

    public function test_preflight_failure_records_error_and_next_action_without_touching_data(): void
    {
        $status = app(BackupRestoreStatus::class);
        $guard = new ScriptedRestoreGuard();
        $guard->preflightResult = [
            'ok' => false,
            'checks' => [
                ['name' => 'mysql_cli', 'ok' => false, 'detail' => 'mysql CLI не найден'],
            ],
        ];
        $service = new ScriptedRestoreService();
        $maintenance = new FakeMaintenanceMode();
        $this->app->instance(MaintenanceMode::class, $maintenance);

        (new RestoreBackupJob('db_preflight.zip', 'database', 5))->handle($service, $status, $guard);

        $read = $status->read();
        self::assertNotNull($read);
        self::assertSame('failed', $read['state']);
        self::assertStringContainsString('mysql_cli', (string) $read['error']);
        self::assertNotEmpty($read['next_action'], 'Рекомендация действий должна сохраняться при ошибке');
        self::assertNotNull($read['finished_at']);

        self::assertSame(0, $service->calls);
        self::assertSame(0, $guard->safetyCalls, 'Страховочная копия не создаётся при провале предполётной проверки');
        self::assertSame(0, $maintenance->activations);
    }
}

final class ScriptedRestoreService extends BackupRestoreService
{
    public int $calls = 0;

    /** @var (callable(string, string, ?callable): array<string, mixed>)|null */
    public $onRestore = null;

    public function __construct()
    {
    }

    public function restore(string $file, string $scope, ?callable $onProgress = null): array
    {
        $this->calls++;
        if ($this->onRestore !== null) {
            return ($this->onRestore)($file, $scope, $onProgress);
        }

        return [
            'restored_database' => $scope !== 'files',
            'restored_files' => $scope !== 'database',
            'archive' => $file,
            'config_included' => false,
        ];
    }
}

final class ScriptedRestoreGuard extends BackupRestoreGuard
{
    /** @var array{ok: bool, checks: list<array{name: string, ok: bool, detail: string}>} */
    public array $preflightResult = ['ok' => true, 'checks' => []];

    /** @var array{path: string, name: string, sha256: string, bytes: int} */
    public array $safety = [
        'path' => '/tmp/safety_fake.sql',
        'name' => 'safety_fake.sql',
        'sha256' => 'deadbeef',
        'bytes' => 128,
    ];

    public bool $rollbackResult = true;

    /** @var list<string> */
    public array $rolledBack = [];

    public int $safetyCalls = 0;

    public function __construct()
    {
        parent::__construct(app(UpdateStorage::class));
    }

    public function preflight(bool $needsDatabase): array
    {
        return $this->preflightResult;
    }

    public function createSafetyDump(string $runId): array
    {
        $this->safetyCalls++;

        return $this->safety;
    }

    public function rollbackDatabase(string $path): bool
    {
        $this->rolledBack[] = $path;

        return $this->rollbackResult;
    }
}

final class FakeMaintenanceMode implements MaintenanceMode
{
    public bool $active = false;
    public int $activations = 0;
    public int $deactivations = 0;

    public function activate(array $payload): void
    {
        $this->active = true;
        $this->activations++;
    }

    public function deactivate(): void
    {
        $this->active = false;
        $this->deactivations++;
    }

    public function active(): bool
    {
        return $this->active;
    }

    public function data(): array
    {
        return [];
    }
}
