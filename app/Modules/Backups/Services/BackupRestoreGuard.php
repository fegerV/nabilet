<?php

declare(strict_types=1);

namespace Nabilet\Modules\Backups\Services;

use Nabilet\Modules\Updater\Services\UpdateStorage;

/**
 * Предполётная проверка, взаимное исключение, журнал и страховочная копия
 * восстановления.
 *
 * Всё состояние лежит в `storage/framework/backups` (вне заменяемой базы и
 * каталогов приложения), поэтому журнал переживает и накат дампа, и перезапуск
 * воркера. Взаимное исключение с обновлением использует тот же глобальный
 * flock, что и UpdateOrchestrator: обновление и восстановление не могут
 * менять данные одновременно, а двойной клик не создаёт вторую операцию.
 */
final class BackupRestoreGuard
{
    public const JOURNAL = 'framework/backups/restore-journal.json';

    private const MIN_FREE_BYTES = 128 * 1024 * 1024;

    public function __construct(private readonly UpdateStorage $updates)
    {
    }

    /**
     * Проверка возможностей хостинга ДО первой записи. Ничего не меняет.
     *
     * @return array{ok:bool, checks:list<array{name:string,ok:bool,detail:string}>}
     */
    public function preflight(bool $needsDatabase): array
    {
        $checks = [];
        $check = static function (string $name, bool $ok, string $detail) use (&$checks): void {
            $checks[] = ['name' => $name, 'ok' => $ok, 'detail' => $detail];
        };

        $check('php_cli', PHP_BINARY !== '' && function_exists('exec'), 'PHP CLI: ' . PHP_BINARY);
        $check('zip_extension', extension_loaded('zip'), extension_loaded('zip') ? 'ZipArchive доступен' : 'ZipArchive отсутствует');
        $check('shell', function_exists('exec') && function_exists('shell_exec'), function_exists('exec') ? 'exec доступен' : 'exec запрещён');

        if ($needsDatabase) {
            $mysql = $this->which('mysql');
            $check('mysql_cli', $mysql !== '', $mysql !== '' ? 'mysql CLI найден' : 'mysql CLI не найден');
            $dump = $this->which('mysqldump');
            $check('mysqldump_cli', $dump !== '', $dump !== '' ? 'mysqldump найден' : 'mysqldump не найден');

            if ($mysql !== '') {
                $credentials = $this->writeCredentialsFile();
                try {
                    $command = sprintf(
                        'mysql --defaults-extra-file=%s -e %s',
                        escapeshellarg($credentials),
                        escapeshellarg('SELECT 1'),
                    );
                    exec($command . (PHP_OS_FAMILY === 'Windows' ? ' 2>nul' : ' 2>/dev/null'), $output, $exitCode);
                    $check('db_access', $exitCode === 0, $exitCode === 0 ? 'подключение к БД подтверждено' : 'нет доступа к БД');
                } finally {
                    @unlink($credentials);
                }
            }
        }

        $free = @disk_free_space(storage_path());
        $check('disk_space', $free === false || $free >= self::MIN_FREE_BYTES,
            $free === false ? 'свободное место неизвестно' : (string) $free . ' bytes');

        $ok = true;
        foreach ($checks as $c) {
            if (! $c['ok']) {
                $ok = false;
            }
        }

        return ['ok' => $ok, 'checks' => $checks];
    }

    /**
     * Выполнить callback под общим локом с обновлениями. `null` — блокировка
     * занята (идёт обновление или другое восстановление): операцию НЕ начинаем.
     *
     * @template T
     * @param  callable(): T  $callback
     * @return T|null
     */
    public function runExclusive(callable $callback): mixed
    {
        return $this->updates->withGlobalLock($callback);
    }

    /** @return array<string, mixed>|null */
    public function readJournal(): ?array
    {
        $path = storage_path(self::JOURNAL);
        if (! is_file($path)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($path), true);

        return is_array($data) ? $data : null;
    }

    /** @param array<string, mixed> $journal */
    public function writeJournal(array $journal): void
    {
        $path = storage_path(self::JOURNAL);
        $dir = dirname($path);
        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new \RuntimeException('Не удалось создать каталог журнала восстановления.');
        }
        $tmp = $path . '.tmp';
        if (file_put_contents($tmp, json_encode($journal, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX) === false
            || ! rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException('Не удалось записать журнал восстановления.');
        }
    }

    /** @param array<string, mixed> $extra */
    public function beginJournal(string $runId, string $file, string $target, array $extra = []): array
    {
        $journal = [
            'run_id' => $runId,
            'file' => $file,
            'target' => $target,
            'state' => 'running',
            'stages' => [],
            'safety' => null,
            'started_at' => now()->toIso8601String(),
        ] + $extra;
        $this->writeJournal($journal);

        return $journal;
    }

    public function markStage(string $name, string $state, string $detail = ''): void
    {
        $journal = $this->readJournal() ?? [];
        $stages = is_array($journal['stages'] ?? null) ? $journal['stages'] : [];
        $stages[$name] = ['state' => $state, 'detail' => mb_substr($detail, 0, 500), 'at' => now()->toIso8601String()];
        $journal['stages'] = $stages;
        $this->writeJournal($journal);
    }

    /** @param array<string, mixed>|null $safety */
    public function finishJournal(bool $ok, ?array $safety = null, string $error = ''): void
    {
        $journal = $this->readJournal() ?? [];
        $journal['state'] = $ok ? 'done' : 'failed';
        if ($safety !== null) {
            $journal['safety'] = $safety;
        }
        if ($error !== '') {
            $journal['error'] = mb_substr($error, 0, 500);
        }
        $journal['finished_at'] = now()->toIso8601String();
        $this->writeJournal($journal);
    }

    /**
     * Проверенная страховочная копия БД перед первой записью. Файл остаётся
     * на диске и после восстановления — это точка ручного отката.
     *
     * @return array{path:string,name:string,sha256:string,bytes:int}
     */
    public function createSafetyDump(string $runId): array
    {
        $name = 'safety_' . $runId . '_db.sql';
        $path = storage_path('app/backups/' . $name);
        $credentials = $this->writeCredentialsFile();
        $connection = (array) config('database.connections.mysql');
        $database = (string) ($connection['database'] ?? '');

        try {
            $command = YandexDiskBackupService::buildDumpCommand($credentials, $database, $path);
            exec($command, $output, $exitCode);
            if ($exitCode !== 0 || ! YandexDiskBackupService::dumpLooksValid($path)) {
                @unlink($path);
                throw new \RuntimeException('Не удалось создать проверенную страховочную копию базы.');
            }

            return [
                'path' => $path,
                'name' => $name,
                'sha256' => (string) hash_file('sha256', $path),
                'bytes' => (int) filesize($path),
            ];
        } finally {
            @unlink($credentials);
        }
    }

    /**
     * Откат БД из страховочной копии, если сбой произошёл между накатом дампа
     * и заменой файлов (или во время неё).
     */
    public function rollbackDatabase(string $path): bool
    {
        if (! YandexDiskBackupService::dumpLooksValid($path)) {
            return false;
        }
        $credentials = $this->writeCredentialsFile();
        $connection = (array) config('database.connections.mysql');
        $database = (string) ($connection['database'] ?? '');

        try {
            $command = sprintf(
                'mysql --defaults-extra-file=%s %s < %s',
                escapeshellarg($credentials),
                escapeshellarg($database),
                escapeshellarg($path),
            );
            exec($command, $output, $exitCode);

            return $exitCode === 0;
        } finally {
            @unlink($credentials);
        }
    }

    /** Кросс-платформенная проверка наличия исполняемого файла. */
    private function which(string $binary): string
    {
        $redirect = PHP_OS_FAMILY === 'Windows' ? '2>nul' : '2>/dev/null';
        $command = PHP_OS_FAMILY === 'Windows'
            ? 'where ' . escapeshellarg($binary) . ' ' . $redirect
            : 'command -v ' . escapeshellarg($binary) . ' ' . $redirect;

        return trim((string) @shell_exec($command));
    }

    private function writeCredentialsFile(): string
    {
        $connection = (array) config('database.connections.mysql');
        $path = tempnam(sys_get_temp_dir(), 'nabilet_mysql_');
        if ($path === false) {
            throw new \RuntimeException('Не удалось создать файл креденшелов для mysql.');
        }
        file_put_contents($path, YandexDiskBackupService::credentialsFileContents(
            (string) ($connection['host'] ?? '127.0.0.1'),
            (int) ($connection['port'] ?? 3306),
            (string) ($connection['username'] ?? ''),
            (string) ($connection['password'] ?? ''),
        ));
        @chmod($path, 0600);

        return $path;
    }
}
