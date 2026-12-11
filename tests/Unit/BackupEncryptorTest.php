<?php

declare(strict_types=1);

namespace Nabilet\Tests\Unit;

use Nabilet\Modules\Backups\Services\BackupEncryptor;
use Nabilet\Tests\Support\TestCase;

/**
 * Шифрование бэкапов (AES-256-CBC + HMAC).
 *
 * Проверяет:
 *   - круговая: зашифрованный файл расшифровывается обратно в исходный текст;
 *   - шифротекст не содержит открытый текст (реальный уровень защиты);
 *   - повреждение (битовая правка) детектится HMAC, а не молча расшифровывается;
 *   - пустой ключ — конфигурационная ошибка, а не тихий открытый вывод.
 */
final class BackupEncryptorTest extends TestCase
{
    private const KEY = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    public function test_round_trip_restores_the_plaintext(): void
    {
        $encryptor = new BackupEncryptor(self::KEY);
        $plain = 'START TRANSACTION; INSERT INTO users ... COMMIT;';

        $tmp = tempnam(sys_get_temp_dir(), 'bkp_');
        file_put_contents($tmp, $plain);

        $enc = $encryptor->encryptFile($tmp);
        $this->assertSame(true, is_file($enc), 'зашифрованный файл должен существовать');

        $this->assertSame($plain, $encryptor->decrypt($enc));

        @unlink($enc);
        @unlink($tmp);

        @unlink($enc);
    }

    public function test_ciphertext_does_not_contain_plaintext(): void
    {
        $encryptor = new BackupEncryptor(self::KEY);
        $plain = 'SUPER-SECRET-DB-CONTENT';

        $tmp = tempnam(sys_get_temp_dir(), 'bkp_');
        file_put_contents($tmp, $plain);

        $enc = $encryptor->encryptFile($tmp);
        $cipher = file_get_contents($enc);

        $this->assertSame(true, is_string($cipher));
        $this->assertSame(false, str_contains((string) $cipher, $plain), 'открытый текст засветился в шифротексте');

        @unlink($enc);
        @unlink($tmp);
    }

    public function test_tampering_is_detected_by_hmac(): void
    {
        $encryptor = new BackupEncryptor(self::KEY);

        $tmp = tempnam(sys_get_temp_dir(), 'bkp_');
        file_put_contents($tmp, 'plain');
        $enc = $encryptor->encryptFile($tmp);

        // Портим один байт в хвосте шифротекста (после IV+HMAC).
        $contents = file_get_contents($enc);
        $pos = strlen($contents) - 1;
        $contents[$pos] = $contents[$pos] === 'A' ? 'B' : 'A';
        file_put_contents($enc, $contents);

        try {
            $encryptor->decrypt($enc);
            $this->fail('Повреждённый шифротекст не должен расшифровываться');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('integrity', $e->getMessage());
        }

        @unlink($enc);
    }

    public function test_empty_key_is_rejected(): void
    {
        $encryptor = new BackupEncryptor('');

        $tmp = tempnam(sys_get_temp_dir(), 'bkp_');
        file_put_contents($tmp, 'plain');

        try {
            $encryptor->encryptFile($tmp);
            $this->fail('Пустой ключ должен быть ошибкой');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('ENCRYPTION_KEY', $e->getMessage());
        }

        @unlink($tmp);
    }

    public function test_streaming_round_trip_across_multiple_chunks(): void
    {
        $encryptor = new BackupEncryptor(self::KEY);

        // 2.5 МиБ: несколько чанков по 1 МиБ, чтобы проверить потоковую запись.
        $plain = random_bytes(2_500_000);
        $tmp = tempnam(sys_get_temp_dir(), 'bkp_');
        file_put_contents($tmp, $plain);

        $enc = $encryptor->encryptFile($tmp);

        $this->assertTrue($encryptor->verifyIntegrity($enc));

        $target = tempnam(sys_get_temp_dir(), 'dec_');
        $encryptor->decryptToFile($enc, $target);
        $this->assertSame(strlen($plain), filesize($target));
        $this->assertSame(hash('sha256', $plain), hash_file('sha256', $target));

        @unlink($enc);
        @unlink($tmp);
        @unlink($target);
    }

    public function test_new_format_has_magic_header_and_is_not_legacy_length(): void
    {
        $encryptor = new BackupEncryptor(self::KEY);
        $tmp = tempnam(sys_get_temp_dir(), 'bkp_');
        file_put_contents($tmp, 'abc');
        $enc = $encryptor->encryptFile($tmp);

        $head = (string) file_get_contents($enc, false, null, 0, 5);
        $this->assertSame('NBLB1', $head);

        @unlink($enc);
        @unlink($tmp);
    }

    public function test_empty_file_round_trip(): void
    {
        $encryptor = new BackupEncryptor(self::KEY);
        $tmp = tempnam(sys_get_temp_dir(), 'bkp_');
        file_put_contents($tmp, '');
        $enc = $encryptor->encryptFile($tmp);

        $this->assertTrue($encryptor->verifyIntegrity($enc));
        $this->assertSame('', $encryptor->decrypt($enc));

        @unlink($enc);
        @unlink($tmp);
    }

    public function test_legacy_cbc_hmac_archive_is_still_readable(): void
    {
        // Собираем файл СТАРОГО формата вручную: [IV(16)][HMAC(32)][CBC].
        $plain = 'OLD-FORMAT-DUMP';
        $iv = random_bytes(16);
        $cipher = openssl_encrypt($plain, 'aes-256-cbc', self::KEY, OPENSSL_RAW_DATA, $iv);
        $this->assertTrue(is_string($cipher));
        $cipher = (string) $cipher;
        $hmac = hash_hmac('sha256', $iv . $cipher, self::KEY, true);

        $path = tempnam(sys_get_temp_dir(), 'legacy_');
        file_put_contents($path, $iv . $hmac . $cipher);

        $encryptor = new BackupEncryptor(self::KEY);
        $this->assertTrue($encryptor->verifyIntegrity($path), 'старый .enc должен проверяться по HMAC');
        $this->assertSame($plain, $encryptor->decrypt($path));

        @unlink($path);
    }

    public function test_truncated_stream_is_rejected(): void
    {
        $encryptor = new BackupEncryptor(self::KEY);
        $tmp = tempnam(sys_get_temp_dir(), 'bkp_');
        file_put_contents($tmp, random_bytes(2_000_000));
        $enc = $encryptor->encryptFile($tmp);

        // Обрезаем хвост: финальный кадр теряется, архив не должен «тихо» открыться.
        $contents = (string) file_get_contents($enc);
        file_put_contents($enc, substr($contents, 0, (int) (strlen($contents) * 0.6)));

        $this->assertFalse($encryptor->verifyIntegrity($enc));
        try {
            $encryptor->decrypt($enc);
            $this->fail('Обрезанный архив не должен расшифровываться');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('integrity', $e->getMessage());
        }

        @unlink($enc);
        @unlink($tmp);
    }
}
