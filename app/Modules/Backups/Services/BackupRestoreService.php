<?php

declare(strict_types=1);

namespace Nabilet\Modules\Backups\Services;

use Nabilet\Core\Errors\NotFoundError;
use Nabilet\Core\Errors\ValidationError;
use Nabilet\Core\Support\Sha256Hex;

/**
 * Восстановление из резервной копии.
 *
 * Бэкап считается существующим только когда его реально восстановили; поэтому
 * механизм восстановления — обязательная часть контура бэкапов (ТЗ §72).
 *
 * Поддерживаются локальные копии трёх видов:
 *   - `db_*.sql[.enc]`   — « дамп БД;
 *   - `files_*.zip[.enc]` — архив файлов storage/public (+ отметка о конфиге);
 *   - `full_*.zip[.enc]` — database.sql + storage_public (+ отметка о конфиге).
 *
 * Безопасность:
 *   - путь и имя файла строго валидируются (только `storage/app/backups`);
 *   - архив ПРОВЕРЯЕТСЯ (`BackupVerifier`) до любой деструктивной операции;
 *   - дамп БД применяется через `mysql --defaults-extra-file` (пароль не едет
 *     в командной строке) и только через обёртку с режимом обслуживания;
 *   - извлечение файлов защищено от ZIP Slip повторной проверкой пути.
 *
 * Конфигурация (.env/APP_KEY) при восстановлении НЕ применяется автоматически:
 * накат чужого конфига поверх работающей установки ломает шифрование и
 * интеграции. Наличие конфига в архиве только сообщается в отчёте.
 */
final class BackupRestoreService
{
    public const DIR = 'backups';

    public const CONFIRM = 'RESTORE';

    public function __construct(private readonly BackupVerifier $verifier)
    {
    }

    /**
     * Безопасный абсолютный путь к локальному файлу бэкапа.
     */
    public function resolveLocalPath(string $file): string
    {
        $base = basename($file);
        if ($base !== $file || preg_match('/^[A-Za-z0-9._-]+$/', $file) !== 1) {
            throw new NotFoundError('Backup', $file);
        }

        $full = storage_path('app/' . self::DIR . '/' . $base);
        if (! is_file($full)) {
            throw new NotFoundError('Backup', $file);
        }

        return $full;
    }

    /**
     * Проверка копии + сведения для интерфейса.
     *
     * @return array{ok: bool, file: string, type: string, targets: list<string>, manifest: array<string, mixed>|null, checks: list<array{name:string,ok:bool,detail:string}>}
     */
    public function details(string $file): array
    {
        $path = $this->resolveLocalPath($file);
        $type = $this->backupType($path);
        $verified = $this->verifyCopy($path);

        return [
            'ok' => $verified['ok'],
            'file' => basename($path),
            'type' => $type,
            'targets' => $this->targetsFor($type),
            'manifest' => $this->readManifest($path),
            'checks' => $verified['checks'],
        ];
    }

    /** @return array<string, mixed>|null */
    private function readManifest(string $path): ?array
    {
        $current = $this->preparePlainFile($path);
        $cleanup = $current !== $path ? [$current] : [];

        try {
            $head = (string) file_get_contents($current, false, null, 0, 4);
            if ($head !== "PK\x03\x04") {
                return null;
            }

            $zip = new \ZipArchive();
            if ($zip->open($current) !== true) {
                return null;
            }
            $raw = $zip->getFromName(BackupManifest::FILE);
            $zip->close();

            $decoded = BackupManifest::fromJson(is_string($raw) ? $raw : null);

            return $decoded['data'] ?? null;
        } finally {
            foreach ($cleanup as $tmp) {
                if (is_file($tmp)) {
                    @unlink($tmp);
                }
            }
        }
    }

    /**
     * Импорт загруженного архива в локальное хранилище восстановления.
     *
     * Файл сохраняется в `storage/app/backups/` под безопасным именем (та же
     * зона, где лежат локальные копии), благодаря чему `details()`/`restore()`
     * работают с ним без изменения контракта. Имя перегенерируется как
     * `import_<unix>_<hash>.zip[.enc]`, чтобы исключить подмену и конфликты.
     *
     * @param  string  $sourcePath  реальный путь к загруженному временному файлу
     * @param  string  $originalName  оригинальное имя с клиента (для проверки типа)
     * @param  int  $sizeBytes  размер (для лимита)
     * @return array{name: string, path: string}
     */
    public function import(string $sourcePath, string $originalName, int $sizeBytes): array
    {
        $name = basename($originalName);
        if (! str_ends_with(strtolower($name), '.zip')
            && ! str_ends_with(strtolower($name), '.enc')
            && ! str_ends_with(strtolower($name), '.sql')) {
            throw new ValidationError(['file' => ['Разрешены только архивы .zip, .enc или дампы .sql.']]);
        }

        if ($sizeBytes > (int) config('updates.max_bytes', 64 * 1024 * 1024) * 4) {
            throw new ValidationError(['file' => ['Файл слишком большой.']]);
        }

        $dir = storage_path('app/' . self::DIR);
        if (! is_dir($dir) && ! mkdir($dir, 0755, true) && ! is_dir($dir)) {
            throw new \RuntimeException('Не удалось создать каталог восстановления.');
        }

        $storedName = 'import_' . time() . '_' . substr(Sha256Hex::of($sourcePath), 0, 12)
            . (str_ends_with(strtolower($name), '.enc') ? '.enc' : (str_ends_with(strtolower($name), '.sql') ? '.sql' : '.zip'));
        $target = $dir . '/' . $storedName;

        if (! copy($sourcePath, $target)) {
            throw new \RuntimeException('Не удалось сохранить загруженный архив.');
        }

        return ['name' => $storedName, 'path' => $target];
    }

    /**
     * Применить восстановление.
     *
     * @param  string  $file  имя файла в storage/app/backups
     * @param  string  $scope  database | files | full
     * @param  (callable(string, int, string, string): void)|null  $onProgress
     *         вызывается по мере выполнения этапов: (этап, процент, состояние, деталь)
     * @return array{restored_database: bool, restored_files: bool, archive: string, config_included: bool}
     */
    public function restore(string $file, string $scope, ?callable $onProgress = null): array
    {
        $path = $this->resolveLocalPath($file);
        $type = $this->backupType($path);
        $scope = strtolower(trim($scope));

        $doDatabase = in_array($scope, ['database', 'full'], true) && in_array($type, ['database', 'full'], true);
        $doFiles = in_array($scope, ['files', 'full'], true) && in_array($type, ['full', 'files'], true);

        if (! $doDatabase && ! $doFiles) {
            throw new ValidationError(['target' => ['Для этого архива недоступен выбранный режим восстановления.']]);
        }

        $report = static function (string $stage, int $percent, string $state, string $detail = '') use ($onProgress): void {
            if ($onProgress !== null) {
                $onProgress($stage, $percent, $state, $detail);
            }
        };

        $report('verify', 0, 'running', 'Проверка целостности архива');
        $verified = $this->verifyCopy($path);
        if (! $verified['ok']) {
            $failed = [];
            foreach ($verified['checks'] as $check) {
                if (! $check['ok']) {
                    $failed[] = $check['name'].': '.$check['detail'];
                }
            }

            $report('verify', 100, 'failed', implode('; ', $failed));
            throw new ValidationError(['file' => ['Архив не прошёл проверку перед восстановлением: '.implode('; ', $failed)]]);
        }
        $report('verify', 100, 'done', 'Архив проверен');

        $configIncluded = false;
        if ($doDatabase) {
            $report('database', 0, 'running', 'Накат дампа базы данных');
            $configIncluded = $this->restoreDatabase($path);
            $report('database', 100, 'done', 'База данных восстановлена');
        }
        if ($doFiles) {
            $report('files', 0, 'running', 'Восстановление файлов и медиа');
            $this->restoreFiles($path, $report);
            $report('files', 100, 'done', 'Файлы восстановлены');
        }

        return [
            'restored_database' => $doDatabase,
            'restored_files' => $doFiles,
            'archive' => basename($path),
            'config_included' => $configIncluded,
        ];
    }

    /** @return list<string> */
    private function targetsFor(string $type): array
    {
        return match ($type) {
            'database' => ['database'],
            'full' => ['database', 'files', 'full'],
            'files' => ['files'],
            default => [],
        };
    }

    /**
     * Проверка пригодности копии к восстановлению с учётом её типа.
     *
     * ZIP-архивы (`full_*`, `files_*`) проверяются `BackupVerifier` (ZIP Slip,
     * наличие и непустота дампа, отсутствие .env, лимиты). Для `full_*` также
     * требуется `manifest.json` либо подтверждённая структура (database.sql +
     * storage_public) — иначе архив не считается полноценной копией. Сырые
     * SQL-дампы (`db_*`) — проверкой структуры через `dumpLooksValid`.
     *
     * @return array{ok: bool, checks: list<array{name:string,ok:bool,detail:string}>}
     */
    private function verifyCopy(string $path): array
    {
        $current = $this->preparePlainFile($path);
        $cleanup = $current !== $path ? [$current] : [];
        $type = $this->backupType($path);

        try {
            $head = (string) file_get_contents($current, false, null, 0, 4);
            if ($head === "PK\x03\x04" || $head === "PK\x05\x06") {
                // Тип передаётся явно: files_* не обязан содержать SQL, а full_*
                // обязан содержать database.sql. Проверка всегда предшествует
                // любой записи (включая расшифровку).
                $checks = $this->verifier->verify($current, $type)['checks'];

                if ($type === 'full' || $type === 'files') {
                    $checks = array_merge($checks, $this->verifyManifest($current, $type));
                }

                $ok = true;
                foreach ($checks as $c) {
                    if (! $c['ok']) {
                        $ok = false;
                    }
                }

                return ['ok' => $ok, 'checks' => $checks];
            }

            $size = (int) filesize($current);
            $looksLikeDump = YandexDiskBackupService::dumpLooksValid($current);
            // Обычный текстовый файл под именем .zip не является архивом и не
            // должен получать «проверено»: тип копии обязан совпадать с содержимым.
            $valid = $looksLikeDump && $type !== 'files' && $type !== 'unknown';

            return [
                'ok' => $valid,
                'checks' => [
                    ['name' => 'file_exists', 'ok' => true, 'detail' => $current],
                    ['name' => 'non_empty', 'ok' => $size > 0, 'detail' => (string) $size.' bytes'],
                    ['name' => 'sql_structure', 'ok' => $valid, 'detail' => $valid ? 'CREATE TABLE найден' : 'нет структуры таблиц'],
                ],
            ];
        } finally {
            foreach ($cleanup as $tmp) {
                if (is_file($tmp)) {
                    @unlink($tmp);
                }
            }
        }
    }

    private function manifestRaw(string $zipPath): ?string
    {
        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) {
            return null;
        }
        $raw = $zip->getFromName(BackupManifest::FILE);
        $zip->close();

        return is_string($raw) ? $raw : null;
    }

    /**
     * Проверка манифеста новой копии: состав, версия формата и совместимость
     * с установленной версией. Легас-архивы без манифеста остаются рабочими —
     * их состав подтверждается структурой архива. `env.txt` НИКОГДА не читается
     * и не попадает ни в проверки, ни в ответ API.
     *
     * @return list<array{name:string,ok:bool,detail:string}>
     */
    private function verifyManifest(string $zipPath, string $type): array
    {
        $parsed = BackupManifest::fromJson($this->manifestRaw($zipPath));
        if ($parsed === null) {
            return [['name' => 'manifest_json', 'ok' => true, 'detail' => 'легас-архив без манифеста']];
        }

        $data = $parsed['data'];
        $checks = [['name' => 'manifest_json', 'ok' => true, 'detail' => 'манифест найден']];
        $checks[] = [
            'name' => 'manifest_type',
            'ok' => ($data['type'] ?? '') === $type,
            'detail' => 'тип в манифесте: ' . (string) ($data['type'] ?? 'неизвестен'),
        ];

        $version = (int) ($data['format_version'] ?? 0);
        $checks[] = [
            'name' => 'manifest_version',
            'ok' => $version > 0 && $version <= BackupManifest::FORMAT_VERSION,
            'detail' => 'формат манифеста: ' . $version,
        ];

        $schemaVersion = (int) ($data['schema_version'] ?? 0);
        $currentSchema = (int) config('nabilet.schema_version', 0);
        $checks[] = [
            'name' => 'schema_compatible',
            'ok' => $schemaVersion <= $currentSchema,
            'detail' => 'схема копии: ' . $schemaVersion . ', установки: ' . $currentSchema,
        ];

        $archiveVersion = (string) ($data['app_version'] ?? '');
        $currentVersion = (string) config('nabilet.version', '0.0.0');
        $compatible = $archiveVersion === '' || version_compare($archiveVersion, $currentVersion, '<=');
        $checks[] = [
            'name' => 'app_version_compatible',
            'ok' => $compatible,
            'detail' => 'версия копии: ' . ($archiveVersion !== '' ? $archiveVersion : 'не указана'),
        ];

        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) {
            $checks[] = ['name' => 'manifest_checksums', 'ok' => false, 'detail' => 'не удалось открыть архив'];

            return $checks;
        }

        $checksums = is_array($data['checksums'] ?? null) ? $data['checksums'] : [];
        $problems = [];
        if (isset($checksums['database.sql'])) {
            $sql = $zip->getFromName('database.sql');
            $actual = is_string($sql) ? Sha256Hex::of($sql) : null;
            if ($actual === null || ! hash_equals((string) $checksums['database.sql'], $actual)) {
                $problems[] = 'database.sql';
            }
        }
        if (isset($checksums['storage_public']) && is_array($checksums['storage_public'])) {
            $files = 0;
            $bytes = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (! str_starts_with($name, 'storage_public/') || str_ends_with($name, '/')) {
                    continue;
                }
                $stat = $zip->statIndex($i);
                $files++;
                $bytes += (int) ($stat['size'] ?? 0);
            }
            if ($files !== (int) ($checksums['storage_public']['files'] ?? -1)
                || $bytes !== (int) ($checksums['storage_public']['bytes'] ?? -1)) {
                $problems[] = 'storage_public';
            }
        }
        $zip->close();

        $checks[] = [
            'name' => 'manifest_checksums',
            'ok' => $problems === [],
            'detail' => $problems === []
                ? ($checksums === [] ? 'контрольных сумм нет' : 'суммы совпадают')
                : 'расхождение: ' . implode(', ', $problems),
        ];

        return $checks;
    }

    private function backupType(string $path): string
    {
        $name = basename($path);
        $orig = $name;
        if (str_ends_with($orig, '.enc')) {
            $orig = substr($orig, 0, -4);
        }

        // Импортированные файлы (`import_*`) не несут префикс типа в имени —
        // определяем по содержимому: манифест или наличие database.sql.
        if (str_starts_with($orig, 'import_')) {
            return $this->typeFromContents($path);
        }

        if (str_starts_with($orig, 'db_')) {
            return 'database';
        }
        if (str_starts_with($orig, 'full_')) {
            return 'full';
        }
        if (str_starts_with($orig, 'files_')) {
            return 'files';
        }

        return $this->typeFromContents($path);
    }

    /** Определение типа по содержимому архива/дампу. */
    private function typeFromContents(string $path): string
    {
        $current = $this->preparePlainFile($path);
        $cleanup = $current !== $path ? [$current] : [];

        try {
            $head = (string) file_get_contents($current, false, null, 0, 4);
            if ($head !== "PK\x03\x04") {
                // Сырой (: если есть структура — считаем БД.
                return YandexDiskBackupService::dumpLooksValid($current) ? 'database' : 'unknown';
            }

            $zip = new \ZipArchive();
            if ($zip->open($current) !== true) {
                return 'unknown';
            }
            $hasSql = $zip->locateName('database.sql') !== false;
            $hasFiles = false;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (str_starts_with($name, 'storage_public/')) {
                    $hasFiles = true;
                    break;
                }
            }
            $zip->close();

            if ($hasSql && $hasFiles) {
                return 'full';
            }
            if ($hasSql) {
                return 'database';
            }
            if ($hasFiles) {
                return 'files';
            }

            return 'unknown';
        } finally {
            foreach ($cleanup as $tmp) {
                if (is_file($tmp)) {
                    @unlink($tmp);
                }
            }
        }
    }

    /**
     * Команда наката дампа.
     *
     * `--connect-timeout` и `lock_wait_timeout` — предохранители от «вечного»
     * восстановления. Дамп содержит DDL, а DDL ждёт metadata lock, удерживаемый
     * другой сессией; `lock_wait_timeout` по умолчанию равен году, поэтому такая
     * сессия висела бы молча (именно так CI-прогон PHPUnit провёл шесть часов,
     * пока внешний `mysql` ждал блокировку открытой тестовой транзакции).
     * Пять минут — потолок, после которого восстановление честно падает с
     * ошибкой и оставляет установку в режиме обслуживания, а не в подвешенном
     * состоянии. Пароль, как и в дампе, передаётся файлом, а не аргументом.
     */
    public static function buildRestoreCommand(string $credentialsFile, string $database, string $sqlPath): string
    {
        return sprintf(
            'mysql --defaults-extra-file=%s --connect-timeout=10 --init-command=%s %s < %s',
            escapeshellarg($credentialsFile),
            escapeshellarg('SET SESSION lock_wait_timeout=300, innodb_lock_wait_timeout=300'),
            escapeshellarg($database),
            escapeshellarg($sqlPath),
        );
    }

    /**
     * Накатить дамп БД. Возвращает true, если в архиве был конфиг.
     */
    private function restoreDatabase(string $path): bool
    {
        $source = $this->resolveSqlSource($path);
        $configIncluded = $source['config_included'];

        $connection = (array) config('database.connections.mysql');
        $dbName = (string) ($connection['database'] ?? '');
        $dbUser = (string) ($connection['username'] ?? '');
        $dbHost = (string) ($connection['host'] ?? '127.0.0.1');
        $dbPort = (int) ($connection['port'] ?? 3306);
        $dbPassword = (string) ($connection['password'] ?? '');

        if ($dbName === '') {
            throw new \RuntimeException('Database name is not configured; cannot restore.');
        }

        $credentialsFile = $this->writeCredentialsFile($dbHost, $dbPort, $dbUser, $dbPassword);

        try {
            $command = self::buildRestoreCommand($credentialsFile, $dbName, $source['path']);
            exec($command, $output, $exitCode);
        } finally {
            if (is_file($credentialsFile)) {
                @unlink($credentialsFile);
            }
        }

        foreach ($source['cleanup'] as $tmp) {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }

        if ($exitCode !== 0) {
            throw new \RuntimeException("MySQL restore failed (exit {$exitCode})");
        }

        return $configIncluded;
    }

    /**
     * Вернуть путь к «-файлу: простая копия, расшифрованная копия или
     * database.sql, извлечённый из архива.
     *
     * @return array{path: string, cleanup: list<string>, config_included: bool}
     */
    private function resolveSqlSource(string $path): array
    {
        $cleanup = [];
        $current = $this->preparePlainFile($path);
        if ($current !== $path) {
            $cleanup[] = $current;
        }

        $head = (string) file_get_contents($current, false, null, 0, 4);
        if ($head === "PK\x03\x04") {
            $zip = new \ZipArchive();
            if ($zip->open($current) !== true) {
                throw new \RuntimeException('Не удалось открыть архив при восстановлении БД.');
            }
            $sql = $zip->getFromName('database.sql');
            $hasConfig = $zip->locateName('env.txt') !== false;
            $zip->close();

            if ($sql === false) {
                throw new \RuntimeException('В архиве нет database.sql — накат БД невозможен.');
            }

            $tmp = tempnam(sys_get_temp_dir(), 'nabilet-restore-sql-');
            if (file_put_contents($tmp, $sql) === false) {
                throw new \RuntimeException('Не удалось сохранить временный дамп БД.');
            }
            $cleanup[] = $tmp;

            return ['path' => $tmp, 'cleanup' => $cleanup, 'config_included' => $hasConfig];
        }

        return ['path' => $current, 'cleanup' => $cleanup, 'config_included' => false];
    }

    /**
     * Восстановить файлы storage/public из архива.
     *
     * @param  (callable(string, int, string, string): void)|null  $onProgress
     */
    private function restoreFiles(string $path, ?callable $onProgress = null): void
    {
        $current = $this->preparePlainFile($path);
        $stage = sys_get_temp_dir() . '/nabilet-restore-files-' . bin2hex(random_bytes(6));

        try {
            if (! mkdir($stage, 0775, true) && ! is_dir($stage)) {
                throw new \RuntimeException('Не удалось создать временный каталог восстановления.');
            }

            $zip = new \ZipArchive();
            if ($zip->open($current) !== true) {
                throw new \RuntimeException('Не удалось открыть архив при восстановлении файлов.');
            }

            $extracted = 0;
            $total = 0;
            $prefix = 'storage_public/';
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (str_starts_with($name, $prefix) && ! str_ends_with($name, '/')) {
                    $total++;
                }
            }
            $total = max(1, $total);

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (! str_starts_with($name, $prefix)) {
                    continue;
                }
                $relative = substr($name, strlen($prefix));
                if ($relative === '' || str_starts_with($relative, '/') || str_contains($relative, '..')) {
                    $zip->close();
                    throw new \RuntimeException('Недопустимый путь внутри архива: '.$name);
                }

                $target = $stage . '/' . $relative;
                if (str_ends_with($name, '/')) {
                    if (! is_dir($target) && ! mkdir($target, 0775, true) && ! is_dir($target)) {
                        $zip->close();
                        throw new \RuntimeException('Не удалось создать каталог: '.$target);
                    }
                    continue;
                }

                $dir = dirname($target);
                if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
                    $zip->close();
                    throw new \RuntimeException('Не удалось создать каталог: '.$dir);
                }

                $data = $zip->getFromIndex($i);
                if ($data === false || file_put_contents($target, $data) === false) {
                    $zip->close();
                    throw new \RuntimeException('Не удалось восстановить файл: '.$relative);
                }
                // A ZIP keeps a CRC per entry but PHP does not verify it on
                // read, so a corrupted byte inside the payload would be written
                // as if it were the backup. Compare it before replacing media.
                $stat = $zip->statIndex($i);
                $expectedCrc = (int) ($stat['crc'] ?? 0);
                if ($expectedCrc !== 0 && (int) sprintf('%u', crc32((string) $data)) !== $expectedCrc) {
                    $zip->close();
                    throw new \RuntimeException('Контрольная сумма файла не совпала: '.$relative);
                }
                $extracted++;
                if ($onProgress !== null) {
                    $onProgress('files', (int) ($extracted / $total * 100), 'running', $relative);
                }
            }
            $zip->close();

            // Заменить содержимое storage/app/public на восстановленное.
            $dest = storage_path('app/public');
            $this->replaceDirectoryContents($stage, $dest);
        } finally {
            $this->deleteDirectory($stage);
            if ($current !== $path) {
                @unlink($current);
            }
        }
    }

    /**
     * Расшифровать .enc во временный файл (если нужно). Возвращает путь к
     * файлу, который можно читать как ZIP или SQL.
     */
    private function preparePlainFile(string $path): string
    {
        if (! str_ends_with($path, '.enc')) {
            return $path;
        }

        $key = (string) config('nabilet.backup.encryption_key', '');
        if ($key === '') {
            throw new \RuntimeException('Ключ шифрования не задан — нельзя расшифровать .enc.');
        }

        $encryptor = new BackupEncryptor($key);
        if (! $encryptor->verifyIntegrity($path)) {
            throw new \RuntimeException('Нарушена целостность зашифрованного архива.');
        }

        $tmp = tempnam(sys_get_temp_dir(), 'nabilet-restore-');
        if ($tmp === false) {
            throw new \RuntimeException('Не удалось создать временный файл для расшифровки.');
        }

        $encryptor->decryptToFile($path, $tmp);

        return $tmp;
    }

    private function writeCredentialsFile(string $host, int $port, string $user, string $password): string
    {
        $path = tempnam(sys_get_temp_dir(), 'nabilet_mysql_');
        if ($path === false) {
            throw new \RuntimeException('Cannot create a temporary credentials file for mysql restore');
        }

        file_put_contents($path, YandexDiskBackupService::credentialsFileContents($host, $port, $user, $password));
        @chmod($path, 0600);

        return $path;
    }

    /**
     * Заменить содержимое $dest содержимым $source (без удаления самого $dest).
     */
    private function replaceDirectoryContents(string $source, string $dest): void
    {
        if (! is_dir($dest) && ! mkdir($dest, 0775, true) && ! is_dir($dest)) {
            throw new \RuntimeException('Не удалось создать каталог: '.$dest);
        }

        // Очистить текущее содержимое.
        foreach (scandir($dest) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dest . '/' . $entry;
            is_dir($path) ? $this->deleteDirectory($path) : @unlink($path);
        }

        // Скопировать восстановленное.
        foreach (scandir($source) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $src = $source . '/' . $entry;
            $dst = $dest . '/' . $entry;
            if (is_dir($src)) {
                $this->copyDirectory($src, $dst);
            } else {
                copy($src, $dst);
            }
        }
    }

    private function copyDirectory(string $source, string $dest): void
    {
        if (! is_dir($dest) && ! mkdir($dest, 0775, true) && ! is_dir($dest)) {
            throw new \RuntimeException('Не удалось создать каталог: '.$dest);
        }
        foreach (scandir($source) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $src = $source . '/' . $entry;
            $dst = $dest . '/' . $entry;
            if (is_dir($src)) {
                $this->copyDirectory($src, $dst);
            } else {
                copy($src, $dst);
            }
        }
    }

    private function deleteDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $entry) {
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->deleteDirectory($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
