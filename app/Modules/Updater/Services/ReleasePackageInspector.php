<?php

declare(strict_types=1);

namespace Nabilet\Modules\Updater\Services;

use Nabilet\Core\Errors\AppError;
use Nabilet\Modules\Updater\Domain\ReleaseManifest;

/**
 * Разбор загруженного ZIP до сохранения и установки.
 *
 * Пакет обновления самодостаточен: `manifest.json` лежит внутри архива,
 * подписан и содержит карту SHA-256 всех файлов. Поэтому администратору не
 * нужно вводить ни версию, ни контрольную сумму — всё берётся из пакета.
 *
 * Здесь же отсекаются враждебные архивы: дубли путей, абсолютные пути,
 * обратные слеши, симлинки, шифрованные записи, zip bomb и подмена файла
 * (хэш каждого файла сверяется с подписанной картой).
 */
final class ReleasePackageInspector
{
    public const MANIFEST = 'manifest.json';
    private const MAX_MANIFEST_BYTES = 4 * 1024 * 1024;

    /**
     * @return array{
     *   type: 'update'|'install'|'unknown',
     *   manifest: ReleaseManifest|null,
     *   manifest_raw: string|null,
     *   sha256: string,
     *   size: int,
     *   version: string|null,
     *   commit: string|null,
     *   entries: int,
     *   unpacked: int,
     *   files_verified: bool,
     *   reason: string|null
     * }
     */
    public function inspect(string $path, bool $verifyFiles = true): array
    {
        $size = is_file($path) ? (int) filesize($path) : 0;
        if ($size <= 0) {
            throw new AppError('Загруженный архив пуст.', 'UPDATE_ARCHIVE_INVALID', 422);
        }
        $sha = hash_file('sha256', $path);
        if ($sha === false) {
            throw new AppError('Не удалось прочитать загруженный архив.', 'UPDATE_ARCHIVE_INVALID', 422);
        }

        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            throw new AppError('Архив не является корректным ZIP.', 'UPDATE_ARCHIVE_INVALID', 422);
        }

        try {
            $entries = 0;
            $unpacked = 0;
            $seen = [];
            $manifestIndex = null;
            $hasIdentity = false;
            $hasVendor = false;
            $hasDocroot = false;

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (str_contains($name, '\\')) {
                    throw new AppError('Архив содержит обратные слеши в путях.', 'UPDATE_ARCHIVE_UNSAFE', 422);
                }
                $normalized = $name;
                if ($normalized === '' || str_ends_with($normalized, '/')) {
                    continue;
                }
                $this->assertSafePath($normalized);

                $key = strtolower($normalized);
                if (isset($seen[$key])) {
                    throw new AppError('Архив содержит дублирующиеся пути.', 'UPDATE_ARCHIVE_UNSAFE', 422);
                }
                $seen[$key] = true;

                $stat = $zip->statIndex($i);
                if (! is_array($stat)) {
                    throw new AppError('Не удалось прочитать оглавление архива.', 'UPDATE_ARCHIVE_INVALID', 422);
                }
                $entrySize = (int) $stat['size'];
                $entries++;
                $unpacked += max(0, $entrySize);

                $maxEntries = (int) config('updates.max_entries', 20000);
                if ($entries > $maxEntries) {
                    throw new AppError('В архиве слишком много файлов.', 'UPDATE_ARCHIVE_INVALID', 422);
                }
                if ($unpacked > (int) config('updates.max_unpacked_bytes', 512 * 1024 * 1024)) {
                    throw new AppError('Распакованный архив слишком большой.', 'UPDATE_ARCHIVE_INVALID', 422);
                }

                if ($this->isSymlink($stat)) {
                    throw new AppError('Архив содержит символические ссылки.', 'UPDATE_ARCHIVE_UNSAFE', 422);
                }
                if ($this->isEncrypted($zip, $i, $stat)) {
                    throw new AppError('Архив содержит зашифрованные записи.', 'UPDATE_ARCHIVE_UNSAFE', 422);
                }

                if ($normalized === self::MANIFEST) {
                    $manifestIndex = $i;
                }
                if ($normalized === 'release.json') {
                    $hasIdentity = true;
                }
                if ($normalized === 'vendor/autoload.php') {
                    $hasVendor = true;
                }
                if ($normalized === 'public_html/index.php') {
                    $hasDocroot = true;
                }
            }

            if ($entries > 0) {
                $ratio = (int) config('updates.max_compression_ratio', 250);
                if ($unpacked > $size * $ratio && $unpacked > 8 * 1024 * 1024) {
                    throw new AppError('Архив имеет аномальную степень сжатия.', 'UPDATE_ARCHIVE_UNSAFE', 422);
                }
            }

            if (! $hasIdentity || ! $hasVendor || ! $hasDocroot) {
                return [
                    'type' => 'unknown',
                    'manifest' => null,
                    'manifest_raw' => null,
                    'sha256' => $sha,
                    'size' => $size,
                    'version' => null,
                    'commit' => null,
                    'entries' => $entries,
                    'unpacked' => $unpacked,
                    'files_verified' => false,
                    'reason' => 'Архив не похож на пакет Nabilet (нет release.json, vendor/autoload.php или public_html/index.php).',
                ];
            }

            if ($manifestIndex === null) {
                return [
                    'type' => 'install',
                    'manifest' => null,
                    'manifest_raw' => null,
                    'sha256' => $sha,
                    'size' => $size,
                    'version' => $this->identityVersion($zip),
                    'commit' => $this->identityCommit($zip),
                    'entries' => $entries,
                    'unpacked' => $unpacked,
                    'files_verified' => false,
                    'reason' => 'Это архив первичной установки: для обновления нужен пакет с manifest.json внутри.',
                ];
            }

            $stat = $zip->statIndex($manifestIndex);
            if (! is_array($stat) || (int) $stat['size'] <= 0 || (int) $stat['size'] > self::MAX_MANIFEST_BYTES) {
                throw new AppError('Некорректный размер manifest.json в архиве.', 'UPDATE_ARCHIVE_INVALID', 422);
            }
            $manifestRaw = $zip->getFromIndex($manifestIndex);
            if (! is_string($manifestRaw) || $manifestRaw === '') {
                throw new AppError('Не удалось прочитать manifest.json из архива.', 'UPDATE_ARCHIVE_INVALID', 422);
            }
            $decoded = json_decode($manifestRaw, true);
            if (! is_array($decoded)) {
                throw new AppError('manifest.json в архиве не является корректным JSON.', 'UPDATE_MANIFEST_INVALID', 422);
            }

            try {
                $manifest = ReleaseManifest::fromArray($decoded);
            } catch (\InvalidArgumentException $e) {
                throw new AppError($e->getMessage(), 'UPDATE_MANIFEST_INVALID', 422);
            }

            if ($manifest->schema !== 2) {
                throw new AppError(
                    'Манифест внутри архива должен быть версии схемы 2 с картой файлов.',
                    'UPDATE_MANIFEST_INVALID',
                    422,
                );
            }
            if (! $manifest->hasFiles()) {
                throw new AppError('Манифест не содержит карты файлов.', 'UPDATE_MANIFEST_INVALID', 422);
            }

            $this->assertManifestMatchesArchive($zip, $manifest);
            if ($verifyFiles) {
                $this->verifyFileHashes($zip, $manifest);
            }

            $identityVersion = $this->identityVersion($zip);
            if ($identityVersion !== null && ! hash_equals($manifest->version, $identityVersion)) {
                throw new AppError(
                    'Версия release.json не совпадает с манифестом пакета.',
                    'UPDATE_ARCHIVE_VERSION_MISMATCH',
                    422,
                );
            }
            $identityCommit = $this->identityCommit($zip);
            $expected = strtolower($manifest->commit);
            if ($expected !== '' && $expected !== 'unknown' && $identityCommit !== null
                && ! hash_equals($expected, strtolower($identityCommit))) {
                throw new AppError(
                    'Commit release.json не совпадает с манифестом пакета.',
                    'UPDATE_ARCHIVE_COMMIT_MISMATCH',
                    422,
                );
            }

            return [
                'type' => 'update',
                'manifest' => $manifest,
                'manifest_raw' => $manifestRaw,
                'sha256' => $sha,
                'size' => $size,
                'version' => $manifest->version,
                'commit' => $identityCommit ?? ($manifest->commit !== '' ? $manifest->commit : null),
                'entries' => $entries,
                'unpacked' => $unpacked,
                'files_verified' => $verifyFiles,
                'reason' => null,
            ];
        } finally {
            $zip->close();
        }
    }

    /** Карта файлов должна точно совпадать с содержимым архива (кроме самого манифеста). */
    private function assertManifestMatchesArchive(\ZipArchive $zip, ReleaseManifest $manifest): void
    {
        $actual = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = str_replace('\\', '/', (string) $zip->getNameIndex($i));
            if ($name === '' || str_ends_with($name, '/') || $name === self::MANIFEST) {
                continue;
            }
            $actual[$name] = true;
        }

        foreach ($manifest->files as $path => $hash) {
            if (! isset($actual[$path])) {
                throw new AppError('В архиве отсутствует файл из манифеста: ' . $path, 'UPDATE_ARCHIVE_INCOMPLETE', 422);
            }
            unset($actual[$path]);
        }

        if ($actual !== []) {
            $extra = array_key_first($actual);

            throw new AppError(
                'Архив содержит файлы вне подписанного манифеста: ' . (string) $extra,
                'UPDATE_ARCHIVE_UNSIGNED_FILE',
                422,
            );
        }
    }

    private function verifyFileHashes(\ZipArchive $zip, ReleaseManifest $manifest): void
    {
        foreach ($manifest->files as $path => $expected) {
            $index = $zip->locateName($path);
            if ($index === false) {
                throw new AppError('В архиве отсутствует файл из манифеста: ' . $path, 'UPDATE_ARCHIVE_INCOMPLETE', 422);
            }
            $stream = $zip->getStream($path);
            if ($stream === false) {
                throw new AppError('Не удалось прочитать файл из архива: ' . $path, 'UPDATE_ARCHIVE_INVALID', 422);
            }
            $context = hash_init('sha256');
            try {
                hash_update_stream($context, $stream);
            } finally {
                fclose($stream);
            }
            $actual = hash_final($context);
            if (! hash_equals(strtolower($expected), $actual)) {
                throw new AppError('Контрольная сумма файла не совпадает с манифестом: ' . $path, 'UPDATE_ARCHIVE_CHECKSUM_MISMATCH', 422);
            }
        }
    }

    private function identityVersion(\ZipArchive $zip): ?string
    {
        $identity = $this->identity($zip);
        $version = $identity['version'] ?? null;

        return is_string($version) && $version !== '' ? $version : null;
    }

    private function identityCommit(\ZipArchive $zip): ?string
    {
        $identity = $this->identity($zip);
        $commit = $identity['commit_sha'] ?? null;
        if (! is_string($commit)) {
            return null;
        }
        $commit = strtolower(trim($commit));

        return preg_match('/^[a-f0-9]{7,64}$/', $commit) === 1 ? $commit : null;
    }

    /** @return array<string, mixed>|null */
    private function identity(\ZipArchive $zip): ?array
    {
        $raw = $zip->getFromName('release.json');
        if (! is_string($raw) || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    private function assertSafePath(string $path): void
    {
        if ($path === '' || str_contains($path, "\0") || str_starts_with($path, '/')
            || preg_match('~^[A-Za-z]:~', $path) === 1
            || preg_match('~(^|/)\.\.(/|$)~', $path) === 1) {
            throw new AppError('Архив содержит небезопасный путь.', 'UPDATE_ARCHIVE_UNSAFE', 422);
        }
    }

    /** @param array<string, mixed>|false $stat */
    private function isSymlink(array|false $stat): bool
    {
        if (! is_array($stat) || ! isset($stat['external_attributes'])) {
            return false;
        }
        $mode = ((int) $stat['external_attributes'] >> 16) & 0170000;

        return $mode === 0120000;
    }

    /**
     * Признак шифрования записи.
     *
     * `ZipArchive::getEncryptionName()` отсутствует в части сборок ext-zip
     * (в том числе в Windows-сборке PHP 8.4), поэтому основной признак —
     * `encryption_method` из `statIndex()` (0 = без шифрования), а метод
     * вызывается только при наличии.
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
