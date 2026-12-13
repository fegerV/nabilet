<?php

declare(strict_types=1);

/**
 * Проверка самодостаточного пакета обновления перед публикацией (без Laravel).
 *
 *   php tools/verify-update-package.php \
 *     --package=release-artifacts-update/nabilet-update-1.17.6.zip \
 *     --expected-version=1.17.6 \
 *     --expected-commit=$GITHUB_SHA \
 *     --public-key=config/update-public.pem
 *
 * Проверяет именно тот ZIP, который увидит администратор: подпись
 * канонического манифеста, карту файлов, целостность каждой записи, отсутствие
 * файлов вне манифеста, безопасность путей, симлинков и совпадение
 * release.json с манифестом.
 *
 * Скрипт намеренно не использует `vendor/`: он должен работать на релизном
 * раннере до установки зависимостей и на сервере без Composer.
 */

require_once __DIR__ . '/../app/Core/Support/Sha256Hex.php';
require_once __DIR__ . '/../app/Modules/Updater/Domain/ReleaseManifest.php';

use Nabilet\Modules\Updater\Domain\ReleaseManifest;

const MAX_ENTRIES = 20000;
const MAX_UNPACKED = 512 * 1024 * 1024;

/**
 * Пути, которых в пакете обновления быть не должно ни при каких условиях:
 * секреты установки, пользовательские данные и кэш. Обновление не имеет права
 * перезаписывать `.env`, `storage/` и `bootstrap/cache` — иначе один пакет
 * способен уничтожить ключи, загрузки и настройки конкретного сервера.
 *
 * `.env.example` — шаблон без секретов, он обязан ехать в архиве.
 */
const FORBIDDEN_PREFIXES = ['storage/', 'bootstrap/cache/'];
const FORBIDDEN_EXACT = ['.env', 'public_html/.htaccess', 'public_html/.user.ini'];

$package = null;
$expectedVersion = null;
$expectedCommit = null;
$publicKeyPath = null;
$allowUnsigned = false;

foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--package=')) {
        $package = substr($arg, strlen('--package='));
    } elseif (str_starts_with($arg, '--expected-version=')) {
        $expectedVersion = substr($arg, strlen('--expected-version='));
    } elseif (str_starts_with($arg, '--expected-commit=')) {
        $expectedCommit = substr($arg, strlen('--expected-commit='));
    } elseif (str_starts_with($arg, '--public-key=')) {
        $publicKeyPath = substr($arg, strlen('--public-key='));
    } elseif ($arg === '--allow-unsigned') {
        $allowUnsigned = true;
    } elseif ($arg === '--help' || $arg === '-h') {
        fwrite(STDOUT, "Usage: php tools/verify-update-package.php --package=<zip> --expected-version=<v> [--expected-commit=<sha>] [--public-key=<pem>] [--allow-unsigned]\n");
        exit(0);
    } else {
        fwrite(STDERR, "Неизвестный аргумент: {$arg}\n");
        exit(2);
    }
}

/** @return never */
function fail(string $message): void
{
    fwrite(STDERR, "UPDATE PACKAGE FAILED: {$message}\n");
    exit(1);
}

function assertSafePath(string $path): void
{
    if ($path === '' || str_contains($path, "\0") || str_starts_with($path, '/')
        || preg_match('~^[A-Za-z]:~', $path) === 1
        || preg_match('~(^|/)\.\.(/|$)~', $path) === 1) {
        fail('небезопасный путь в архиве: ' . $path);
    }
}

try {
    if ($package === null || ! is_file($package)) {
        fail('укажите существующий --package=<zip>.');
    }
    $size = (int) filesize($package);
    if ($size <= 0) {
        fail('архив пуст.');
    }

    $zip = new ZipArchive();
    if ($zip->open($package) !== true) {
        fail('файл не является корректным ZIP.');
    }

    $entries = [];
    $unpacked = 0;
    $seen = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = (string) $zip->getNameIndex($i);
        if (str_contains($name, '\\')) {
            $zip->close();
            fail('в архиве есть обратные слеши: ' . $name);
        }
        if ($name === '' || str_ends_with($name, '/')) {
            continue;
        }
        assertSafePath($name);

        foreach (FORBIDDEN_PREFIXES as $forbidden) {
            if (str_starts_with($name, $forbidden)) {
                $zip->close();
                fail('в пакете обновления есть защищённый путь: ' . $name);
            }
        }
        if (in_array($name, FORBIDDEN_EXACT, true)) {
            $zip->close();
            fail('в пакете обновления есть защищённый путь: ' . $name);
        }
        // Производные .env (.env.local, .env.production, .env.bak) — тоже секреты.
        if (str_starts_with($name, '.env.') && $name !== '.env.example') {
            $zip->close();
            fail('в пакете обновления есть защищённый путь: ' . $name);
        }

        $key = strtolower($name);
        if (isset($seen[$key])) {
            $zip->close();
            fail('дублирующийся путь: ' . $name);
        }
        $seen[$key] = true;

        $stat = $zip->statIndex($i);
        if (! is_array($stat)) {
            $zip->close();
            fail('не удалось прочитать оглавление архива.');
        }
        $attrs = (int) ($stat['external_attributes'] ?? 0);
        $mode = ($attrs >> 16) & 0170000;
        if ($mode === 0120000) {
            $zip->close();
            fail('в архиве есть символическая ссылка: ' . $name);
        }

        $entries[$name] = true;
        $unpacked += max(0, (int) $stat['size']);
        if (count($entries) > MAX_ENTRIES) {
            $zip->close();
            fail('в архиве слишком много файлов.');
        }
        if ($unpacked > MAX_UNPACKED) {
            $zip->close();
            fail('распакованный объём превышает лимит.');
        }
    }

    $manifestRaw = $zip->getFromName('manifest.json');
    if (! is_string($manifestRaw) || $manifestRaw === '') {
        $zip->close();
        fail('внутри архива нет manifest.json.');
    }
    $decoded = json_decode($manifestRaw, true);
    if (! is_array($decoded)) {
        $zip->close();
        fail('manifest.json не является корректным JSON.');
    }
    $manifest = ReleaseManifest::fromArray($decoded);
    if ($manifest->schema !== 2 || ! $manifest->hasFiles()) {
        $zip->close();
        fail('манифест должен быть схемы 2 и содержать карту файлов.');
    }
    if ($expectedVersion !== null && ! hash_equals($expectedVersion, $manifest->version)) {
        $zip->close();
        fail("версия манифеста {$manifest->version} не совпадает с ожидаемой {$expectedVersion}.");
    }
    if ($manifest->phpMin === '' || $manifest->phpMax === '') {
        $zip->close();
        fail('в манифесте нет требований к PHP.');
    }
    if ($manifest->migrations <= 0) {
        $zip->close();
        fail('в манифесте не указано количество миграций.');
    }
    if ($manifest->releasedAt === '' || $manifest->channel === '') {
        $zip->close();
        fail('в манифесте нет даты сборки или канала.');
    }

    // ── Подпись канонических байтов ───────────────────────────────────────
    if ($manifest->signature === '') {
        if (! $allowUnsigned) {
            $zip->close();
            fail('манифест не подписан. Пакет подходит только для ручной загрузки при NABILET_UPDATE_ALLOW_UNSIGNED=1; для публикации Production нужен секрет NABILET_UPDATE_PRIVATE_KEY_PEM и шаг подписи в CI.');
        }
    } else {
        if ($publicKeyPath === null || ! is_file($publicKeyPath)) {
            $zip->close();
            fail('для проверки подписи нужен --public-key=<pem>.');
        }
        $pem = (string) file_get_contents($publicKeyPath);
        $signature = base64_decode($manifest->signature, true);
        if ($signature === false || $signature === '') {
            $zip->close();
            fail('некорректная подпись манифеста.');
        }
        $key = openssl_pkey_get_public($pem);
        if ($key === false) {
            $zip->close();
            fail('не удалось прочитать публичный ключ.');
        }
        if (openssl_verify($manifest->canonical(), $signature, $key, OPENSSL_ALGO_SHA256) !== 1) {
            $zip->close();
            fail('подпись манифеста не прошла проверку.');
        }
    }

    // ── Карта файлов: ровно то, что подписано ─────────────────────────────
    $missing = [];
    $mismatched = [];
    foreach ($manifest->files as $path => $expected) {
        if (! isset($entries[$path])) {
            $missing[] = $path;
            continue;
        }
        $stream = $zip->getStream($path);
        if ($stream === false) {
            $missing[] = $path;
            continue;
        }
        $context = hash_init('sha256');
        try {
            hash_update_stream($context, $stream);
        } finally {
            fclose($stream);
        }
        if (! hash_equals(strtolower($expected), hash_final($context))) {
            $mismatched[] = $path;
        }
    }
    if ($missing !== []) {
        $zip->close();
        fail('в архиве нет файлов из манифеста (первый): ' . $missing[0]);
    }
    if ($mismatched !== []) {
        $zip->close();
        fail('контрольная сумма не совпадает (первый): ' . $mismatched[0]);
    }

    $extra = [];
    foreach (array_keys($entries) as $name) {
        if ($name !== 'manifest.json' && $manifest->fileHash($name) === null) {
            $extra[] = $name;
        }
    }
    if ($extra !== []) {
        $zip->close();
        fail('в архиве есть файлы вне подписанного манифеста (первый): ' . $extra[0]);
    }

    // ── Идентичность сборки ───────────────────────────────────────────────
    $identityRaw = $zip->getFromName('release.json');
    if (! is_string($identityRaw) || $identityRaw === '') {
        $zip->close();
        fail('в архиве нет release.json.');
    }
    $identity = json_decode($identityRaw, true);
    if (! is_array($identity)) {
        $zip->close();
        fail('release.json не является корректным JSON.');
    }
    $identityVersion = isset($identity['version']) && is_string($identity['version']) ? trim($identity['version']) : '';
    if (! hash_equals($manifest->version, $identityVersion)) {
        $zip->close();
        fail("версия release.json ({$identityVersion}) не совпадает с манифестом ({$manifest->version}).");
    }
    $identityCommit = isset($identity['commit_sha']) && is_string($identity['commit_sha'])
        ? strtolower(trim($identity['commit_sha']))
        : '';
    if ($manifest->commit !== '' && $manifest->commit !== 'unknown' && $identityCommit !== ''
        && ! hash_equals(strtolower($manifest->commit), $identityCommit)) {
        $zip->close();
        fail('commit release.json не совпадает с манифестом.');
    }
    if ($expectedCommit !== null && $expectedCommit !== '' && $identityCommit !== ''
        && ! hash_equals(strtolower($expectedCommit), $identityCommit)) {
        $zip->close();
        fail('commit архива не совпадает с ожидаемым.');
    }

    // Пакет должен быть готов к установке без Composer/npm/Git.
    foreach (['vendor/autoload.php', 'public_html/index.php', 'bootstrap/app.php', 'artisan'] as $required) {
        if (! isset($entries[$required])) {
            $zip->close();
            fail('в пакете отсутствует обязательный файл: ' . $required);
        }
    }

    $zip->close();

    $summary = [
        'package' => basename($package),
        'version' => $manifest->version,
        'commit' => $identityCommit !== '' ? $identityCommit : $manifest->commit,
        'channel' => $manifest->channel,
        'signed' => $manifest->signature !== '',
        'files' => count($manifest->files),
        'entries' => count($entries),
        'unpacked_bytes' => $unpacked,
        'size_bytes' => $size,
        'migrations' => $manifest->migrations,
        'from_versions' => $manifest->fromVersions,
        'php' => $manifest->phpMin . ' … ' . $manifest->phpMax,
    ];
    fwrite(STDOUT, 'UPDATE PACKAGE OK ' . json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
    exit(0);
} catch (Throwable $e) {
    fail($e->getMessage());
}
