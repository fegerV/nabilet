<?php

declare(strict_types=1);

namespace Nabilet\Modules\Updater\Services;

use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Support\Facades\Artisan;
use Nabilet\Core\Errors\AppError;

/**
 * Подмена кода и откат.
 *
 * Каждый шаг пишется в долговечный журнал ДО выполнения и подтверждается
 * отдельной записью ПОСЛЕ. Откат восстанавливает только подтверждённые шаги и
 * никогда не удаляет файл, если нет доказательства, что его создало обновление.
 * Это главное отличие от прежней реализации, где отсутствие backup-файла
 * означало «удалить текущий файл» — то есть могло уничтожить оригинал.
 *
 * Все замены каталогов — `rename()` в пределах одного тома. Корневые файлы
 * копируются: оригиналы нужны для отката. `$root` — test seam.
 */
final class UpdateApplier
{
    private const CODE_DIRS = [
        'app', 'bootstrap', 'config', 'database', 'lang',
        'resources', 'routes', 'dist', 'vendor', 'public', 'scripts',
    ];

    private const ROOT_FILES = [
        'artisan', 'composer.json', 'composer.lock', '.env.example', 'CHANGELOG.md', 'release.json',
    ];

    private const PUBLIC_FILES = ['index.php', 'robots.txt', 'favicon.svg', 'installer-tailwind.js', 'maintenance.php', 'emergency-restore.php'];

    public function __construct(
        private readonly UpdateStorage $storage,
        private readonly UpdateJournal $journal,
    ) {
    }

    public function apply(int $updateId, ?string $root = null): void
    {
        $base = rtrim($root ?? base_path(), '/\\');
        $staging = $this->storage->staging($updateId);
        $backup = $this->storage->backup($updateId);
        $this->ensureDir($backup);

        if ($this->journal->entries($updateId) === []) {
            $this->journal->begin($updateId, [
                'from_version' => (string) config('nabilet.version', '0.0.0'),
                'to_version' => '',
            ]);
        }

        // Секрет режима обслуживания — тот же, что выдан браузеру при старте
        // обновления. Иначе администратор получал 503 на странице статуса и не
        // видел прогресс до самого конца подмены.
        $this->maintenanceOn($this->storage->readMaintenanceSecret($updateId));

        try {
            foreach (self::CODE_DIRS as $dir) {
                $this->swapDirectory($updateId, $dir, $base . '/' . $dir, $backup . '/' . $dir, $staging . '/' . $dir);
            }

            foreach (self::ROOT_FILES as $file) {
                $this->swapFile($updateId, $file, $base . '/' . $file, $backup . '/' . $file, $staging . '/' . $file);
            }

            $this->ensureDir($base . '/bootstrap/cache');

            foreach (self::PUBLIC_FILES as $file) {
                $this->swapFile(
                    $updateId,
                    'public_html/' . $file,
                    $base . '/public_html/' . $file,
                    $backup . '/public_html/' . $file,
                    $staging . '/public_html/' . $file,
                );
            }

            $this->swapAssets($updateId, $base, $backup, $staging);
        } catch (\Throwable $e) {
            // Подмена началась — оставлять сайт в смешанном состоянии нельзя.
            // Восстанавливаем оригиналы, но режим обслуживания НЕ снимаем:
            // снять его может только проверенный откат в отдельном процессе.
            try {
                $this->rollback($updateId, $base);
            } catch (AppError $recovery) {
                // Неполное восстановление важнее исходной ошибки.
                throw $recovery;
            }

            throw $e;
        }
    }

    /**
     * Откат только действительно изменённых файлов.
     *
     * При наличии журнала используется он. Для легасных обновлений без журнала
     * применяется консервативный фолбэк: восстанавливаем только то, что реально
     * лежит в backup, и НЕ удаляем файлы, чьих оригиналов нет.
     *
     * Если после отката остались неподтверждённые расхождения (нет копии
     * оригинала, хэш восстановленного файла не совпадает с зафиксированным
     * «до»), откат НЕ считается успешным: режим обслуживания остаётся
     * включённым, бросается AppError с кодом UPDATE_RECOVERY_REQUIRED.
     */
    public function rollback(int $updateId, ?string $root = null): void
    {
        $base = rtrim($root ?? base_path(), '/\\');
        $backup = $this->storage->backup($updateId);
        $entries = $this->journal->reversibleEntries($updateId);

        if ($entries === [] && ! is_dir($backup)) {
            throw new AppError('Нет каталога отката для этого обновления.', 'UPDATE_NO_BACKUP', 422);
        }

        $gaps = [];
        if ($entries !== []) {
            foreach ($this->mergeEntries($entries) as $entry) {
                $gap = $this->restoreEntry($updateId, $entry, $base);
                if ($gap !== null) {
                    $gaps[] = $gap;
                }
            }
        } else {
            $gaps = $this->legacyRollback($updateId, $base, $backup);
        }

        if ($gaps !== []) {
            $this->journal->record($updateId, 'rollback', [
                'status' => 'recovery_required',
                'restored_entries' => count($entries),
                'reasons' => array_values(array_unique($gaps)),
            ]);

            throw new AppError(
                'Откат неполный: ' . implode('; ', array_values(array_unique($gaps)))
                . '. Режим обслуживания не снят — требуется ручное восстановление.',
                'UPDATE_RECOVERY_REQUIRED',
                500,
            );
        }

        $this->journal->record($updateId, 'rollback', [
            'status' => 'done',
            'restored_entries' => count($entries),
        ]);
        $this->clearCaches();
        // Режим обслуживания НЕ снимается здесь. `UpdateOrchestrator::rollBack()`
        // сначала проверяет восстановленное приложение в отдельном PHP-процессе.
    }

    /**
     * Одна запись журнала на путь.
     *
     * `swap_dir` и `backup_dir` описывают ОДИН и тот же путь. Раньше откат шёл
     * по всем записям подряд: первая возвращала копию на место, вторая уже не
     * находила её и объявляла откат неполным. Теперь поля сливаются, а порядок —
     * от глубоких путей к корню, затем в обратном порядке журнала.
     *
     * @param  list<array<string, mixed>>  $entries
     * @return list<array<string, mixed>>
     */
    private function mergeEntries(array $entries): array
    {
        $byPath = [];
        foreach ($entries as $entry) {
            $path = (string) ($entry['path'] ?? '');
            if ($path === '' || $path === '.') {
                continue;
            }

            $merged = $byPath[$path] ?? [
                'path' => $path,
                'original_present' => false,
                'checksum_before' => null,
                'backup' => '',
                'seq' => 0,
            ];

            $merged['original_present'] = $merged['original_present'] === true
                || ($entry['original_present'] ?? false) === true;

            $checksum = $entry['checksum_before'] ?? null;
            if (($merged['checksum_before'] === null) && is_string($checksum) && $checksum !== '') {
                $merged['checksum_before'] = $checksum;
            }

            $candidateBackup = (string) ($entry['backup'] ?? '');
            if ($candidateBackup !== '' && ($merged['backup'] === '' || ($entry['status'] ?? '') === 'done')) {
                $merged['backup'] = $candidateBackup;
            }

            $merged['seq'] = max((int) $merged['seq'], (int) ($entry['seq'] ?? 0));
            $byPath[$path] = $merged;
        }

        $list = array_values($byPath);
        usort($list, static function (array $a, array $b): int {
            $depthA = substr_count((string) $a['path'], '/');
            $depthB = substr_count((string) $b['path'], '/');

            return $depthA === $depthB ? (int) $b['seq'] <=> (int) $a['seq'] : $depthB <=> $depthA;
        });

        return $list;
    }

    /**
     * Восстановить одну запись журнала.
     *
     * @param  array<string, mixed>  $entry
     * @return string|null  причина расхождения (gap) или null, если восстановлено
     */
    private function restoreEntry(int $updateId, array $entry, string $base): ?string
    {
        $relative = (string) ($entry['path'] ?? '');
        if ($relative === '') {
            return null;
        }
        $target = $base . '/' . $relative;
        $backupPath = (string) ($entry['backup'] ?? '');
        $hadOriginal = ($entry['original_present'] ?? false) === true;
        $expectedChecksum = isset($entry['checksum_before']) && is_string($entry['checksum_before'])
            ? strtolower($entry['checksum_before'])
            : null;

        if (! $hadOriginal) {
            // Файл/каталог появился в результате обновления — его можно удалить
            // только потому, что журнал это явно подтверждает.
            if (! is_file($target) && ! is_dir($target)) {
                return null;
            }

            return $this->removeIntroducedPath($updateId, $relative, $target);
        }

        $targetExists = is_file($target) || is_dir($target);
        $targetMatches = $targetExists && $expectedChecksum !== null
            && $this->matches($target, $expectedChecksum);
        $backupExists = $backupPath !== '' && (is_file($backupPath) || is_dir($backupPath));

        if (! $backupExists) {
            // Копии нет, но целевой путь уже совпадает с хэшем «до»: операция
            // восстановлена (повторный откат после сбоя). Удалять НЕЛЬЗЯ
            // и объявлять расхождение тоже незачем.
            if ($targetMatches) {
                return null;
            }

            return $this->gap($updateId, $relative, 'backup_missing', 'нет резервной копии, текущий путь не совпадает с хэшем «до»');
        }

        if ($expectedChecksum === null) {
            // Журнал старого формата без хэша «до»: проверить копию нечем.
            // Восстанавливаем, как раньше, но фиксируем предупреждение: это
            // видно в отчёте и не блокирует аварийный откат старых установок.
            $this->journal->record($updateId, 'rollback_warning', [
                'status' => 'warning',
                'path' => $relative,
                'reason' => 'checksum_unknown',
                'detail' => 'в журнале нет хэша «до»; копия восстановлена без сверки',
            ]);
        } else {
            // Целостность резервной копии проверяется ДО удаления текущего
            // пути: иначе повреждённый backup уничтожил бы рабочую версию.
            $backupChecksum = $this->checksum($backupPath);
            if ($backupChecksum === null || ! hash_equals($expectedChecksum, $backupChecksum)) {
                return $this->gap($updateId, $relative, 'backup_corrupt', 'резервная копия не совпадает с хэшем «до», текущий путь не тронут');
            }
        }

        if ($targetMatches) {
            // Уже восстановлено ранее — повтор безопасен.
            return null;
        }

        $error = $this->replaceWithBackup($relative, $target, $backupPath);
        if ($error !== null) {
            return $this->gap($updateId, $relative, 'restore_failed', $error);
        }

        if ($expectedChecksum !== null && ! $this->matches($target, $expectedChecksum)) {
            return $this->gap($updateId, $relative, 'checksum_mismatch', 'восстановленный путь не совпадает с хэшем «до»');
        }

        return null;
    }

    /** Удалить путь, которого до обновления не было. */
    private function removeIntroducedPath(int $updateId, string $relative, string $target): ?string
    {
        try {
            if (is_dir($target)) {
                $this->storage->deleteTree($target);
            } elseif (is_file($target) && ! @unlink($target)) {
                return $this->gap($updateId, $relative, 'delete_failed', 'unlink вернул false');
            }
        } catch (\Throwable $e) {
            return $this->gap($updateId, $relative, 'delete_failed', $e->getMessage());
        }

        if (is_dir($target) || is_file($target)) {
            return $this->gap($updateId, $relative, 'delete_failed', 'путь остался на диске');
        }

        return null;
    }

    /**
     * Вернуть копию на место без окна, когда целевого пути нет.
     *
     * Каталог сначала откладывается в сторону, затем копия занимает его место;
     * при неудаче целевой путь возвращается. Файл копируется во временный путь,
     * проверяется и подменяется атомарным `rename()`.
     */
    private function replaceWithBackup(string $relative, string $target, string $backupPath): ?string
    {
        $this->ensureDir(dirname($target));

        if (is_dir($backupPath)) {
            $trash = $target . '.rollback-old-' . getmypid() . '-' . bin2hex(random_bytes(3));
            $moved = false;
            if (is_dir($target) || is_file($target)) {
                if (! @rename($target, $trash)) {
                    return 'не удалось отложить текущий каталог ' . $relative;
                }
                $moved = true;
            }
            if (! @rename($backupPath, $target)) {
                if ($moved) {
                    @rename($trash, $target);
                }

                return 'не удалось вернуть каталог ' . $relative;
            }
            if ($moved) {
                try {
                    if (is_dir($trash)) {
                        $this->storage->deleteTree($trash);
                    } elseif (is_file($trash)) {
                        @unlink($trash);
                    }
                } catch (\Throwable) {
                    // Мусор рядом с восстановленным каталогом не влияет на код.
                }
            }

            return null;
        }

        if (is_dir($target)) {
            try {
                $this->storage->deleteTree($target);
            } catch (\Throwable $e) {
                return 'не удалось удалить каталог на месте файла ' . $relative . ': ' . $e->getMessage();
            }
        }

        $tmp = $target . '.rollback-tmp-' . getmypid();
        if (! @copy($backupPath, $tmp)) {
            @unlink($tmp);

            return 'не удалось скопировать ' . $relative;
        }
        if (is_file($target) && ! @unlink($target)) {
            @unlink($tmp);

            return 'не удалось заменить файл ' . $relative;
        }
        if (! @rename($tmp, $target)) {
            @unlink($tmp);

            return 'не удалось установить файл ' . $relative;
        }

        return null;
    }

    /** Хэш файла или каталога, null если пути нет. */
    private function checksum(string $path): ?string
    {
        if (is_file($path)) {
            return strtolower((string) hash_file('sha256', $path));
        }
        if (is_dir($path)) {
            return strtolower($this->dirChecksum($path));
        }

        return null;
    }

    private function matches(string $path, string $expected): bool
    {
        $actual = $this->checksum($path);

        return $actual !== null && hash_equals($expected, $actual);
    }

    /** Записать расхождение и вернуть метку для итогового сообщения. */
    private function gap(int $updateId, string $relative, string $reason, string $detail): string
    {
        $this->journal->record($updateId, 'rollback_gap', [
            'status' => 'warning',
            'path' => $relative,
            'reason' => $reason,
            'detail' => mb_substr($detail, 0, 500),
        ]);

        return $reason . ': ' . $relative;
    }

    /**
     * Консервативный откат без журнала: только реально сохранённые оригиналы.
     *
     * @return list<string> расхождения (пусто — всё восстановлено)
     */
    private function legacyRollback(int $updateId, string $base, string $backup): array
    {
        $gaps = [];
        foreach (array_reverse(self::CODE_DIRS) as $dir) {
            $source = $backup . '/' . $dir;
            $target = $base . '/' . $dir;
            if (! is_dir($source)) {
                continue;
            }
            try {
                if (is_dir($target)) {
                    $this->storage->deleteTree($target);
                } elseif (is_file($target) && ! @unlink($target)) {
                    $gaps[] = $this->gap($updateId, $dir, 'delete_failed', 'unlink вернул false');
                    continue;
                }
            } catch (\Throwable $e) {
                $gaps[] = $this->gap($updateId, $dir, 'delete_failed', $e->getMessage());
                continue;
            }
            if (! @rename($source, $target)) {
                $gaps[] = $this->gap($updateId, $dir, 'restore_failed', 'rename вернул false');
            }
        }

        foreach ([...self::ROOT_FILES, ...array_map(static fn (string $f): string => 'public_html/' . $f, self::PUBLIC_FILES)] as $relative) {
            $source = $backup . '/' . $relative;
            $target = $base . '/' . $relative;
            if (is_file($source)) {
                $this->ensureDir(dirname($target));
                if (! @copy($source, $target)) {
                    $gaps[] = $this->gap($updateId, $relative, 'restore_failed', 'copy вернул false');
                }
            }
            // Раньше здесь был `elseif (is_file($target)) unlink($target)` —
            // именно он удалял оригиналы, если backup ещё не был создан.
        }

        $assetsSource = $backup . '/public_html/assets';
        $assetsTarget = $base . '/public_html/assets';
        if (is_dir($assetsSource)) {
            try {
                if (is_dir($assetsTarget)) {
                    $this->storage->deleteTree($assetsTarget);
                }
            } catch (\Throwable $e) {
                $gaps[] = $this->gap($updateId, 'public_html/assets', 'delete_failed', $e->getMessage());

                return $gaps;
            }
            if (! @rename($assetsSource, $assetsTarget)) {
                $gaps[] = $this->gap($updateId, 'public_html/assets', 'restore_failed', 'rename вернул false');
            }
        }

        return $gaps;
    }

    public function maintenanceOn(?string $secret = null): void
    {
        $secret = $secret !== null && $secret !== '' ? $secret : bin2hex(random_bytes(32));
        $this->maintenance()->activate([
            'secret' => $secret,
            'time' => time(),
            'message' => 'Обновление системы. Пожалуйста, подождите.',
            'retry' => 30,
        ]);
    }

    public function maintenanceOff(): void
    {
        $this->maintenance()->deactivate();
    }

    public function clearCaches(): void
    {
        foreach (['cache:clear', 'config:clear', 'route:clear', 'view:clear'] as $command) {
            Artisan::call($command);
        }
    }

    private function maintenance(): MaintenanceMode
    {
        /** @var MaintenanceMode $maintenance */
        $maintenance = app(MaintenanceMode::class);

        return $maintenance;
    }

    private function swapDirectory(int $updateId, string $relative, string $target, string $backup, string $staged): void
    {
        if (! is_dir($staged)) {
            return;
        }
        $hadOriginal = is_dir($target);
        $this->journal->record($updateId, 'backup_dir', [
            'status' => 'pending',
            'path' => $relative,
            'source' => $target,
            'backup' => $backup,
            'original_present' => $hadOriginal,
            'checksum_before' => $hadOriginal ? $this->dirChecksum($target) : null,
        ]);

        if (is_dir($backup)) {
            $this->storage->deleteTree($backup);
        }
        if ($hadOriginal && ! rename($target, $backup)) {
            throw new AppError('Не удалось сохранить текущий каталог ' . $relative, 'UPDATE_SWAP_FAILED', 500);
        }
        if (! rename($staged, $target)) {
            throw new AppError('Не удалось установить каталог ' . $relative, 'UPDATE_SWAP_FAILED', 500);
        }

        $this->journal->record($updateId, 'swap_dir', [
            'status' => 'done',
            'path' => $relative,
            'source' => $staged,
            'backup' => $hadOriginal ? $backup : '',
            'target' => $target,
            'original_present' => $hadOriginal,
            'checksum_after' => $this->dirChecksum($target),
        ]);
    }

    private function swapFile(int $updateId, string $relative, string $target, string $backup, string $staged): void
    {
        $this->ensureDir(dirname($backup));
        $hadOriginal = is_file($target);
        $this->journal->record($updateId, 'backup_file', [
            'status' => 'pending',
            'path' => $relative,
            'source' => $target,
            'backup' => $backup,
            'original_present' => $hadOriginal,
            'checksum_before' => $hadOriginal ? hash_file('sha256', $target) : null,
        ]);

        if ($hadOriginal && ! copy($target, $backup)) {
            throw new AppError('Не удалось сохранить файл ' . $relative, 'UPDATE_SWAP_FAILED', 500);
        }
        if (is_file($staged) && ! copy($staged, $target)) {
            throw new AppError('Не удалось установить файл ' . $relative, 'UPDATE_SWAP_FAILED', 500);
        }

        $this->journal->record($updateId, 'swap_file', [
            'status' => 'done',
            'path' => $relative,
            'source' => $staged,
            'backup' => $hadOriginal ? $backup : '',
            'target' => $target,
            'original_present' => $hadOriginal,
            'checksum_after' => is_file($target) ? hash_file('sha256', $target) : null,
        ]);
    }

    private function swapAssets(int $updateId, string $base, string $backup, string $staging): void
    {
        $target = $base . '/public_html/assets';
        $backupPath = $backup . '/public_html/assets';
        $staged = $staging . '/public_html/assets';
        $hadOriginal = is_dir($target);

        $this->journal->record($updateId, 'backup_dir', [
            'status' => 'pending',
            'path' => 'public_html/assets',
            'source' => $target,
            'backup' => $backupPath,
            'original_present' => $hadOriginal,
            'checksum_before' => $hadOriginal ? $this->dirChecksum($target) : null,
        ]);

        if ($hadOriginal) {
            $this->ensureDir(dirname($backupPath));
            if (! rename($target, $backupPath)) {
                throw new AppError('Не удалось сохранить текущие ассеты.', 'UPDATE_SWAP_FAILED', 500);
            }
        }
        if (is_dir($staged) && ! rename($staged, $target)) {
            throw new AppError('Не удалось установить новые ассеты.', 'UPDATE_SWAP_FAILED', 500);
        }

        $this->journal->record($updateId, 'assets', [
            'status' => 'done',
            'path' => 'public_html/assets',
            'backup' => $hadOriginal ? $backupPath : '',
            'original_present' => $hadOriginal,
            'checksum_after' => is_dir($target) ? $this->dirChecksum($target) : null,
        ]);
    }

    /** Контрольная сумма каталога по относительным путям и содержимому файлов. */
    private function dirChecksum(string $dir): string
    {
        $context = hash_init('sha256');
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        $paths = [];
        foreach ($iterator as $item) {
            /** @var \SplFileInfo $item */
            $relative = substr($item->getPathname(), strlen(rtrim($dir, '/\\')) + 1);
            $paths[$relative] = $item->isFile() ? hash_file('sha256', $item->getPathname()) : 'dir';
        }
        ksort($paths);
        foreach ($paths as $relative => $hash) {
            hash_update($context, $relative . "\0" . $hash . "\n");
        }

        return hash_final($context);
    }

    private function ensureDir(string $dir): void
    {
        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new AppError('Не удалось создать каталог ' . $dir, 'UPDATE_SWAP_FAILED', 500);
        }
    }
}
