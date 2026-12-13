<?php

declare(strict_types=1);

namespace Tests\Feature\Updater;

use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Support\Str;
use Nabilet\Core\Errors\AppError;
use Nabilet\Modules\Updater\Services\UpdateApplier;
use Nabilet\Modules\Updater\Services\UpdateJournal;
use Nabilet\Modules\Updater\Services\UpdateStorage;
use Tests\TestCase;

/**
 * Регрессионные тесты отката с искусственными сбоями.
 *
 * Проверяется именно то, что ломалось на стенде:
 *   - один путь восстанавливался дважды (записи swap_dir и backup_dir);
 *   - повреждённая или отсутствующая копия уничтожала рабочий код;
 *   - повторный откат после сбоя считался неполным;
 *   - режим обслуживания снимался без проверки восстановленного приложения.
 *
 * База данных не нужна: журнал и файлы — единственные источники состояния.
 */
final class UpdateRollbackTest extends TestCase
{
    private const UPDATE_ID = 990003;

    private string $root;

    private UpdateStorage $storage;

    private UpdateJournal $journal;

    protected function setUp(): void
    {
        parent::setUp();

        app(MaintenanceMode::class)->deactivate();

        $this->storage = app(UpdateStorage::class);
        $this->journal = app(UpdateJournal::class);
        $this->storage->deleteTree($this->storage->base(self::UPDATE_ID));

        $this->root = sys_get_temp_dir() . '/nabilet-rollback-' . Str::random(10);
        $this->write('app/old.php', 'v1 app code');
        $this->write('config/app.php', 'v1 config');
        $this->write('public_html/index.php', 'v1 entry');
        $this->write('public_html/assets/app.js', 'v1 asset');
    }

    protected function tearDown(): void
    {
        app(MaintenanceMode::class)->deactivate();
        $this->storage->deleteTree($this->storage->base(self::UPDATE_ID));
        $this->storage->deleteTree($this->root);

        parent::tearDown();
    }

    public function test_rollback_restores_each_path_once_for_swap_and_backup_entries(): void
    {
        $this->simulateSwap();

        app(UpdateApplier::class)->rollback(self::UPDATE_ID, $this->root);

        $this->assertSame('v1 app code', $this->read('app/old.php'));
        $this->assertSame('v1 config', $this->read('config/app.php'));
        $this->assertFalse(is_file($this->root . '/app/new.php'), 'Код новой версии должен быть удалён');
        $this->assertSame([], $this->gaps(), 'Двойное восстановление одного пути не должно давать расхождений');
        $this->assertTrue($this->journalHas('rollback', 'done'), 'Откат должен быть записан как выполненный');
    }

    public function test_repeated_rollback_is_idempotent(): void
    {
        $this->simulateSwap();

        $applier = app(UpdateApplier::class);
        $applier->rollback(self::UPDATE_ID, $this->root);
        $applier->rollback(self::UPDATE_ID, $this->root);

        $this->assertSame('v1 app code', $this->read('app/old.php'));
        $this->assertSame([], $this->gaps(), 'Повторный откат не должен находить расхождений');
    }

    public function test_rollback_keeps_maintenance_on_until_verified(): void
    {
        $this->simulateSwap();
        app(UpdateApplier::class)->maintenanceOn('rollback-test-secret');
        $this->assertTrue(app(MaintenanceMode::class)->active());

        app(UpdateApplier::class)->rollback(self::UPDATE_ID, $this->root);

        $this->assertTrue(
            app(MaintenanceMode::class)->active(),
            'Applier не снимает обслуживание: это делает проверенный откат в новом процессе',
        );
    }

    public function test_corrupt_backup_does_not_touch_current_code(): void
    {
        $this->simulateSwap();
        $backupFile = $this->storage->backup(self::UPDATE_ID) . '/config/app.php';
        file_put_contents($backupFile, 'corrupted backup');

        try {
            app(UpdateApplier::class)->rollback(self::UPDATE_ID, $this->root);
            $this->fail('Повреждённая копия должна блокировать откат');
        } catch (AppError $e) {
            $this->assertSame('UPDATE_RECOVERY_REQUIRED', $e->errorCode);
        }

        // Новый код остался на месте: повреждённую копию нельзя ставить поверх.
        $this->assertSame('v2', $this->read('config/new.txt'), 'Каталог с повреждённой копией не должен быть удалён');
        $this->assertContains('backup_corrupt: config', $this->gaps());
    }

    public function test_missing_backup_with_matching_target_counts_as_restored(): void
    {
        $this->simulateSwap();

        // Имитация прерванного отката: копия уже возвращена на место, записи
        // журнала указывают на отсутствующий backup-путь.
        app(UpdateApplier::class)->rollback(self::UPDATE_ID, $this->root);
        $this->storage->deleteTree($this->storage->backup(self::UPDATE_ID));

        app(UpdateApplier::class)->rollback(self::UPDATE_ID, $this->root);

        $this->assertSame('v1 app code', $this->read('app/old.php'));
        $this->assertSame([], $this->gaps(), 'Совпадение с хэшем «до» считается выполненной операцией');
    }

    public function test_missing_backup_with_different_target_reports_gap(): void
    {
        $this->simulateSwap();
        $this->storage->deleteTree($this->storage->backup(self::UPDATE_ID));

        try {
            app(UpdateApplier::class)->rollback(self::UPDATE_ID, $this->root);
            $this->fail('Без копии и без совпадения хэша откат неполон');
        } catch (AppError $e) {
            $this->assertSame('UPDATE_RECOVERY_REQUIRED', $e->errorCode);
        }

        $this->assertContains('backup_missing: config', $this->gaps());
        $this->assertSame('v2', $this->read('app/new.php'), 'Без копии текущий код не трогаем');
    }

    public function test_new_path_is_removed_and_deletion_is_checked(): void
    {
        $this->write('app/new.php', 'v2 only file');
        $this->journal->record(self::UPDATE_ID, 'swap_file', [
            'status' => 'done',
            'path' => 'app/new.php',
            'backup' => '',
            'original_present' => false,
        ]);

        app(UpdateApplier::class)->rollback(self::UPDATE_ID, $this->root);

        $this->assertFalse(is_file($this->root . '/app/new.php'), 'Файл новой версии должен быть удалён');
        $this->assertSame([], $this->gaps());
    }

    /** Подмена файлов с журналом ровно так, как её пишет UpdateApplier. */
    private function simulateSwap(): void
    {
        $backupRoot = $this->storage->backup(self::UPDATE_ID);
        $paths = ['app' => true, 'config' => true, 'public_html/assets' => true, 'public_html/index.php' => false];

        foreach ($paths as $relative => $isDir) {
            $target = $this->root . '/' . $relative;
            $backup = $backupRoot . '/' . $relative;
            $before = $isDir ? $this->dirChecksum($target) : (string) hash_file('sha256', $target);

            $this->journal->record(self::UPDATE_ID, $isDir ? 'backup_dir' : 'backup_file', [
                'status' => 'pending',
                'path' => $relative,
                'source' => $target,
                'backup' => $backup,
                'original_present' => true,
                'checksum_before' => $before,
            ]);

            if (! is_dir(dirname($backup))) {
                mkdir(dirname($backup), 0775, true);
            }
            if (! rename($target, $backup)) {
                $this->fail('Не удалось сохранить копию ' . $relative);
            }

            $parent = $isDir ? $target : dirname($target);
            if (! is_dir($parent)) {
                mkdir($parent, 0775, true);
            }
            file_put_contents($target . ($isDir ? ($relative === 'app' ? '/new.php' : '/new.txt') : ''), 'v2');

            $this->journal->record(self::UPDATE_ID, $isDir ? 'swap_dir' : 'swap_file', [
                'status' => 'done',
                'path' => $relative,
                'source' => 'staging/' . $relative,
                'backup' => $backup,
                'target' => $target,
                'original_present' => true,
                'checksum_after' => $isDir ? $this->dirChecksum($target) : (string) hash_file('sha256', $target),
            ]);
        }
    }

    /** @return list<string> */
    private function gaps(): array
    {
        $out = [];
        foreach ($this->journal->entries(self::UPDATE_ID) as $entry) {
            if (($entry['op'] ?? '') === 'rollback_gap') {
                $out[] = (string) ($entry['reason'] ?? '') . ': ' . (string) ($entry['path'] ?? '');
            }
        }

        return $out;
    }

    private function journalHas(string $op, string $status): bool
    {
        foreach ($this->journal->entries(self::UPDATE_ID) as $entry) {
            if (($entry['op'] ?? '') === $op && ($entry['status'] ?? '') === $status) {
                return true;
            }
        }

        return false;
    }

    private function dirChecksum(string $dir): string
    {
        $context = hash_init('sha256');
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        $paths = [];
        foreach ($iterator as $item) {
            /** @var \SplFileInfo $item */
            $relative = substr($item->getPathname(), strlen(rtrim($dir, '/\\')) + 1);
            $paths[$relative] = $item->isFile() ? (string) hash_file('sha256', $item->getPathname()) : 'dir';
        }
        ksort($paths);
        foreach ($paths as $relative => $hash) {
            hash_update($context, $relative . "\0" . $hash . "\n");
        }

        return (string) hash_final($context);
    }

    private function write(string $relative, string $contents): void
    {
        $path = $this->root . '/' . $relative;
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }
        file_put_contents($path, $contents);
    }

    private function read(string $relative): string
    {
        return (string) @file_get_contents($this->root . '/' . $relative);
    }
}
