<?php

declare(strict_types=1);

namespace Tests\Feature\Backups;

use Illuminate\Support\Facades\Config;
use Nabilet\Modules\Backups\Services\BackupEncryptor;
use Nabilet\Modules\Backups\Services\BackupManifest;
use Nabilet\Modules\Backups\Services\BackupRestoreService;
use Tests\TestCase;

/**
 * Реальное восстановление из ЗАШИФРОВАННОГО полного архива (файловый путь).
 *
 * Накат SQL-дампа требует `mysql` CLI, которого нет в локальном окружении (и на
 * шаред-хостинге Timeweb это внешний риск) — поэтому здесь честно проверяется
 * файловый сегмент: потоковая расшифровка `.enc` → извлечение ZIP → замена
 * `storage/app/public` с проверкой байт-в-байт восстановленного медиафайла.
 * Это тот же код (`preparePlainFile` → `decryptToFile` → `restoreFiles`), что
 * вызовется при полном восстановлении, но не требует исполняемого `mysql`.
 *
 * `storage/app/public` — общий для тестов каталог (там лежат фикстуры постеров),
 * поэтому до прогона его содержимое копируется во временный каталог, а в
 * `tearDown` — возвращается, чтобы тест не оставлял следов.
 */
final class EncryptedRestoreTest extends TestCase
{
    private const KEY = 'enc-test-key-0123456789abcdef';

    private ?string $snapshotDir = null;

    protected function setUp(): void
    {
        parent::setUp();
        Config::set('nabilet.backup.encryption_key', self::KEY);
        $this->snapshotDir = $this->snapshotPublicDir();
    }

    protected function tearDown(): void
    {
        $this->restorePublicDir($this->snapshotDir);
        foreach (glob(storage_path('app/backups/full_enc_test_*')) ?: [] as $f) {
            @unlink($f);
        }
        if ($this->snapshotDir !== null) {
            $this->rmDir($this->snapshotDir);
        }
        parent::tearDown();
    }

    public function test_encrypted_full_archive_restores_media_bytes_exactly(): void
    {
        $mediaBytes = str_repeat('MEDIA-DATA-', 500) . "\x00\x01\xff\xfe";
        $archivePath = $this->makeEncryptedFullArchive($mediaBytes);
        $name = basename($archivePath);

        $result = app(BackupRestoreService::class)->restore($name, 'files');

        $this->assertTrue($result['restored_files']);
        $this->assertFalse($result['restored_database']);

        // Медиафайл восстановлен байт-в-байт.
        $restored = storage_path('app/public/afisha/gallery/01.jpg');
        $this->assertFileExists($restored);
        $this->assertSame($mediaBytes, (string) file_get_contents($restored));
        $this->assertDirectoryExists(storage_path('app/public/afisha/gallery'));
    }

    public function test_restore_rejects_tampered_encrypted_archive(): void
    {
        $archivePath = $this->makeEncryptedFullArchive('media');

        $size = (int) filesize($archivePath);
        $fh = fopen($archivePath, 'r+b');
        fseek($fh, (int) ($size * 0.5));
        $b = fread($fh, 1);
        fseek($fh, -1, SEEK_CUR);
        fwrite($fh, $b === 'A' ? 'B' : 'A');
        fclose($fh);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/целостность|проверк/u');

        app(BackupRestoreService::class)->restore(basename($archivePath), 'files');
    }

    public function test_legacy_unencrypted_full_archive_restores_files(): void
    {
        $mediaBytes = 'legacy-media-'.bin2hex(random_bytes(8));
        $zipPath = sys_get_temp_dir().'/nabilet-legacy-'.bin2hex(random_bytes(6)).'.zip';
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('database.sql', "-- header\nCREATE TABLE orders (\n  id INT\n);\n");
        $zip->addFromString('storage_public/legacy.txt', $mediaBytes);
        $zip->close();

        $target = storage_path('app/backups/full_enc_test_legacy_'.bin2hex(random_bytes(4)).'.zip');
        copy($zipPath, $target);
        @unlink($zipPath);

        $result = app(BackupRestoreService::class)->restore(basename($target), 'files');

        $this->assertTrue($result['restored_files']);
        $this->assertSame($mediaBytes, (string) file_get_contents(storage_path('app/public/legacy.txt')));
    }

    /** Снимок содержимого storage/app/public во временный каталог. */
    private function snapshotPublicDir(): string
    {
        $dir = storage_path('app/public');
        $snap = sys_get_temp_dir().'/nabilet-public-snap-'.bin2hex(random_bytes(6));
        @mkdir($snap, 0755, true);
        if (is_dir($dir)) {
            foreach (scandir($dir) ?: [] as $e) {
                if ($e === '.' || $e === '..') {
                    continue;
                }
                $src = $dir.'/'.$e;
                $dst = $snap.'/'.$e;
                is_dir($src) ? $this->copyDir($src, $dst) : copy($src, $dst);
            }
        }

        return $snap;
    }

    private function restorePublicDir(string $snap): void
    {
        $dir = storage_path('app/public');
        if (is_dir($dir)) {
            foreach (scandir($dir) ?: [] as $e) {
                if ($e === '.' || $e === '..') {
                    continue;
                }
                $p = $dir.'/'.$e;
                is_dir($p) ? $this->rmDir($p) : @unlink($p);
            }
        } else {
            @mkdir($dir, 0755, true);
        }
        foreach (scandir($snap) ?: [] as $e) {
            if ($e === '.' || $e === '..') {
                continue;
            }
            $src = $snap.'/'.$e;
            $dst = $dir.'/'.$e;
            is_dir($src) ? $this->copyDir($src, $dst) : copy($src, $dst);
        }
    }

    private function copyDir(string $from, string $to): void
    {
        @mkdir($to, 0755, true);
        foreach (scandir($from) ?: [] as $e) {
            if ($e === '.' || $e === '..') {
                continue;
            }
            $s = $from.'/'.$e;
            $d = $to.'/'.$e;
            is_dir($s) ? $this->copyDir($s, $d) : copy($s, $d);
        }
    }

    private function rmDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $e) {
            if ($e === '.' || $e === '..') {
                continue;
            }
            $p = $dir.'/'.$e;
            is_dir($p) ? $this->rmDir($p) : @unlink($p);
        }
        @rmdir($dir);
    }

    private function makeEncryptedFullArchive(string $mediaBytes): string
    {
        $zipPath = sys_get_temp_dir().'/nabilet-full-'.bin2hex(random_bytes(6)).'.zip';
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('database.sql', "-- header\nCREATE TABLE orders (\n  id INT NOT NULL,\n  total_minor INT\n);\n");
        $zip->addFromString('storage_public/afisha/gallery/01.jpg', $mediaBytes);
        $zip->addFromString(BackupManifest::FILE, json_encode([
            'format' => 'nabilet-backup',
            'version' => 1,
            'data' => ['type' => 'full', 'app_version' => '1.17.6', 'created_at' => gmdate('c')],
        ]));
        $zip->close();

        $encrypted = (new BackupEncryptor(self::KEY))->encryptFile($zipPath);

        $target = storage_path('app/backups/full_enc_test_'.bin2hex(random_bytes(4)).'.zip.enc');
        copy($encrypted, $target);
        @unlink($zipPath);
        @unlink($encrypted);

        return $target;
    }
}
