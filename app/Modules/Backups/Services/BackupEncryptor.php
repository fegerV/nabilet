<?php

declare(strict_types=1);

namespace Nabilet\Modules\Backups\Services;

use Nabilet\Core\Support\HmacSignature;

/**
 * Шифрование файлов резервных копий.
 *
 * Два формата:
 *
 *  1. **Потоковый формат 2 (текущий)** — `NBLB1` + соль(16) + префикс nonce(4)
 *     + последовательность кадров `[тип(1)][длина(4)][шифротекст+тег]`.
 *     Каждый кадр шифруется AES-256-GCM (стандартный AEAD, не самодельный
 *     шифр) с ключом, выведенным через HKDF-SHA256 из настроенного ключа и
 *     случайной соли. Nonce = префикс + номер кадра, поэтому перестановка,
 *     вставка или удаление кадров не проходят проверку тега. Последний кадр
 *     помечен типом `final`: обрезанный архив отвергается, а не расшифровывается
 *     частично. Файл читается/пишется порциями по 1 МиБ — память не зависит
 *     от размера архива.
 *
 *  2. **Старый формат 1 (только чтение)** — `[IV(16)][HMAC(32)][шифротекст]`
 *     (AES-256-CBC + HMAC-SHA256). Оставлен для совместимости: копии,
 *     созданные до перехода, должны расшифровываться и восстанавливаться.
 *     Новые копии этим форматом не создаются.
 *
 * Пустой ключ — конфигурационная ошибка: бэкап не должен молча уходить в
 * открытом виде.
 */
final class BackupEncryptor
{
    // Формат 2.
    private const MAGIC = 'NBLB1';
    private const SALT_LEN = 16;
    private const NONCE_PREFIX_LEN = 4;
    private const HEADER_LEN = 25; // 5 + 16 + 4
    private const AEAD = 'aes-256-gcm';
    private const TAG_LEN = 16;
    private const CHUNK_SIZE = 1048576; // 1 МиБ открытого текста
    private const HKDF_INFO = 'nabilet-backup-v2';
    private const TYPE_DATA = 1;
    private const TYPE_FINAL = 2;

    // Формат 1 (legacy).
    private const LEGACY_CIPHER = 'aes-256-cbc';
    private const LEGACY_IV_LEN = 16;
    private const LEGACY_HMAC_LEN = 32;

    public function __construct(private readonly string $key)
    {
    }

    /**
     * Зашифровать файл потоково: пишет `<file>.enc` и возвращает его путь.
     * Пик памяти — один чанк (1 МиБ), а не весь архив.
     */
    public function encryptFile(string $sourcePath): string
    {
        $this->assertKey();

        if (! is_file($sourcePath)) {
            throw new \RuntimeException("Encrypt source file not found: {$sourcePath}");
        }

        $in = fopen($sourcePath, 'rb');
        if ($in === false) {
            throw new \RuntimeException("Cannot read source file: {$sourcePath}");
        }

        $targetPath = $sourcePath . '.enc';
        $partPath = $targetPath . '.part';
        $out = fopen($partPath, 'wb');
        if ($out === false) {
            fclose($in);
            throw new \RuntimeException("Cannot open encrypted backup for writing: {$partPath}");
        }

        try {
            $salt = random_bytes(self::SALT_LEN);
            $noncePrefix = random_bytes(self::NONCE_PREFIX_LEN);
            $header = self::MAGIC . $salt . $noncePrefix;
            $derivedKey = hash_hkdf('sha256', $this->key, 32, self::HKDF_INFO, $salt);

            $this->writeAll($out, $header);

            $index = 0;
            $pending = null;

            while (true) {
                $chunk = fread($in, self::CHUNK_SIZE);
                if ($chunk === false) {
                    throw new \RuntimeException('Failed to read source file while encrypting.');
                }
                $eof = feof($in);

                if ($pending !== null) {
                    $isFinal = $chunk === '' && $eof;
                    $this->writeFrame($out, $pending, $index++, $isFinal, $derivedKey, $header);
                    $pending = null;
                    if ($isFinal) {
                        break;
                    }
                }

                if ($chunk === '' && $eof) {
                    $this->writeFrame($out, '', $index++, true, $derivedKey, $header);
                    break;
                }

                $pending = $chunk;

                if ($eof) {
                    $this->writeFrame($out, $pending, $index++, true, $derivedKey, $header);
                    $pending = null;
                    break;
                }
            }
        } catch (\Throwable $e) {
            fclose($out);
            fclose($in);
            @unlink($partPath);

            throw $e;
        }

        fclose($out);
        fclose($in);

        if (is_file($targetPath)) {
            @unlink($targetPath);
        }
        if (! rename($partPath, $targetPath)) {
            @unlink($partPath);
            throw new \RuntimeException("Failed to finalize encrypted backup: {$targetPath}");
        }

        return $targetPath;
    }

    /**
     * Проверить целостность, ничего не расшифровывая на диск. Формат 2
     * проверяется потоково; формат 1 — по HMAC.
     */
    public function verifyIntegrity(string $encryptedPath): bool
    {
        try {
            $this->assertKey();

            $in = fopen($encryptedPath, 'rb');
            if ($in === false) {
                return false;
            }

            try {
                $header = fread($in, self::HEADER_LEN);
                if (strlen((string) $header) < self::HEADER_LEN || ! str_starts_with((string) $header, self::MAGIC)) {
                    return $this->verifyLegacy($encryptedPath);
                }

                return $this->verifyStream($in, (string) $header);
            } finally {
                fclose($in);
            }
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Расшифровать файл и вернуть открытый текст. Для больших архивов
     * предпочтителен {@see decryptToFile()}: он не держит всё в памяти.
     */
    public function decrypt(string $encryptedPath): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'nabilet-dec-');
        if ($tmp === false) {
            throw new \RuntimeException('Cannot create temp file for decryption.');
        }

        try {
            $this->decryptToFile($encryptedPath, $tmp);
            $plain = file_get_contents($tmp);
            if ($plain === false) {
                throw new \RuntimeException('Cannot read decrypted temp file.');
            }

            return $plain;
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * Расшифровать файл потоково в `$targetPath`. Формат 1 (legacy) тоже
     * поддержан. При ошибке целевой файл удаляется — частичный открытый
     * дамп не остаётся на диске.
     */
    public function decryptToFile(string $encryptedPath, string $targetPath): void
    {
        $this->assertKey();

        $in = fopen($encryptedPath, 'rb');
        if ($in === false) {
            throw new \RuntimeException("Cannot read encrypted file: {$encryptedPath}");
        }

        $out = null;

        try {
            $header = fread($in, self::HEADER_LEN);
            if (strlen((string) $header) < self::HEADER_LEN || ! str_starts_with((string) $header, self::MAGIC)) {
                fclose($in);
                $in = null;
                $plain = $this->decryptLegacy($encryptedPath);
                if (file_put_contents($targetPath, $plain) === false) {
                    throw new \RuntimeException("Failed to write decrypted file: {$targetPath}");
                }

                return;
            }

            $salt = substr((string) $header, strlen(self::MAGIC), self::SALT_LEN);
            $noncePrefix = substr((string) $header, strlen(self::MAGIC) + self::SALT_LEN, self::NONCE_PREFIX_LEN);
            $derivedKey = hash_hkdf('sha256', $this->key, 32, self::HKDF_INFO, $salt);

            $out = fopen($targetPath, 'wb');
            if ($out === false) {
                throw new \RuntimeException("Failed to open decrypted file for writing: {$targetPath}");
            }

            $index = 0;

            while (true) {
                [$type, $plain] = $this->readFrame($in, $index, $derivedKey, (string) $header, $noncePrefix);

                $this->writeAll($out, $plain);
                $index++;

                if ($type === self::TYPE_FINAL) {
                    if (! $this->atEof($in)) {
                        // Данные после финального кадра — подмена/склейка.
                        throw new \RuntimeException('Backup integrity check failed: trailing data after final chunk.');
                    }
                    break;
                }
            }
        } catch (\Throwable $e) {
            if (is_resource($out)) {
                fclose($out);
            }
            if (is_resource($in)) {
                fclose($in);
            }
            @unlink($targetPath);

            throw $e;
        }

        if (is_resource($out)) {
            fclose($out);
        }
        if (is_resource($in)) {
            fclose($in);
        }
    }

    /** Записать один кадр: тип, длина, шифротекст с тегом GCM. */
    private function writeFrame($out, string $plain, int $index, bool $isFinal, string $derivedKey, string $header): void
    {
        $type = $isFinal ? self::TYPE_FINAL : self::TYPE_DATA;
        $nonce = $this->nonce($header, $index);
        $tag = '';
        $cipher = openssl_encrypt(
            $plain,
            self::AEAD,
            $derivedKey,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            $header . chr($type),
            self::TAG_LEN,
        );

        if ($cipher === false) {
            throw new \RuntimeException('Failed to encrypt a backup chunk (AES-256-GCM).');
        }

        $this->writeAll($out, chr($type) . pack('N', strlen($cipher) + self::TAG_LEN) . $cipher . $tag);
    }

    /**
     * Прочитать и проверить один кадр.
     *
     * @return array{0:int,1:string} [тип кадра, открытый текст]
     */
    private function readFrame($in, int $index, string $derivedKey, string $header, string $noncePrefix): array
    {
        $typeByte = fread($in, 1);
        if ($typeByte === false || $typeByte === '') {
            throw new \RuntimeException('Backup integrity check failed: truncated archive (no final chunk).');
        }
        $type = ord($typeByte);
        if ($type !== self::TYPE_DATA && $type !== self::TYPE_FINAL) {
            throw new \RuntimeException('Backup integrity check failed: unknown chunk type.');
        }

        $lenBytes = $this->readExactly($in, 4);
        $len = unpack('N', $lenBytes)[1] ?? 0;
        if ($len < self::TAG_LEN || $len > self::CHUNK_SIZE + self::TAG_LEN) {
            throw new \RuntimeException('Backup integrity check failed: invalid chunk length.');
        }

        $payload = $this->readExactly($in, $len);
        $tag = substr($payload, -self::TAG_LEN);
        $cipher = substr($payload, 0, -self::TAG_LEN);

        $plain = openssl_decrypt(
            $cipher,
            self::AEAD,
            $derivedKey,
            OPENSSL_RAW_DATA,
            $noncePrefix . $this->packIndex($index),
            $tag,
            $header . chr($type),
        );

        if ($plain === false) {
            throw new \RuntimeException('Backup integrity check failed (wrong key, corrupt or tampered file).');
        }

        return [$type, $plain];
    }

    /** Потоковая проверка формата 2 без записи открытого текста. */
    private function verifyStream($in, string $header): bool
    {
        $salt = substr($header, strlen(self::MAGIC), self::SALT_LEN);
        $noncePrefix = substr($header, strlen(self::MAGIC) + self::SALT_LEN, self::NONCE_PREFIX_LEN);
        $derivedKey = hash_hkdf('sha256', $this->key, 32, self::HKDF_INFO, $salt);

        $index = 0;
        while (true) {
            [$type] = $this->readFrame($in, $index, $derivedKey, $header, $noncePrefix);
            $index++;
            if ($type === self::TYPE_FINAL) {
                return $this->atEof($in);
            }
        }
    }

    /**
     * Достигнут ли конец файла ПОСЛЕ финального кадра. `feof()` после чтения
     * ровно до последнего байта ещё не выставлен, поэтому пробуем прочитать
     * один байт: пусто и EOF — конец; иначе — лишние данные.
     */
    private function atEof($in): bool
    {
        $byte = fread($in, 1);

        return $byte === '' && feof($in);
    }

    private function verifyLegacy(string $encryptedPath): bool
    {
        $payload = file_get_contents($encryptedPath);
        if ($payload === false || strlen($payload) < self::LEGACY_IV_LEN + self::LEGACY_HMAC_LEN) {
            return false;
        }
        $iv = substr($payload, 0, self::LEGACY_IV_LEN);
        $expected = substr($payload, self::LEGACY_IV_LEN, self::LEGACY_HMAC_LEN);
        $cipher = substr($payload, self::LEGACY_IV_LEN + self::LEGACY_HMAC_LEN);

        return hash_equals($expected, HmacSignature::digest($iv . $cipher, $this->key, true));
    }

    /** Расшифровка старого формата 1 (AES-256-CBC + HMAC). */
    private function decryptLegacy(string $encryptedPath): string
    {
        $payload = file_get_contents($encryptedPath);
        if ($payload === false) {
            throw new \RuntimeException("Cannot read encrypted file: {$encryptedPath}");
        }
        if (strlen($payload) < self::LEGACY_IV_LEN + self::LEGACY_HMAC_LEN) {
            throw new \RuntimeException('Encrypted backup file is too short (corrupt).');
        }

        $iv = substr($payload, 0, self::LEGACY_IV_LEN);
        $expectedHmac = substr($payload, self::LEGACY_IV_LEN, self::LEGACY_HMAC_LEN);
        $cipher = substr($payload, self::LEGACY_IV_LEN + self::LEGACY_HMAC_LEN);
        $actualHmac = HmacSignature::digest($iv . $cipher, $this->key, true);

        if (! hash_equals($expectedHmac, $actualHmac)) {
            throw new \RuntimeException('Backup integrity check failed (wrong key or corrupt file).');
        }

        $plain = openssl_decrypt($cipher, self::LEGACY_CIPHER, $this->key, OPENSSL_RAW_DATA, $iv);
        if ($plain === false) {
            throw new \RuntimeException('Failed to decrypt the backup file (openssl_decrypt).');
        }

        return $plain;
    }

    private function nonce(string $header, int $index): string
    {
        $noncePrefix = substr($header, strlen(self::MAGIC) + self::SALT_LEN, self::NONCE_PREFIX_LEN);

        return $noncePrefix . $this->packIndex($index);
    }

    private function packIndex(int $index): string
    {
        return pack('N', ($index >> 32) & 0xFFFFFFFF) . pack('N', $index & 0xFFFFFFFF);
    }

    private function readExactly($in, int $length): string
    {
        $buffer = '';
        while (strlen($buffer) < $length) {
            $chunk = fread($in, $length - strlen($buffer));
            if ($chunk === false || $chunk === '') {
                throw new \RuntimeException('Backup integrity check failed: unexpected end of file.');
            }
            $buffer .= $chunk;
        }

        return $buffer;
    }

    private function writeAll($out, string $data): void
    {
        $offset = 0;
        $length = strlen($data);
        while ($offset < $length) {
            $written = fwrite($out, substr($data, $offset));
            if ($written === false || $written === 0) {
                throw new \RuntimeException('Failed to write encrypted backup data.');
            }
            $offset += $written;
        }
    }

    private function assertKey(): void
    {
        if ($this->key === '') {
            throw new \RuntimeException(
                'NABILET_BACKUP_ENCRYPTION_KEY is not configured; cannot encrypt/decrypt backups.'
            );
        }
    }
}
