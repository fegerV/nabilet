<?php

declare(strict_types=1);

namespace Tests\Feature\Backups;

use Nabilet\Modules\Backups\Services\BackupEncryptor;
use Nabilet\Modules\Backups\Services\BackupVerifier;
use PHPUnit\Framework\TestCase;

final class BackupVerifierTest extends TestCase
{
    public function test_accepts_a_zip_with_a_sql_dump_and_no_secrets(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'nabilet-backup-') ?: '';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('db_nabilet_2026-01-01_00-00-00.sql', 'SELECT 1;');
        $zip->addFromString('storage/app/public/poster.jpg', 'JPEG');
        $zip->close();

        try {
            $result = (new BackupVerifier())->verify($path);
            $this->assertTrue($result['ok'], json_encode($result, JSON_UNESCAPED_UNICODE));
            $this->assertTrue($this->check($result, 'sql_dump'));
            $this->assertTrue($this->check($result, 'no_env'));
        } finally {
            @unlink($path);
        }
    }

    public function test_rejects_archives_without_a_dump_with_env_or_with_zip_slip(): void
    {
        $cases = [
            ['no_dump', null, null],
            ['empty_dump', 'db.sql', ''],
            ['env_secret', '.env', 'APP_KEY=secret'],
            ['zip_slip', '../outside.sql', 'SELECT 1;'],
        ];
        foreach ($cases as [$name, $entry, $content]) {
            $path = tempnam(sys_get_temp_dir(), 'nabilet-backup-') ?: '';
            $zip = new \ZipArchive();
            $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
            if ($entry !== null) {
                $zip->addFromString($entry, (string) $content);
            } else {
                $zip->addFromString('storage/app/public/poster.jpg', 'JPEG');
            }
            $zip->close();

            try {
                $result = (new BackupVerifier())->verify($path);
                $this->assertFalse($result['ok'], $name . ' должен быть отклонён');
            } finally {
                @unlink($path);
            }
        }
    }

    public function test_files_type_accepts_an_archive_without_sql_and_rejects_a_text_zip(): void
    {
        $zipPath = tempnam(sys_get_temp_dir(), 'nabilet-files-') ?: '';
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('storage_public/gallery/01.jpg', 'MEDIA');
        $zip->close();

        try {
            $result = (new BackupVerifier())->verify($zipPath, 'files');
            $this->assertTrue($result['ok'], json_encode($result, JSON_UNESCAPED_UNICODE));
            $this->assertTrue($this->check($result, 'files_content'));
        } finally {
            @unlink($zipPath);
        }

        $fake = tempnam(sys_get_temp_dir(), 'nabilet-files-') ?: '';
        file_put_contents($fake, 'это не архив, а текст');
        try {
            $result = (new BackupVerifier())->verify($fake, 'files');
            $this->assertFalse($result['ok'], 'текстовый файл с любым расширением не должен проходить проверку');
            $this->assertFalse($this->check($result, 'zip_open'));
        } finally {
            @unlink($fake);
        }
    }

    public function test_full_type_requires_the_expected_database_sql(): void
    {
        $zipPath = tempnam(sys_get_temp_dir(), 'nabilet-full-') ?: '';
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('storage_public/a.txt', 'MEDIA');
        $zip->addFromString('some-random-dump.sql', 'SELECT 1;');
        $zip->close();

        try {
            $result = (new BackupVerifier())->verify($zipPath, 'full');
            $this->assertFalse($result['ok'], 'полная копия без database.sql не должна проходить проверку');
            $this->assertFalse($this->check($result, 'sql_dump'));
        } finally {
            @unlink($zipPath);
        }
    }

    public function test_encrypted_backup_requires_a_key_and_valid_hmac(): void
    {
        $plain = tempnam(sys_get_temp_dir(), 'nabilet-backup-') ?: '';
        $zip = new \ZipArchive();
        $zip->open($plain, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('db.sql', 'SELECT 1;');
        $zip->close();

        $key = str_repeat('k', 32);
        $encrypted = (new BackupEncryptor($key))->encryptFile($plain);
        try {
            putenv('NABILET_BACKUP_ENCRYPTION_KEY');
            $result = (new BackupVerifier())->verify($encrypted);
            $this->assertFalse($this->check($result, 'decryption_key'));

            putenv('NABILET_BACKUP_ENCRYPTION_KEY=' . $key);
            $result = (new BackupVerifier())->verify($encrypted);
            $this->assertTrue($result['ok'], json_encode($result, JSON_UNESCAPED_UNICODE));
        } finally {
            putenv('NABILET_BACKUP_ENCRYPTION_KEY');
            @unlink($plain);
            @unlink($encrypted);
        }
    }

    public function test_rejects_a_corrupted_archive_instead_of_trusting_the_directory(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'nabilet-backup-') ?: '';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        // Несжимаемые данные: повреждение в потоке не маскируется deflate.
        $zip->addFromString('db_nabilet.sql', str_repeat('INSERT INTO t VALUES (1);', 2000));
        $zip->close();

        $raw = (string) file_get_contents($path);
        // Портим байт внутри данных записи, оставляя центральный каталог целым:
        // именно так выглядит обрезанный/испорченный бэкап, который раньше
        // проходил проверку «файл открывается, SQL внутри есть».
        $offset = 60;
        $raw[$offset] = chr(ord($raw[$offset]) ^ 0xFF);
        file_put_contents($path, $raw);

        try {
            $result = (new BackupVerifier())->verify($path);
            $this->assertFalse($result['ok'], 'повреждённый архив не должен считаться пригодной копией');
        } finally {
            @unlink($path);
        }
    }

    public function test_reports_entry_integrity_for_a_valid_archive(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'nabilet-backup-') ?: '';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('db.sql', 'SELECT 1;');
        $zip->addFromString('storage_public/a.bin', random_bytes(4096));
        $zip->close();

        try {
            $result = (new BackupVerifier())->verify($path);
            $this->assertTrue($this->check($result, 'crc'), json_encode($result, JSON_UNESCAPED_UNICODE));
        } finally {
            @unlink($path);
        }
    }

    /** @param array<string, mixed> $result */
    private function check(array $result, string $name): bool
    {
        foreach ($result['checks'] ?? [] as $check) {
            if (($check['name'] ?? null) === $name) {
                return (bool) $check['ok'];
            }
        }

        return false;
    }
}
