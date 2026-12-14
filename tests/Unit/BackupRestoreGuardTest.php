<?php

declare(strict_types=1);

namespace Tests\Unit;

use Nabilet\Modules\Backups\Services\BackupRestoreGuard;
use Tests\TestCase;

/**
 * Журнал восстановления живёт на диске и не зависит от БД: он должен
 * переживать накат дампа и перезапуск воркера. Здесь проверяется запись
 * этапов и честный результат предполётной проверки.
 */
final class BackupRestoreGuardTest extends TestCase
{
    private const JOURNAL = 'framework/backups/restore-journal.json';

    protected function tearDown(): void
    {
        @unlink(storage_path(self::JOURNAL));
        parent::tearDown();
    }

    public function test_journal_survives_a_new_instance_and_records_stages(): void
    {
        $guard = app(BackupRestoreGuard::class);
        @unlink(storage_path(self::JOURNAL));

        $guard->beginJournal('run-1', 'full_test.zip', 'full', ['resume_files' => false]);
        $guard->markStage('verify', 'done', 'архив проверен');
        $guard->markStage('database', 'done', 'БД накатана');
        $guard->finishJournal(false, ['name' => 'safety_run-1_db.sql'], 'files failed; rollback=ok');

        // Новый экземпляр = перезапуск воркера: состояние читается с диска.
        $reloaded = app(BackupRestoreGuard::class)->readJournal();
        $this->assertNotNull($reloaded);
        $this->assertSame('run-1', $reloaded['run_id']);
        $this->assertSame('failed', $reloaded['state']);
        $this->assertSame('done', $reloaded['stages']['database']['state']);
        $this->assertSame('safety_run-1_db.sql', $reloaded['safety']['name']);
        $this->assertStringContainsString('rollback=ok', (string) $reloaded['error']);
    }

    public function test_preflight_reports_missing_mysql_instead_of_claiming_success(): void
    {
        $result = app(BackupRestoreGuard::class)->preflight(true);
        $this->assertIsArray($result);
        $this->assertArrayHasKey('ok', $result);
        $this->assertArrayHasKey('checks', $result);
        $names = array_column($result['checks'], 'name');
        $this->assertContains('mysql_cli', $names);
        $this->assertContains('mysqldump_cli', $names);
        $this->assertContains('disk_space', $names);

        $missing = array_filter($result['checks'], static fn (array $c): bool => ! $c['ok']);
        $redirect = PHP_OS_FAMILY === 'Windows' ? '2>nul' : '2>/dev/null';
        $command = PHP_OS_FAMILY === 'Windows' ? 'where mysql ' . $redirect : 'command -v mysql ' . $redirect;
        if (trim((string) @shell_exec($command)) === '') {
            $this->assertFalse($result['ok']);
            $this->assertNotEmpty($missing);
        }
    }
}
