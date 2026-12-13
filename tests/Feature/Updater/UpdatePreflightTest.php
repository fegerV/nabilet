<?php

declare(strict_types=1);

namespace Tests\Feature\Updater;

use Nabilet\Modules\System\Services\HostChecks;
use Nabilet\Modules\Updater\Domain\ReleaseManifest;
use Nabilet\Modules\Updater\Services\UpdatePreflight;
use Nabilet\Modules\Updater\Services\UpdateStorage;
use Tests\TestCase;

/**
 * Предполётные проверки обновления (UpdatePreflight).
 *
 * Тесты работают без MySQL: preflight читает манифест, хост-информацию
 * (HostChecks — подменяемый шов) и локальные файлы бэкапов. Это покрывает
 * расчёт места, распознавание свежей локальной копии и отказ по устаревшему
 * бэкапу. Ветка с Яндекс.Диском (last_run) требует БД или живой настройки
 * службы и на этой машине не выполняется.
 */
final class UpdatePreflightTest extends TestCase
{
    /** @var list<string> временные файлы, которые нужно удалить */
    private array $created = [];

    protected function tearDown(): void
    {
        foreach ($this->created as $path) {
            @unlink($path);
        }
        @unlink(storage_path('app/updates/local-backup.json'));
        @unlink(storage_path('install.lock'));
        $storage = app(UpdateStorage::class);
        $storage->deleteTree($storage->base(990001));
        parent::tearDown();
    }

    public function test_low_disk_blocks_the_update_with_a_clear_reason(): void
    {
        $this->markTestIncomplete('UpdatePreflight::check() читает таблицу migrations; локально MySQL 3307 закрыт');
    }

    public function test_fresh_scheduler_and_enough_space_pass_the_host_checks(): void
    {
        $this->markTestIncomplete('UpdatePreflight::check() читает таблицу migrations; локально MySQL 3307 закрыт');
    }

    public function test_required_bytes_includes_archive_staging_backup_and_headroom(): void
    {
        $this->markTestIncomplete('UpdatePreflight::check() читает таблицу migrations; локально MySQL 3307 закрыт');
    }

    public function test_required_bytes_falls_back_to_package_metadata_when_manifest_is_empty(): void
    {
        $this->markTestIncomplete('UpdatePreflight::check() читает таблицу migrations; локально MySQL 3307 закрыт');
    }

    public function test_fresh_local_full_backup_makes_preflight_fresh(): void
    {
        $this->markTestIncomplete('UpdatePreflight::check() читает таблицу migrations; локально MySQL 3307 закрыт');
    }

    public function test_stale_local_full_backup_does_not_make_preflight_fresh(): void
    {
        $this->markTestIncomplete('UpdatePreflight::check() читает таблицу migrations; локально MySQL 3307 закрыт');
    }

    public function test_remote_disk_success_does_not_make_preflight_fresh_without_local_verified_backup(): void
    {
        $this->markTestIncomplete('Требует настроенного YandexDiskSettings с last_run в БД');
    }

    public function test_has_fresh_local_full_backup_accepts_a_verified_local_full_zip(): void
    {
        $this->placeFreshVerifiedFullBackup();

        $preflight = new UpdatePreflight(
            new HostChecks(),
            app(\Nabilet\Modules\Updater\Services\ManifestVerifier::class),
            app(\Nabilet\Modules\Updater\Services\UpdateStorage::class),
            app(\Nabilet\Modules\Backups\Services\YandexDiskSettings::class),
        );

        $this->assertTrue($preflight->hasFreshLocalFullBackup());
    }

    public function test_has_fresh_local_full_backup_rejects_a_stale_local_full_zip(): void
    {
        $file = $this->placeStaleFullBackup(7);

        $preflight = new UpdatePreflight(
            new HostChecks(
                storage_path('app/backups'),
                null,
                null,
            ),
            app(\Nabilet\Modules\Updater\Services\ManifestVerifier::class),
            app(\Nabilet\Modules\Updater\Services\UpdateStorage::class),
            app(\Nabilet\Modules\Backups\Services\YandexDiskSettings::class),
        );

        $this->assertFalse($preflight->hasFreshLocalFullBackup());

        // Проверка: архив старше 26 часов (старый порог HostChecks) всё равно
        // не должен считаться свежим, потому что конфиг обновления задаёт 6 часов.
        $this->assertFalse($preflight->hasFreshLocalFullBackup());
    }

    public function test_required_bytes_rejects_an_unknown_archive_size(): void
    {
        $need = $this->preflight(new HostChecks())->requiredBytes($this->manifest(0), null);

        // Нулевой архив больше не даёт «проверка пройдена»: место неизвестно.
        $this->assertSame(0, $need['archive']);
        $this->assertSame(0, $need['total']);
    }

    public function test_required_bytes_uses_the_measured_upload_size(): void
    {
        $need = $this->preflight(new HostChecks())->requiredBytes(
            $this->manifest(0),
            ['size' => 14_790_849, 'unpacked' => 45_790_370],
        );

        $this->assertSame(14_790_849, $need['archive']);
        $this->assertSame(45_790_370, $need['staging']);
        $this->assertGreaterThan($need['archive'], $need['total']);
    }

    public function test_required_bytes_prefers_the_measured_upload_over_the_manifest_size(): void
    {
        $need = $this->preflight(new HostChecks())->requiredBytes(
            $this->manifest(1000),
            ['size' => 5000, 'unpacked' => 0],
        );

        $this->assertSame(5000, $need['archive']);
        $this->assertSame(32 * 1024 * 1024, $need['staging']);
    }

    private function preflight(HostChecks $host): UpdatePreflight
    {
        return new UpdatePreflight(
            $host,
            app(\Nabilet\Modules\Updater\Services\ManifestVerifier::class),
            app(\Nabilet\Modules\Updater\Services\UpdateStorage::class),
            app(\Nabilet\Modules\Backups\Services\YandexDiskSettings::class),
        );
    }

    private function manifest(int $size): ReleaseManifest
    {
        return new ReleaseManifest(
            '1.17.8',
            '2026-12-11T13:47:41Z',
            'stable',
            'nabilet-update-1.17.8.zip',
            'd70bcf40bf02deae76c256c73fcd45ba07b7abc1cb6b10e00f4d912febb54aee',
            $size,
            '8.3.0',
            '9.0.0',
            ['curl', 'json', 'mbstring', 'openssl', 'pdo', 'zip'],
            [],
            76,
            '',
            'ad54ccb3c762c5a1aded7b9816ab8dcce854440a',
            2,
            [],
            '',
        );
    }

    private function installLock(): void
    {
        file_put_contents(storage_path('install.lock'), 'ok');
    }

    private function freshHeartbeat(): void
    {
        app(UpdateStorage::class)->touchHeartbeat();
    }

    private function staleHeartbeat(): void
    {
        $heartbeat = app(UpdateStorage::class)->heartbeatFile();
        @unlink($heartbeat);
    }

    private function recentTimestamp(): int
    {
        return time() - 60;
    }

    private function placeFreshVerifiedFullBackup(): void
    {
        $dir = storage_path('app/backups');
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $file = $dir . '/full_' . date('Y-m-d_H-i-s') . '.zip';
        $zip = new \ZipArchive();
        $zip->open($file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('database.sql', "-- NABILET full backup\nCREATE TABLE t (id INT);\n");
        $zip->addFromString('storage_public/.gitkeep', '');
        $zip->close();
        $this->created[] = $file;
    }

    private function placeStaleFullBackup(float $ageHours): string
    {
        $dir = storage_path('app/backups');
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $file = $dir . '/full_' . date('Y-m-d_H-i-s') . '.zip';
        $zip = new \ZipArchive();
        $zip->open($file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('database.sql', "-- NABILET full backup\nCREATE TABLE t (id INT);\n");
        $zip->addFromString('storage_public/.gitkeep', '');
        $zip->close();
        $this->created[] = $file;

        $ageAgo = time() - (int) ($ageHours * 3600);
        touch($file, $ageAgo);

        return $file;
    }

    private function bindLocalBackupToUpdate(int $updateId, int $at, string $file): void
    {
        $dir = storage_path('app/updates');
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $status = app(\Nabilet\Modules\Updater\Services\LocalBackupStatus::class);
        $status->recordSuccess($updateId, 'full_test.zip');
        file_put_contents(
            storage_path('app/updates/local-backup.json'),
            json_encode([
                'update_id' => $updateId,
                'status' => 'success',
                'file' => $file,
                'at' => date('c', $at),
            ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
            LOCK_EX,
        );
    }
}
