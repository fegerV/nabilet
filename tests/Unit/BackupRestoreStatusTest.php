<?php

declare(strict_types=1);

namespace Tests\Unit;

use Nabilet\Modules\Backups\Services\BackupRestoreStatus;
use Tests\TestCase;

/**
 * Достоверный прогресс восстановления: по этапам и реально извлечённым
 * файлам, а не по времени. Статус лежит на диске и переживает перезагрузку
 * страницы — здесь проверяем сам переход состояний и расчёт процентов.
 */
final class BackupRestoreStatusTest extends TestCase
{
    private const FILE = 'framework/backups/restore-status.json';

    private BackupRestoreStatus $status;

    protected function setUp(): void
    {
        parent::setUp();
        $this->status = new BackupRestoreStatus();
        @unlink(storage_path(self::FILE));
    }

    protected function tearDown(): void
    {
        @unlink(storage_path(self::FILE));
        parent::tearDown();
    }

    public function test_begin_writes_zero_percent_and_full_stage_list(): void
    {
        $this->status->begin('full_2026-12-01.zip', 'full', [
            ['verify', 'Проверка архива'],
            ['database', 'Восстановление базы данных'],
            ['files', 'Восстановление файлов'],
            ['cache', 'Сброс кешей'],
        ]);

        $read = $this->status->read();
        $this->assertSame('running', $read['state']);
        $this->assertSame(0, $read['progress']['percent']);
        $this->assertSame('verify', $read['progress']['stage']);
        $this->assertCount(4, $read['progress']['stages']);
        $this->assertSame('running', $read['progress']['stages'][0][2]);
        $this->assertSame('pending', $read['progress']['stages'][1][2]);
    }

    public function test_percent_is_weighted_by_stages_and_additive(): void
    {
        $this->status->begin('full.zip', 'full', [
            ['verify', 'Проверка архива'],
            ['database', 'БД'],
            ['files', 'Файлы'],
            ['cache', 'Кеши'],
        ]);

        // Этап 1 из 4 завершён → 25%.
        $this->status->progress('verify', 'done');
        $this->assertSame(25, $this->status->read()['progress']['percent']);

        // Этап 2 на середине → 25 + 12.5 = 37.5 → 38.
        $this->status->progress('database', 'running', 50);
        $this->assertSame(38, $this->status->read()['progress']['percent']);
    }

    public function test_files_stage_percent_is_fraction_of_extracted_files(): void
    {
        $this->status->begin('full.zip', 'full', [
            ['verify', 'Проверка архива'],
            ['database', 'БД'],
            ['files', 'Файлы'],
            ['cache', 'Кеши'],
        ]);
        $this->status->progress('verify', 'done');
        $this->status->progress('database', 'done');

        $this->status->progress('files', 'running', 40, 'posters/123.jpg');
        $this->assertSame('posters/123.jpg', $this->status->read()['progress']['stages'][2][3]);

        // БД и verify дают 50; файлы 40% от 25 = 10 → 60.
        $this->assertSame(60, $this->status->read()['progress']['percent']);

        $this->status->progress('files', 'done');
        $this->assertSame(75, $this->status->read()['progress']['percent']);
    }

    public function test_progress_survives_page_reload_by_reading_from_disk(): void
    {
        $this->status->begin('full.zip', 'full', [
            ['verify', 'Проверка архива'],
            ['files', 'Файлы'],
            ['cache', 'Кеши'],
        ]);
        $this->status->progress('verify', 'done');
        $this->status->progress('files', 'running', 60);

        // Новый экземпляр (как после перезагрузки страницы) видит то же.
        $reloaded = (new BackupRestoreStatus())->read();
        $this->assertSame('running', $reloaded['state']);
        // verify завершён (33.3) + files на 60% (20) = 53.3 → 53.
        $this->assertSame(53, $reloaded['progress']['percent']);
    }

    public function test_finish_marks_done_and_keeps_progress(): void
    {
        $this->status->begin('full.zip', 'full', [
            ['verify', 'Проверка архива'],
            ['cache', 'Кеши'],
        ]);
        $this->status->progress('verify', 'done');
        $this->status->finish(true, ['restored_database' => true]);

        $read = $this->status->read();
        $this->assertSame('done', $read['state']);
        $this->assertTrue($read['result']['restored_database']);
        $this->assertNull($read['error']);
        $this->assertNotNull($read['finished_at']);
    }

    public function test_finish_failure_records_error_and_state(): void
    {
        $this->status->begin('full.zip', 'full', [[ 'verify', 'Проверка архива']]);
        $this->status->finish(false, ['error' => 'MySQL restore failed (exit 1)']);

        $read = $this->status->read();
        $this->assertSame('failed', $read['state']);
        $this->assertStringContainsString('MySQL restore failed', (string) $read['error']);
        $this->assertNull($read['result']);
    }

    public function test_finish_failure_preserves_next_action_rollback_and_safety_backup(): void
    {
        $this->status->begin('full.zip', 'full', [
            ['verify', 'Проверка архива'],
            ['database', 'БД'],
        ]);
        $this->status->progress('verify', 'done');
        $this->status->finish(false, [
            'error' => 'MySQL restore failed',
            'rollback' => 'ok',
            'safety_backup' => 'safety_abc_db.sql',
            'next_action' => 'База возвращена к состоянию до восстановления.',
        ]);

        $read = $this->status->read();
        $this->assertSame('failed', $read['state']);
        $this->assertNull($read['result']);
        $this->assertSame('MySQL restore failed', $read['error']);
        $this->assertSame('ok', $read['rollback']);
        $this->assertSame('safety_abc_db.sql', $read['safety_backup']);
        $this->assertSame('База возвращена к состоянию до восстановления.', $read['next_action']);
    }

    public function test_fail_keeps_recommendations_and_progress(): void
    {
        $this->status->begin('full.zip', 'full', [
            ['verify', 'Проверка архива'],
            ['database', 'БД'],
        ]);
        $this->status->progress('verify', 'done');
        $this->status->fail('Проверка не пройдена', [
            'next_action' => 'Устраните причину и повторите.',
        ]);

        $read = $this->status->read();
        $this->assertSame('failed', $read['state']);
        $this->assertSame('Проверка не пройдена', $read['error']);
        $this->assertSame('Устраните причину и повторите.', $read['next_action']);
        $this->assertSame('verify', $read['progress']['stage']);
        $this->assertSame('done', $read['progress']['stages'][0][2]);
    }

    public function test_failure_stage_is_recorded_in_stage_list(): void
    {
        $this->status->begin('full.zip', 'full', [
            ['verify', 'Проверка архива'],
            ['database', 'БД'],
        ]);
        $this->status->progress('verify', 'done');
        $this->status->progress('database', 'failed', 100, 'MySQL restore failed');

        $read = $this->status->read();
        $this->assertSame('failed', $read['progress']['stages'][1][2]);
        $this->assertStringContainsString('MySQL restore failed', $read['progress']['stages'][1][3]);
    }
}
