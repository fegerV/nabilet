<?php

declare(strict_types=1);

namespace Tests\Feature\Backups;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Nabilet\Modules\Backups\Services\BackupRestoreService;
use Nabilet\Modules\Backups\Services\YandexDiskBackupService;
use Nabilet\Modules\Orders\Services\OrderService;
use Nabilet\Modules\Tickets\Services\TicketService;
use Nabilet\Tests\Support\SellableSeatFixtures;
use Tests\TestCase;

/**
 * Сквозной прогон на РЕАЛЬНОМ MySQL и отдельном каталоге медиа.
 *
 * Тест намеренно идёт тем же путём, что админка: штатно создаёт копию
 * (`YandexDiskBackupService::createFullBackupLocal`) и вызывает
 * `BackupRestoreService::restore` (сервис, который использует RestoreBackupJob).
 * Сверяются значения и связи заказа/билета, наличие триггеров схемы зала и
 * SHA-256 контрольного медиафайла; отдельно доказывается, что `db` сохраняет
 * текущие файлы, а `files` — текущую БД.
 *
 * Требует доступных `mysqldump`, `mysql` и БД из phpunit.xml. В окружении без
 * них тест честно Skip, а не имитирует успех (ложный успех — тот дефект,
 * который здесь проверяется). Яндекс.Диск не нужен: копия локальная.
 */
final class RestoreEndToEndTest extends TestCase
{
    use RefreshDatabase;
    use SellableSeatFixtures;

    private const MEDIA_REL = 'afisha/gallery/e2e-control.jpg';

    private ?string $snapshotDir = null;
    private array $createdBackups = [];

    protected function setUp(): void
    {
        // Проверяем окружение ДО parent::setUp(): RefreshDatabase там сразу
        // мигрирует БД, и отсутствие MySQL должно быть skip, а не error.
        $redirect = PHP_OS_FAMILY === 'Windows' ? '2>nul' : '2>/dev/null';
        $which = static fn (string $binary): string => trim((string) @shell_exec(
            PHP_OS_FAMILY === 'Windows'
                ? 'where ' . escapeshellarg($binary) . ' ' . $redirect
                : 'command -v ' . escapeshellarg($binary) . ' ' . $redirect
        ));
        if ($which('mysqldump') === '' || $which('mysql') === '') {
            $this->markTestSkipped('Для сквозного теста нужны CLI mysqldump и mysql.');
        }
        $host = (string) (getenv('DB_HOST') ?: '127.0.0.1');
        $port = (int) (getenv('DB_PORT') ?: 3306);
        $socket = @fsockopen($host, $port, $errno, $error, 2);
        if ($socket === false) {
            $this->markTestSkipped('Сквозной тест требует доступного MySQL на ' . $host . ':' . $port);
        }
        fclose($socket);

        parent::setUp();

        if (strtolower((string) config('database.default')) !== 'mysql') {
            $this->markTestSkipped('Сквозной тест работает только на MySQL.');
        }

        Config::set('nabilet.backup.encryption_key', '');
        $this->snapshotDir = $this->snapshotPublicDir();
    }

    protected function tearDown(): void
    {
        if ($this->snapshotDir === null) {
            parent::tearDown();

            return;
        }

        foreach ($this->createdBackups as $name) {
            foreach (glob(storage_path('app/backups/' . $name . '*')) ?: [] as $f) {
                @unlink($f);
            }
        }
        if ($this->snapshotDir !== null) {
            $this->restorePublicDir($this->snapshotDir);
            $this->rmDir($this->snapshotDir);
        }
        @unlink(storage_path('framework/backups/restore-status.json'));
        @unlink(storage_path('framework/backups/restore-journal.json'));
        parent::tearDown();
    }

    public function test_full_backup_restores_order_ticket_media_and_schema_triggers(): void
    {
        [$organizationId, $eventId, $sessionId, $inventoryItemId] = $this->seedSellableSeat(available: 2);
        $order = $this->paidOrder($organizationId, $inventoryItemId, 'buyer-e2e@example.test');
        $ticket = app(TicketService::class)->issueTicketsForOrder($order->fresh())[0];
        $media = str_repeat('E2E-MEDIA-', 128) . "\x00\xff";
        $this->writeMedia($media);
        $shaBefore = hash_file('sha256', $this->mediaPath());

        try {
        $this->commitFixtures();
        $backup = app(YandexDiskBackupService::class)->createFullBackupLocal(false);
        $this->createdBackups[] = $backup['name'];

        // Изменяем и данные, и файл — restored значения обязаны вернуться к точке копии.
        DB::table('events')->where('id', $eventId)->update(['title' => 'MUTATED EVENT']);
        DB::table('order_items')->where('id', $ticket->id)->update(['ticket_status' => 'refunded']);
        file_put_contents($this->mediaPath(), 'MUTATED MEDIA');

        $result = app(BackupRestoreService::class)->restore($backup['name'], 'full');
        $this->assertTrue($result['restored_database']);
        $this->assertTrue($result['restored_files']);

        $this->assertSame('Тестовое событие', DB::table('events')->where('id', $eventId)->value('title'));
        $this->assertSame('issued', (string) DB::table('order_items')->where('id', $ticket->id)->value('ticket_status'));
        $this->assertSame(
            (string) $ticket->ticket_number,
            (string) DB::table('order_items')->where('order_id', $order->id)->value('ticket_number'),
            'связь заказ → билет должна восстановиться',
        );
        $this->assertSame($shaBefore, hash_file('sha256', $this->mediaPath()));
        $this->assertSame($eventId, (int) DB::table('order_items')->where('order_id', $order->id)->value('event_id'));

        // information_schema returns the column as TRIGGER_NAME; pluck('trigger_name')
        // read an undefined lowercase property, so select an explicit alias.
        $triggerRows = DB::select(
            'SELECT TRIGGER_NAME AS trigger_name FROM information_schema.triggers WHERE trigger_schema = ?',
            [DB::connection()->getDatabaseName()],
        );
        $triggers = array_map(static fn ($row): string => (string) $row->trigger_name, $triggerRows);
        $this->assertContains('trg_schema_version_lifecycle_guard', $triggers, 'триггер схемы зала должен пережить накат');
        } finally {
            $this->resetDatabaseForNextTest();
        }
    }

    public function test_database_only_backup_keeps_current_files_and_files_only_backup_keeps_current_database(): void
    {
        try {
        [$organizationId, $eventId, , $inventoryItemId] = $this->seedSellableSeat(available: 1);
        $order = $this->paidOrder($organizationId, $inventoryItemId, 'buyer-e2e-2@example.test');
        app(TicketService::class)->issueTicketsForOrder($order->fresh());
        $original = str_repeat('KEEP-FILES-', 64);
        $this->writeMedia($original);

        $this->commitFixtures();
        $dbBackup = app(YandexDiskBackupService::class)->createFullBackupLocal(false);
        $this->createdBackups[] = $dbBackup['name'];
        // The files-only backup must capture $original, so take it BEFORE the
        // database-only restore changes the media on disk.
        $filesBackup = app(YandexDiskBackupService::class)->createFilesBackupLocal(false);
        $this->createdBackups[] = $filesBackup['name'];
        // db-режим использует database.sql из полного архива — это тот же путь,
        // что и для отдельного db_*.sql.
        file_put_contents($this->mediaPath(), 'CHANGED AFTER DB BACKUP');
        app(BackupRestoreService::class)->restore($dbBackup['name'], 'database');
        $this->assertSame('CHANGED AFTER DB BACKUP', (string) file_get_contents($this->mediaPath()));
        $this->assertSame('Тестовое событие', DB::table('events')->where('id', $eventId)->value('title'));

        DB::table('events')->where('id', $eventId)->update(['title' => 'MUTATED AFTER FILES BACKUP']);
        file_put_contents($this->mediaPath(), 'CHANGED AGAIN');
        $result = app(BackupRestoreService::class)->restore($filesBackup['name'], 'files');
        $this->assertFalse($result['restored_database']);
        $this->assertSame('MUTATED AFTER FILES BACKUP', DB::table('events')->where('id', $eventId)->value('title'));
        $this->assertSame($original, (string) file_get_contents($this->mediaPath()));
        } finally {
            $this->resetDatabaseForNextTest();
        }
    }

    public function test_wrong_key_and_corrupt_archive_are_rejected_without_writing(): void
    {
        try {
        [$organizationId, , , $inventoryItemId] = $this->seedSellableSeat(available: 1);
        $this->paidOrder($organizationId, $inventoryItemId, 'buyer-e2e-3@example.test');
        $media = str_repeat('PROTECTED-', 64);
        $this->writeMedia($media);

        $this->commitFixtures();
        Config::set('nabilet.backup.encryption_key', 'enc-test-key-0123456789abcdef');
        $backup = app(YandexDiskBackupService::class)->createFullBackupLocal(true);
        $this->createdBackups[] = $backup['name'];

        Config::set('nabilet.backup.encryption_key', 'a-completely-wrong-key-000000');
        try {
            app(BackupRestoreService::class)->restore($backup['name'], 'files');
            $this->fail('Неверный ключ не должен допускать восстановление');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('целостност', mb_strtolower($e->getMessage()));
        }
        $this->assertSame($media, (string) file_get_contents($this->mediaPath()), 'до проверки ключа файлы не трогаются');

        Config::set('nabilet.backup.encryption_key', 'enc-test-key-0123456789abcdef');
        $plainName = str_replace('.enc', '', $backup['name']);
        $this->createdBackups[] = $plainName;
        $zipPath = storage_path('app/backups/' . $plainName);
        // BackupEncryptor создаёт <path>.enc, расшифрованный файл удаляется —
        // для теста повреждения создаём отдельный архив с тем же составом.
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('database.sql', "CREATE TABLE orders (id INT);\n");
        $zip->addFromString('storage_public/corrupt.txt', 'MEDIA');
        $zip->close();
        // Truncation removes the ZIP central directory, so the archive is
        // genuinely unreadable. A single flipped byte at size/2 can land in
        // padding and leave every entry valid, which made the old corruption
        // test pass and then applied the archive over the live media.
        $size = (int) filesize($zipPath);
        $fh = fopen($zipPath, 'r+b');
        ftruncate($fh, intdiv($size, 2));
        fclose($fh);

        try {
            app(BackupRestoreService::class)->restore($plainName, 'files');
            $this->fail('Повреждённый архив не должен проходить проверку');
        } catch (\Throwable) {
            $this->assertSame($media, (string) file_get_contents($this->mediaPath()));
        }
        } finally {
            $this->resetDatabaseForNextTest();
        }
    }

    /**
     * Commit the fixture rows before the dump/restore.
     *
     * `mysqldump` cannot see rows that are still inside an open transaction,
     * and the external `mysql` restore issues DDL that waits for the metadata
     * lock the open RefreshDatabase transaction holds. MySQL's default
     * lock_wait_timeout is effectively unlimited, so that wait froze PHPUnit
     * for hours on CI (where the mysql client exists) while it stayed invisible
     * locally (where the client is absent and the test skipped).
     */
    private function commitFixtures(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::commit();
        }
    }

    /**
     * Rebuild a clean schema after a test that committed its work.
     *
     * Committing disables RefreshDatabase's rollback, so without a rebuild the
     * next test would inherit the restored data.
     */
    private function resetDatabaseForNextTest(): void
    {
        $this->commitFixtures();
        $this->artisan('migrate:fresh', ['--force' => true]);
    }

    private function paidOrder(int $organizationId, int $inventoryItemId, string $email): object
    {
        $orders = app(OrderService::class);
        $order = $orders->createOrder([
            'organization_id' => $organizationId,
            'customer_email' => $email,
            'items' => [['inventory_item_id' => $inventoryItemId, 'quantity' => 1]],
        ]);
        $orders->markAwaitingPayment($order);
        $orders->markPaid($order->fresh());

        return $order->fresh();
    }

    private function writeMedia(string $contents): void
    {
        $path = $this->mediaPath();
        if (! is_dir(dirname($path))) {
            @mkdir(dirname($path), 0775, true);
        }
        file_put_contents($path, $contents);
    }

    private function mediaPath(): string
    {
        return storage_path('app/public/' . self::MEDIA_REL);
    }

    private function snapshotPublicDir(): string
    {
        $dir = storage_path('app/public');
        $snap = sys_get_temp_dir() . '/nabilet-e2e-public-' . bin2hex(random_bytes(6));
        @mkdir($snap, 0755, true);
        if (is_dir($dir)) {
            foreach (scandir($dir) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $src = $dir . '/' . $entry;
                $dst = $snap . '/' . $entry;
                is_dir($src) ? $this->copyDir($src, $dst) : copy($src, $dst);
            }
        }

        return $snap;
    }

    private function restorePublicDir(string $snap): void
    {
        $dir = storage_path('app/public');
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->rmDir($path) : @unlink($path);
        }
        foreach (scandir($snap) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $src = $snap . '/' . $entry;
            $dst = $dir . '/' . $entry;
            is_dir($src) ? $this->copyDir($src, $dst) : copy($src, $dst);
        }
    }

    private function copyDir(string $from, string $to): void
    {
        @mkdir($to, 0755, true);
        foreach (scandir($from) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $s = $from . '/' . $entry;
            $d = $to . '/' . $entry;
            is_dir($s) ? $this->copyDir($s, $d) : copy($s, $d);
        }
    }

    private function rmDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $p = $dir . '/' . $entry;
            is_dir($p) ? $this->rmDir($p) : @unlink($p);
        }
        @rmdir($dir);
    }
}
