<?php

declare(strict_types=1);

namespace Nabilet\Modules\Backups\Services;

/**
 * Предполётная проверка резервной копии перед обновлением/восстановлением.
 *
 * Файл ненулевого размера НЕ является доказательством пригодности копии:
 * проверяется ZIP, отсутствие ZIP Slip и .env, наличие SQL-дампа и предел
 * распакованного объёма. Для .enc проверяются ключ и HMAC.
 */
final class BackupVerifier
{
    public const MAX_ARCHIVE_BYTES = 2 * 1024 * 1024 * 1024;
    public const MAX_UNPACKED_BYTES = 8 * 1024 * 1024 * 1024;

    /**
     * @param string|null $encryptionKey ключ для .enc; null → NABILET_BACKUP_ENCRYPTION_KEY
     */
    public function __construct(private readonly ?string $encryptionKey = null)
    {
    }

    /** @return array{ok:bool, checks:list<array{name:string,ok:bool,detail:string}>} */
    public function verify(string $path): array
    {
        $checks = [];
        $checks[] = $this->check('file_exists', is_file($path), $path);
        if (! is_file($path)) {
            return ['ok' => false, 'checks' => $checks];
        }

        $size = (int) filesize($path);
        $checks[] = $this->check('non_empty', $size > 0, (string) $size . ' bytes');
        $checks[] = $this->check('size_limit', $size <= self::MAX_ARCHIVE_BYTES, (string) $size . ' bytes');

        $zipPath = $path;
        $temp = null;
        if (str_ends_with($path, '.enc')) {
            $key = $this->encryptionKey ?? (string) (getenv('NABILET_BACKUP_ENCRYPTION_KEY') ?: '');
            $checks[] = $this->check('decryption_key', $key !== '', $key === '' ? 'ключ не задан' : 'доступен');
            if ($key === '') {
                return ['ok' => false, 'checks' => $checks];
            }
            $encryptor = new BackupEncryptor($key);
            $integrity = $encryptor->verifyIntegrity($path);
            $checks[] = $this->check('hmac', $integrity, 'Целостность зашифрованного архива');
            if (! $integrity) {
                return ['ok' => false, 'checks' => $checks];
            }
            $temp = tempnam(sys_get_temp_dir(), 'nabilet-backup-');
            if ($temp === false) {
                return ['ok' => false, 'checks' => $checks];
            }
            $encryptor->decryptToFile($path, $temp);
            $zipPath = $temp;
        }

        try {
            $zip = new \ZipArchive();
            $opened = $zip->open($zipPath) === true;
            $checks[] = $this->check('zip_open', $opened, $opened ? 'открыт' : 'не открыт');
            if (! $opened) {
                return ['ok' => false, 'checks' => $checks];
            }

            $hasDump = false;
            $emptyDump = false;
            $badPath = false;
            $hasEnv = false;
            $unpacked = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (str_contains($name, '..') || str_starts_with($name, '/')) {
                    $badPath = true;
                }
                if (basename($name) === '.env' || str_ends_with($name, '/.env')) {
                    $hasEnv = true;
                }
                if (str_ends_with(strtolower($name), '.sql')) {
                    $hasDump = true;
                    // Пустой дамп — не бэкап. Такой архив проходил проверку
                    // в учении 2026-12-04, когда mysqldump не смог подключиться.
                    $stat = $zip->statIndex($i);
                    if ((int) ($stat['size'] ?? 0) <= 0) {
                        $emptyDump = true;
                    }
                }
                $stat = $zip->statIndex($i);
                $unpacked += (int) ($stat['size'] ?? 0);
            }
            $zip->close();

            $checks[] = $this->check('sql_dump', $hasDump && ! $emptyDump, $hasDump ? ($emptyDump ? 'дамп пуст' : 'дамп найден') : 'дамп отсутствует');
            $checks[] = $this->check('no_zip_slip', ! $badPath, $badPath ? 'обнаружены .. или абсолютные пути' : 'пути безопасны');
            $checks[] = $this->check('no_env', ! $hasEnv, $hasEnv ? '.env внутри архива' : 'секретов нет');
            $checks[] = $this->check('unpacked_size', $unpacked <= self::MAX_UNPACKED_BYTES, (string) $unpacked . ' bytes');
        } finally {
            if ($temp !== null && is_file($temp)) {
                @unlink($temp);
            }
        }

        $ok = true;
        foreach ($checks as $check) {
            if (! $check['ok']) {
                $ok = false;
            }
        }

        return ['ok' => $ok, 'checks' => $checks];
    }

    /** @return array{name:string,ok:bool,detail:string} */
    private function check(string $name, bool $ok, string $detail): array
    {
        return ['name' => $name, 'ok' => $ok, 'detail' => $detail];
    }
}
