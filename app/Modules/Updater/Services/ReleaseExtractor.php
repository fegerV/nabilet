<?php

declare(strict_types=1);

namespace Nabilet\Modules\Updater\Services;

use Nabilet\Core\Errors\AppError;
use Nabilet\Modules\Updater\Domain\ReleaseManifest;

/**
 * Безопасная распаковка релиза в staging-каталог.
 *
 * Архив приходит извне, поэтому он рассматривается как враждебный ввод: путь
 * проверяется по сегментам до записи, симлинки и точки вне whitelist отвергаются,
 * а суммарный размер ограничивает zip bomb. `extractTo()` здесь НЕ используется —
 * он не даёт такого контроля.
 */
final class ReleaseExtractor
{
    /** Каталоги, которые релиз вправе перезаписать. */
    private const DIRS = [
        'app', 'bootstrap', 'config', 'database', 'lang', 'resources',
        'routes', 'dist', 'vendor', 'public', 'public_html', 'scripts',
    ];

    /** Корневые файлы релиза. */
    private const ROOT_FILES = [
        'artisan', 'composer.json', 'composer.lock', '.env.example', 'CHANGELOG.md',
        // cron.php — обёртка schedule:run для форм Timeweb без аргументов;
        // README-INSTALL.txt — инструкция распаковки в корне архива (1.17.0).
        // release.json — идентичность сборки (версия + commit SHA); без него
        // верификация после обновления не может подтвердить фактический коммит.
        'cron.php', 'README-INSTALL.txt', 'release.json',
        // manifest.json — подписанный манифест самого пакета (schema 2). Лежит
        // в корне архива, в staging нужен только для полноты; applier его не
        // копирует. Подпись и карта файлов проверены ДО распаковки.
        'manifest.json',
    ];

    /** В docroot обновляем только код входа и собранные ассеты. */
    private const PUBLIC_HTML_FILES = [
        'index.php', '.htaccess', '.user.ini', 'robots.txt', 'favicon.svg', 'installer-tailwind.js',
        'maintenance.php', 'emergency-restore.php',
    ];
    private const PUBLIC_HTML_DIRS = ['assets'];

    /** Файлы, без которых релиз не является рабочим. */
    private const REQUIRED = [
        'bootstrap/app.php',
        'config/app.php',
        'public/index.php',
        'public_html/index.php',
        'vendor/autoload.php',
        'artisan',
    ];

    public function __construct(private readonly UpdateStorage $storage)
    {
    }

    /**
     * @return array{entries: int, bytes: int}
     */
    public function extract(string $archive, int $updateId, ?ReleaseManifest $manifest = null): array
    {
        $staging = $this->storage->staging($updateId);
        if (is_dir($staging)) {
            $this->storage->deleteTree($staging);
        }
        if (! mkdir($staging, 0775, true) && ! is_dir($staging)) {
            throw new AppError('Не удалось создать каталог распаковки.', 'UPDATE_EXTRACT_FAILED', 500);
        }

        $zip = new \ZipArchive();
        if ($zip->open($archive) !== true) {
            throw new AppError('Архив обновления не является корректным ZIP.', 'UPDATE_ARCHIVE_INVALID', 422);
        }

        $base = realpath($staging);
        if ($base === false) {
            $zip->close();

            throw new AppError('Не удалось подготовить каталог распаковки.', 'UPDATE_EXTRACT_FAILED', 500);
        }

        // Самодостаточный пакет: карта файлов подписана, поэтому распаковка
        // идёт строго по ней, а не по эвристическому whitelist. Файлы вне
        // карты отвергаются — даже если они безопасны по пути.
        if ($manifest !== null && $manifest->hasFiles()) {
            try {
                return $this->extractVerified($zip, $manifest, $base, $archive);
            } finally {
                $zip->close();
            }
        }

        $entries = 0;
        $bytes = 0;
        $seen = [];
        $maxEntries = (int) config('updates.max_entries', 20000);
        $maxBytes = (int) config('updates.max_unpacked_bytes', 512 * 1024 * 1024);
        $archiveSize = (int) @filesize($archive);
        $ratio = max(20, (int) config('updates.max_compression_ratio', 250));

        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $rawName = is_array($stat) ? (string) $stat['name'] : '';
                if (str_contains($rawName, '\\')) {
                    throw new AppError('Архив обновления содержит обратные слеши в путях.', 'UPDATE_ARCHIVE_UNSAFE', 422);
                }
                $name = $this->safeName($rawName);

                if ($name === '') {
                    // Каталоги и намеренно пропущенные служебные записи
                    // (public_html/images, storage, bootstrap/cache) не файлы.
                    continue;
                }

                $key = strtolower($name);
                if (isset($seen[$key])) {
                    throw new AppError('Архив содержит дублирующиеся пути.', 'UPDATE_ARCHIVE_UNSAFE', 422);
                }
                $seen[$key] = true;

                if (++$entries > $maxEntries) {
                    throw new AppError('В архиве слишком много файлов.', 'UPDATE_ARCHIVE_INVALID', 422);
                }

                if ($this->isSymlink($stat)) {
                    throw new AppError('Архив обновления содержит символические ссылки.', 'UPDATE_ARCHIVE_UNSAFE', 422);
                }
                if ($this->isEncrypted($zip, $i, $stat)) {
                    throw new AppError('Архив обновления содержит зашифрованные записи.', 'UPDATE_ARCHIVE_UNSAFE', 422);
                }

                $entrySize = is_array($stat) ? (int) $stat['size'] : 0;
                if ($entrySize > $maxBytes || ($archiveSize > 0 && $entrySize > $archiveSize * $ratio && $entrySize > 8 * 1024 * 1024)) {
                    throw new AppError('Распакованный архив слишком большой.', 'UPDATE_ARCHIVE_INVALID', 422);
                }

                $target = $base . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $name);
                $dir = dirname($target);
                if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
                    throw new AppError('Не удалось создать каталог распаковки.', 'UPDATE_EXTRACT_FAILED', 500);
                }

                $resolvedDir = realpath($dir);
                if ($resolvedDir === false || ! str_starts_with($resolvedDir . DIRECTORY_SEPARATOR, $base . DIRECTORY_SEPARATOR)) {
                    throw new AppError('Архив обновления содержит небезопасный путь.', 'UPDATE_ARCHIVE_UNSAFE', 422);
                }

                $written = $this->writeEntry($zip, $rawName, $target, $entrySize);
                $bytes += $written;
                if ($bytes > $maxBytes) {
                    throw new AppError('Распакованный архив слишком большой.', 'UPDATE_ARCHIVE_INVALID', 422);
                }
            }
        } finally {
            $zip->close();
        }

        foreach (self::REQUIRED as $file) {
            if (! is_file($staging . '/' . $file)) {
                throw new AppError(
                    sprintf('В архиве отсутствует обязательный файл %s.', $file),
                    'UPDATE_ARCHIVE_INCOMPLETE',
                    422,
                );
            }
        }

        return ['entries' => $entries, 'bytes' => $bytes];
    }

    /**
     * Распаковка строго по подписанной карте файлов.
     *
     * Отличия от эвристического режима:
     *  - любой файл, которого нет в манифесте, отвергается (подмена состава);
     *  - хэш каждого записанного файла сверяется с подписанным значением;
     *  - отсутствие хотя бы одного файла из карты — ошибка, а не «пропустим».
     *
     * @return array{entries: int, bytes: int}
     */
    private function extractVerified(\ZipArchive $zip, ReleaseManifest $manifest, string $base, string $archive): array
    {
        $maxEntries = (int) config('updates.max_entries', 20000);
        $maxBytes = (int) config('updates.max_unpacked_bytes', 512 * 1024 * 1024);
        $archiveSize = (int) @filesize($archive);
        $ratio = max(20, (int) config('updates.max_compression_ratio', 250));

        // Ключ — нижний регистр: дубли путей на регистронезависимых ФС и
        // `App/...` против `app/...` не должны проходить как разные файлы.
        $pending = [];
        foreach ($manifest->files as $path => $hash) {
            $pending[strtolower($path)] = $path;
        }

        $entries = 0;
        $bytes = 0;
        $seen = [];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $rawName = is_array($stat) ? (string) $stat['name'] : '';
            if (str_contains($rawName, '\\')) {
                throw new AppError('Архив обновления содержит обратные слеши в путях.', 'UPDATE_ARCHIVE_UNSAFE', 422);
            }

            $name = $this->safeName($rawName);
            if ($name === '') {
                // Каталоги допустимы; файлы в запрещённых/пользовательских
                // каталогах в подписанный пакет попадать не должны.
                if (str_ends_with($rawName, '/')) {
                    continue;
                }

                throw new AppError(
                    'Архив содержит файл вне разрешённых каталогов: ' . $rawName,
                    'UPDATE_ARCHIVE_UNSIGNED_FILE',
                    422,
                );
            }
            if ($name === 'manifest.json') {
                // Подписанный конверт: его проверяет ReleasePackageInspector.
                continue;
            }

            $key = strtolower($name);
            if (isset($seen[$key])) {
                throw new AppError('Архив содержит дублирующиеся пути.', 'UPDATE_ARCHIVE_UNSAFE', 422);
            }
            $seen[$key] = true;

            if (! isset($pending[$key])) {
                throw new AppError(
                    'Архив содержит файл вне подписанного манифеста: ' . $name,
                    'UPDATE_ARCHIVE_UNSIGNED_FILE',
                    422,
                );
            }
            $manifestPath = $pending[$key];
            if ($manifestPath !== $name) {
                throw new AppError(
                    'Путь в архиве отличается от манифеста регистром: ' . $name,
                    'UPDATE_ARCHIVE_UNSIGNED_FILE',
                    422,
                );
            }
            unset($pending[$key]);

            if (++$entries > $maxEntries) {
                throw new AppError('В архиве слишком много файлов.', 'UPDATE_ARCHIVE_INVALID', 422);
            }
            if ($this->isSymlink($stat)) {
                throw new AppError('Архив обновления содержит символические ссылки.', 'UPDATE_ARCHIVE_UNSAFE', 422);
            }
            if ($this->isEncrypted($zip, $i, $stat)) {
                throw new AppError('Архив обновления содержит зашифрованные записи.', 'UPDATE_ARCHIVE_UNSAFE', 422);
            }

            $entrySize = is_array($stat) ? (int) $stat['size'] : 0;
            if ($entrySize > $maxBytes
                || ($archiveSize > 0 && $entrySize > $archiveSize * $ratio && $entrySize > 8 * 1024 * 1024)) {
                throw new AppError('Распакованный архив слишком большой.', 'UPDATE_ARCHIVE_INVALID', 422);
            }

            $target = $base . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $name);
            $dir = dirname($target);
            if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
                throw new AppError('Не удалось создать каталог распаковки.', 'UPDATE_EXTRACT_FAILED', 500);
            }

            $resolvedDir = realpath($dir);
            if ($resolvedDir === false || ! str_starts_with($resolvedDir . DIRECTORY_SEPARATOR, $base . DIRECTORY_SEPARATOR)) {
                throw new AppError('Архив обновления содержит небезопасный путь.', 'UPDATE_ARCHIVE_UNSAFE', 422);
            }

            $written = $this->writeEntry($zip, $rawName, $target, $entrySize);
            $bytes += $written;
            if ($bytes > $maxBytes) {
                throw new AppError('Распакованный архив слишком большой.', 'UPDATE_ARCHIVE_INVALID', 422);
            }

            $expected = $manifest->fileHash($manifestPath);
            if ($expected === null || ! hash_equals(strtolower($expected), strtolower((string) hash_file('sha256', $target)))) {
                throw new AppError(
                    'Контрольная сумма распакованного файла не совпадает с манифестом: ' . $name,
                    'UPDATE_ARCHIVE_CHECKSUM_MISMATCH',
                    422,
                );
            }
        }

        if ($pending !== []) {
            $missing = array_values($pending);
            throw new AppError(
                'В архиве отсутствует файл из манифеста: ' . $missing[0],
                'UPDATE_ARCHIVE_INCOMPLETE',
                422,
            );
        }

        if ($archiveSize > 0 && $bytes > $archiveSize * $ratio && $bytes > 8 * 1024 * 1024) {
            throw new AppError('Архив имеет аномальную степень сжатия.', 'UPDATE_ARCHIVE_UNSAFE', 422);
        }

        foreach (self::REQUIRED as $file) {
            if (! is_file($base . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $file))) {
                throw new AppError(
                    sprintf('В архиве отсутствует обязательный файл %s.', $file),
                    'UPDATE_ARCHIVE_INCOMPLETE',
                    422,
                );
            }
        }

        return ['entries' => $entries, 'bytes' => $bytes];
    }

    /**
     * Потоковая запись записи ZIP: файл целиком не загружается в память.
     * Возвращает фактически записанный размер.
     */
    private function writeEntry(\ZipArchive $zip, string $name, string $target, int $expectedSize): int
    {
        $in = $zip->getStream($name);
        if ($in === false) {
            throw new AppError('Не удалось прочитать файл из архива обновления.', 'UPDATE_ARCHIVE_INVALID', 422);
        }
        $out = @fopen($target, 'wb');
        if ($out === false) {
            fclose($in);

            throw new AppError('Не удалось записать файл обновления.', 'UPDATE_EXTRACT_FAILED', 500);
        }

        $written = 0;
        try {
            while (! feof($in)) {
                $chunk = fread($in, 1024 * 1024);
                if ($chunk === false) {
                    throw new AppError('Не удалось прочитать файл из архива обновления.', 'UPDATE_ARCHIVE_INVALID', 422);
                }
                if ($chunk === '') {
                    continue;
                }
                $length = strlen($chunk);
                if (fwrite($out, $chunk) !== $length) {
                    throw new AppError('Не удалось записать файл обновления.', 'UPDATE_EXTRACT_FAILED', 500);
                }
                $written += $length;
            }
        } finally {
            fclose($in);
            fclose($out);
        }

        // Центральный каталог мог соврать о размере — сверяем фактический.
        if ($expectedSize > 0 && $written !== $expectedSize) {
            throw new AppError('Файл в архиве повреждён или обрезан.', 'UPDATE_ARCHIVE_INVALID', 422);
        }

        return $written;
    }

    /**
     * Возвращает относительный путь с прямыми слешами или '' для записей,
     * которые нужно пропустить (каталог, storage, public_html/images и т.п.).
     */
    private function safeName(string $raw): string
    {
        $name = str_replace('\\', '/', $raw);
        if (str_ends_with($name, '/')) {
            return '';
        }
        while (str_starts_with($name, './')) {
            $name = substr($name, 2);
        }

        if ($name === '' || str_contains($name, "\0") || str_starts_with($name, '/')
            || preg_match('#(^|/)\.\.(/|$)#', $name) === 1) {
            throw new AppError('Архив обновления содержит небезопасный путь.', 'UPDATE_ARCHIVE_UNSAFE', 422);
        }

        $parts = explode('/', $name);
        $top = $parts[0];

        if (count($parts) === 1 && in_array($name, self::ROOT_FILES, true)) {
            return $name;
        }

        // `storage` — данные установки: ни один файл из архива не должен их
        // перезаписать (в архиве лежат только пустые .gitignore-каркасы).
        if ($top === 'storage') {
            return '';
        }

        if (! in_array($top, self::DIRS, true)) {
            throw new AppError('Архив содержит файл вне разрешённых каталогов.', 'UPDATE_ARCHIVE_UNSAFE', 422);
        }

        // Кэш не должен приезжать из архива ни при каких обстоятельствах.
        if ($top === 'bootstrap' && ($parts[1] ?? '') === 'cache') {
            return '';
        }

        if ($top === 'public_html') {
            if (count($parts) === 2 && in_array($parts[1], self::PUBLIC_HTML_FILES, true)) {
                return $name;
            }
            if (count($parts) >= 2 && in_array($parts[1], self::PUBLIC_HTML_DIRS, true)) {
                return $name;
            }

            return '';
        }

        // Скрытые файлы внутри каталогов релиза не нужны (и не должны
        // перезаписывать пользовательские .htaccess/.user.ini). Исключения:
        // служебные .gitignore и метаданные сторонних пакетов в vendor/.
        foreach ($parts as $part) {
            if (! str_starts_with($part, '.') || $part === '.gitignore' || $top === 'vendor') {
                continue;
            }

            throw new AppError('Архив обновления содержит скрытый файл.', 'UPDATE_ARCHIVE_UNSAFE', 422);
        }

        return $name;
    }

    /** @param array<string, mixed>|false $stat */
    private function isSymlink(array|false $stat): bool
    {
        if (! is_array($stat) || ! isset($stat['external_attributes'])) {
            return false;
        }

        // Unix-режим лежит в старших 16 битах внешних атрибутов. 0120000 —
        // символическая ссылка; архивы, собранные на Windows, дают 0.
        $mode = ((int) $stat['external_attributes'] >> 16) & 0170000;

        return $mode === 0120000;
    }

    /**
     * Признак шифрования записи.
     *
     * `ZipArchive::getEncryptionName()` есть не во всех сборках ext-zip (в
     * частности, в Windows-сборке PHP 8.4 его нет), поэтому метод вызывается
     * только при наличии, а запасной признак — `encryption_method` из
     * `statIndex()` (0 = без шифрования). Если оба источника недоступны,
     * зашифрованная запись всё равно не прочитается через `getStream()`.
     *
     * @param array<string, mixed>|false $stat
     */
    private function isEncrypted(\ZipArchive $zip, int $index, array|false $stat): bool
    {
        if (method_exists($zip, 'getEncryptionName') && $zip->getEncryptionName($index) !== false) {
            return true;
        }

        return is_array($stat) && (int) ($stat['encryption_method'] ?? 0) !== 0;
    }
}
