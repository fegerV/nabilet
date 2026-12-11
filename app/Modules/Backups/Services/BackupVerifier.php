<?php

declare(strict_types=1);

namespace Nabilet\Modules\Backups\Services;

/**
 * Предполётная проверка резервной копии перед обновлением/восстановлением.
 *
 * Файл ненулевого размера НЕ является доказательством пригодности копии:
 * проверяется ZIP, отсутствие ZIP Slip и .env, лимиты и СОСТАВ архива.
 * Для `.enc` проверяются ключ и HMAC до всякой распаковки.
 *
 * Проверка учитывает тип копии: `files_*.zip` не обязан содержать SQL, а
 * `full_*.zip` обязан содержать именно `database.sql`. Вызов без типа сохраняет
 * прежнее поведение (любой непустой SQL внутри архива) — на нём опираются
 * апдейтер и CLI-проверка произвольного архива.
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

    /**
     * @param  string|null  $type  database | files | full; null → определить по имени
     * @return array{ok:bool, checks:list<array{name:string,ok:bool,detail:string}>}
     */
    public function verify(string $path, ?string $type = null): array
    {
        $type = $type ?? self::inferType($path);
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
                $checks[] = $this->check('decrypt', false, 'не удалось создать временный файл');

                return ['ok' => false, 'checks' => $checks];
            }
            try {
                $encryptor->decryptToFile($path, $temp);
                $checks[] = $this->check('decrypt', true, 'архив расшифрован');
            } catch (\Throwable $e) {
                $checks[] = $this->check('decrypt', false, 'ошибка расшифровки');
                @unlink($temp);
                $temp = null;

                return ['ok' => false, 'checks' => $checks];
            }
            $zipPath = $temp;
        }

        $head = (string) file_get_contents($zipPath, false, null, 0, 4);
        if ($head !== "PK\x03\x04" && $head !== "PK\x05\x06" && $head !== "PK\x07\x08") {
            // Сырой SQL-дамп: пригодность определяется структурой, а не ZIP.
            $valid = $type === null || $type === 'database'
                ? YandexDiskBackupService::dumpLooksValid($zipPath)
                : false;
            $checks[] = $this->check('sql_structure', $valid, $valid ? 'CREATE TABLE найден' : 'ожидался ZIP-архив или SQL-дамп');
            $checks[] = $this->check('format', $valid, $valid ? 'SQL-дамп' : 'неизвестный формат');

            if ($temp !== null && is_file($temp)) {
                @unlink($temp);
            }

            return ['ok' => $valid, 'checks' => $checks];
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
            $hasExpectedDump = false;
            $expectedDumpEmpty = false;
            $hasFiles = false;
            $hasManifest = false;
            $badPath = false;
            $hasEnv = false;
            $unpacked = 0;
            $integrity = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (str_contains($name, '..') || str_starts_with($name, '/') || preg_match('/^[A-Za-z]:/', $name) === 1) {
                    $badPath = true;
                }
                if (basename($name) === '.env' || str_ends_with($name, '/.env')) {
                    $hasEnv = true;
                }
                if (str_starts_with($name, 'storage_public/') && ! str_ends_with($name, '/')) {
                    $hasFiles = true;
                }
                if (basename($name) === BackupManifest::FILE) {
                    $hasManifest = true;
                }
                $stat = $zip->statIndex($i);
                $entrySize = (int) ($stat['size'] ?? 0);
                $unpacked += $entrySize;
                if (! str_ends_with($name, '/')) {
                    // Целостность проверяется потоком ниже: читать весь архив в
                    // память нельзя, он может быть больше memory_limit.
                    $integrity[] = [
                        'name' => $name,
                        'size' => $entrySize,
                        'crc' => (int) ($stat['crc'] ?? 0),
                    ];
                }
                if (str_ends_with(strtolower($name), '.sql')) {
                    $hasDump = true;
                    // Пустой дамп — не бэкап. Такой архив проходил проверку в
                    // учении 2026-12-04, когда mysqldump не смог подключиться.
                    if ($entrySize <= 0) {
                        $emptyDump = true;
                    }
                    if ($name === 'database.sql') {
                        $hasExpectedDump = true;
                        $expectedDumpEmpty = $entrySize <= 0;
                    }
                }
            }

            // CRC и фактический размер каждой записи: «файл открылся» не значит
            // «дамп читается». Обрезанный или повреждённый архив раньше проходил
            // проверку, потому что смотрели только центральный каталог.
            $integrityResult = $this->verifyEntryIntegrity($zip, $integrity);
            $checks[] = $this->check(
                'crc',
                $integrityResult['ok'],
                $integrityResult['detail'],
            );

            $zip->close();

            if ($type === 'files') {
                // Архив только файлов по определению не содержит SQL — его
                // отсутствие не является дефектом копии.
                $checks[] = $this->check('sql_dump', true, 'SQL не требуется для архива файлов');
                $checks[] = $this->check('files_content', $hasFiles || $hasManifest,
                    $hasFiles ? 'storage_public найден' : ($hasManifest ? 'пустой архив файлов с манифестом' : 'нет storage_public'));
            } else {
                $hasRequired = $type === 'full' || $type === 'database'
                    ? $hasExpectedDump && ! $expectedDumpEmpty
                    : $hasDump && ! $emptyDump;
                $detail = $type === 'files' ? '' : ($hasExpectedDump || $hasDump
                    ? (($emptyDump || $expectedDumpEmpty) ? 'дамп пуст' : 'дамп найден')
                    : 'дамп отсутствует');
                $checks[] = $this->check('sql_dump', $hasRequired, $detail);
                if ($type === 'full') {
                    $checks[] = $this->check('files_content', $hasFiles, $hasFiles ? 'storage_public найден' : 'нет storage_public');
                }
            }
            $checks[] = $this->check('no_zip_slip', ! $badPath, $badPath ? 'обнаружены .., абсолютные пути или диски' : 'пути безопасны');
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

    /**
     * Потоковая проверка CRC и фактического размера записей.
     *
     * Читаем по 1 МБ и считаем CRC32 на лету: даже архив в сотни мегабайт не
     * поднимает потребление памяти выше одного чанка. Без этой проверки
     * обрезанный или повреждённый дамп считался пригодным — центральный каталог
     * хранит правильный размер и CRC даже тогда, когда данные уже испорчены.
     *
     * @param  list<array{name:string,size:int,crc:int}>  $entries
     * @return array{ok:bool, detail:string}
     */
    private function verifyEntryIntegrity(\ZipArchive $zip, array $entries): array
    {
        if ($entries === []) {
            return ['ok' => false, 'detail' => 'в архиве нет файлов'];
        }

        $checked = 0;
        foreach ($entries as $entry) {
            $stream = @$zip->getStream($entry['name']);
            if ($stream === false) {
                return ['ok' => false, 'detail' => 'не читается запись: ' . $entry['name']];
            }

            $context = hash_init('crc32b');
            $bytes = 0;
            try {
                while (! feof($stream)) {
                    // Повреждённый поток libzip поднимает E_WARNING; для нас это
                    // ожидаемый результат проверки, а не сбой приложения.
                    $chunk = @fread($stream, 1024 * 1024);
                    if ($chunk === false) {
                        return ['ok' => false, 'detail' => 'ошибка чтения записи: ' . $entry['name']];
                    }
                    if ($chunk === '') {
                        continue;
                    }
                    $bytes += strlen($chunk);
                    hash_update($context, $chunk);
                }
            } finally {
                fclose($stream);
            }

            if ($bytes !== $entry['size']) {
                return ['ok' => false, 'detail' => sprintf(
                    'размер записи %s: %d вместо %d',
                    $entry['name'],
                    $bytes,
                    $entry['size'],
                )];
            }

            $expected = sprintf('%08x', $entry['crc'] & 0xFFFFFFFF);
            if (! hash_equals($expected, hash_final($context))) {
                return ['ok' => false, 'detail' => 'CRC не совпадает: ' . $entry['name']];
            }
            $checked++;
        }

        return ['ok' => true, 'detail' => $checked . ' файл(ов) проверено'];
    }

    /** Тип копии по имени файла (для вызовов без явного типа). */
    public static function inferType(string $path): ?string
    {
        $base = basename($path);
        if (str_ends_with(strtolower($base), '.enc')) {
            $base = substr($base, 0, -4);
        }
        if (str_starts_with($base, 'db_') || str_ends_with(strtolower($base), '.sql')) {
            return 'database';
        }
        if (str_starts_with($base, 'files_')) {
            return 'files';
        }
        if (str_starts_with($base, 'full_')) {
            return 'full';
        }

        return null;
    }

    /** @return array{name:string,ok:bool,detail:string} */
    private function check(string $name, bool $ok, string $detail): array
    {
        return ['name' => $name, 'ok' => $ok, 'detail' => $detail];
    }
}
