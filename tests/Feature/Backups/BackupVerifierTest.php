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
