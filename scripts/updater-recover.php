<?php

declare(strict_types=1);

/**
 * Аварийный откат обновления без Laravel, vendor и базы данных.
 *
 * Читает тот же долговечный журнал `operations.jsonl`, что и UpdateApplier, и
 * действует по тем же правилам:
 *
 *   1. Один путь восстанавливается ОДИН раз: записи `backup_dir`/`swap_dir`
 *      описывают один и тот же путь и сливаются.
 *   2. Целостность резервной копии проверяется ДО удаления текущего пути.
 *   3. Если копии нет, но текущий путь уже совпадает с хэшем «до», операция
 *      считается восстановленной — повторный откат безопасен.
 *   4. Результат удаления проверяется.
 *   5. Режим обслуживания снимается только после проверки установленного кода
 *      в отдельном PHP-процессе.
 *
 *   php storage/framework/updater/recover.php <update_id>
 */
$id = $argv[1] ?? '';
if (! is_string($id) || ctype_digit($id) === false || (int) $id < 1) {
    fwrite(STDERR, "Использование: php recover.php <numeric_update_id>\n");
    exit(1);
}
$updateId = (int) $id;

function find_root(string $dir): ?string
{
    for ($i = 0; $i < 8; $i++) {
        if (is_file($dir . '/artisan')) {
            return $dir;
        }
        $parent = dirname($dir);
        if ($parent === $dir) {
            return null;
        }
        $dir = $parent;
    }

    return null;
}

function rmrf(string $path): void
{
    if (! is_dir($path)) {
        if (is_file($path)) {
            @unlink($path);
        }

        return;
    }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($items as $item) {
        /** @var SplFileInfo $item */
        $target = $item->getPathname();
        if ($item->isDir() && ! $item->isLink()) {
            @rmdir($target);
        } else {
            @unlink($target);
        }
    }
    @rmdir($path);
}

function ensure_dir(string $path): void
{
    if (! is_dir($path) && ! @mkdir($path, 0775, true) && ! is_dir($path)) {
        throw new RuntimeException('Не удалось создать каталог ' . $path);
    }
}

function checksum_path(string $path): ?string
{
    if (is_file($path)) {
        return strtolower((string) hash_file('sha256', $path));
    }
    if (is_dir($path)) {
        $context = hash_init('sha256');
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        $paths = [];
        foreach ($iterator as $item) {
            /** @var SplFileInfo $item */
            $relative = substr($item->getPathname(), strlen(rtrim($path, '/\\')) + 1);
            $paths[$relative] = $item->isFile() ? hash_file('sha256', $item->getPathname()) : 'dir';
        }
        ksort($paths);
        foreach ($paths as $relative => $hash) {
            hash_update($context, $relative . "\0" . $hash . "\n");
        }

        return strtolower(hash_final($context));
    }

    return null;
}

/** @param array<string, mixed> $entry */
function gap(string $journalPath, string $relative, string $reason, string $detail): string
{
    file_put_contents($journalPath, json_encode([
        'op' => 'rollback_gap',
        'status' => 'warning',
        'path' => $relative,
        'reason' => $reason,
        'detail' => mb_substr($detail, 0, 500),
        'time' => time(),
    ], JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND | LOCK_EX);

    return $reason . ': ' . $relative;
}

/** @param array<string, mixed> $entry */
function restore_entry(array $entry, string $root, string $journalPath): ?string
{
    $relative = (string) ($entry['path'] ?? '');
    if ($relative === '') {
        return null;
    }
    $target = $root . '/' . $relative;
    $backup = (string) ($entry['backup'] ?? '');
    $hadOriginal = ($entry['original_present'] ?? false) === true;
    $expected = isset($entry['checksum_before']) && is_string($entry['checksum_before']) && $entry['checksum_before'] !== ''
        ? strtolower($entry['checksum_before'])
        : null;

    if (! $hadOriginal) {
        if (! is_file($target) && ! is_dir($target)) {
            return null;
        }
        $before = is_dir($target) || is_file($target);
        rmrf($target);
        if ($before && (is_dir($target) || is_file($target))) {
            return gap($journalPath, $relative, 'delete_failed', 'путь остался на диске');
        }

        return null;
    }

    $targetExists = is_file($target) || is_dir($target);
    $targetMatches = $targetExists && $expected !== null && checksum_path($target) === $expected;
    $backupExists = $backup !== '' && (is_file($backup) || is_dir($backup));

    if (! $backupExists) {
        if ($targetMatches) {
            return null;
        }

        return gap($journalPath, $relative, 'backup_missing', 'нет копии, текущий путь не совпадает с хэшем «до»');
    }

    if ($expected === null) {
        return gap($journalPath, $relative, 'checksum_unknown', 'в журнале нет хэша «до»');
    }

    if (checksum_path($backup) !== $expected) {
        return gap($journalPath, $relative, 'backup_corrupt', 'копия не совпадает с хэшем «до», текущий путь не тронут');
    }

    if ($targetMatches) {
        return null;
    }

    ensure_dir(dirname($target));

    if (is_dir($backup)) {
        $trash = $target . '.rollback-old-' . getmypid() . '-' . bin2hex(random_bytes(3));
        $moved = false;
        if (is_dir($target) || is_file($target)) {
            if (! @rename($target, $trash)) {
                return gap($journalPath, $relative, 'restore_failed', 'не удалось отложить текущий каталог');
            }
            $moved = true;
        }
        if (! @rename($backup, $target)) {
            if ($moved) {
                @rename($trash, $target);
            }

            return gap($journalPath, $relative, 'restore_failed', 'не удалось вернуть каталог');
        }
        if ($moved) {
            rmrf($trash);
        }
    } else {
        if (is_dir($target)) {
            rmrf($target);
        }
        $tmp = $target . '.rollback-tmp-' . getmypid();
        if (! @copy($backup, $tmp)) {
            @unlink($tmp);

            return gap($journalPath, $relative, 'restore_failed', 'не удалось скопировать файл');
        }
        if (is_file($target) && ! @unlink($target)) {
            @unlink($tmp);

            return gap($journalPath, $relative, 'restore_failed', 'не удалось заменить файл');
        }
        if (! @rename($tmp, $target)) {
            @unlink($tmp);

            return gap($journalPath, $relative, 'restore_failed', 'не удалось установить файл');
        }
    }

    if (checksum_path($target) !== $expected) {
        return gap($journalPath, $relative, 'checksum_mismatch', 'восстановленный путь не совпадает с хэшем «до»');
    }

    return null;
}

$root = find_root(__DIR__);
if ($root === null) {
    fwrite(STDERR, "Не найден корень приложения (artisan).\n");
    exit(1);
}

$baseDir = $root . '/storage/app/updates/' . $updateId;
$journalPath = $baseDir . '/operations.jsonl';
$backup = $baseDir . '/backup';

// Слияние записей по пути: swap_* и backup_* описывают один и тот же путь.
$byPath = [];
if (is_file($journalPath)) {
    foreach (@file($journalPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $entry = json_decode($line, true);
        if (! is_array($entry)) {
            continue;
        }
        if (! in_array((string) ($entry['op'] ?? ''), ['swap_dir', 'swap_file', 'backup_dir', 'backup_file', 'assets'], true)) {
            continue;
        }
        $path = (string) ($entry['path'] ?? '');
        if ($path === '') {
            continue;
        }
        $merged = $byPath[$path] ?? [
            'path' => $path,
            'original_present' => false,
            'checksum_before' => null,
            'backup' => '',
            'seq' => 0,
        ];
        $merged['original_present'] = $merged['original_present'] === true || ($entry['original_present'] ?? false) === true;
        if ($merged['checksum_before'] === null && is_string($entry['checksum_before'] ?? null) && $entry['checksum_before'] !== '') {
            $merged['checksum_before'] = $entry['checksum_before'];
        }
        $candidate = (string) ($entry['backup'] ?? '');
        if ($candidate !== '' && ($merged['backup'] === '' || ($entry['status'] ?? '') === 'done')) {
            $merged['backup'] = $candidate;
        }
        $merged['seq'] = max((int) $merged['seq'], (int) ($entry['seq'] ?? 0));
        $byPath[$path] = $merged;
    }
}

$entries = array_values($byPath);
usort($entries, static function (array $a, array $b): int {
    $depthA = substr_count((string) $a['path'], '/');
    $depthB = substr_count((string) $b['path'], '/');

    return $depthA === $depthB ? (int) $b['seq'] <=> (int) $a['seq'] : $depthB <=> $depthA;
});

try {
    $gaps = [];
    if ($entries !== []) {
        foreach ($entries as $entry) {
            $result = restore_entry($entry, $root, $journalPath);
            if ($result !== null) {
                $gaps[] = $result;
            }
        }
    } elseif (is_dir($backup)) {
        // Легасный путь: только реально сохранённые копии, без удаления оригиналов.
        $dirs = ['public', 'vendor', 'dist', 'routes', 'resources', 'database', 'config', 'bootstrap', 'app', 'lang'];
        foreach ($dirs as $dir) {
            $source = $backup . '/' . $dir;
            $target = $root . '/' . $dir;
            if (! is_dir($source)) {
                continue;
            }
            rmrf($target);
            if (! @rename($source, $target)) {
                $gaps[] = gap($journalPath, $dir, 'restore_failed', 'rename вернул false');
            }
        }
        $files = ['artisan', 'composer.json', 'composer.lock', '.env.example', 'CHANGELOG.md',
            'public_html/index.php', 'public_html/robots.txt', 'public_html/favicon.svg', 'public_html/installer-tailwind.js'];
        foreach ($files as $relative) {
            $source = $backup . '/' . $relative;
            if (is_file($source)) {
                ensure_dir(dirname($root . '/' . $relative));
                if (! @copy($source, $root . '/' . $relative)) {
                    $gaps[] = gap($journalPath, $relative, 'restore_failed', 'copy вернул false');
                }
            }
        }
        $assetsSource = $backup . '/public_html/assets';
        if (is_dir($assetsSource)) {
            rmrf($root . '/public_html/assets');
            if (! @rename($assetsSource, $root . '/public_html/assets')) {
                $gaps[] = gap($journalPath, 'public_html/assets', 'restore_failed', 'rename вернул false');
            }
        }
    } else {
        throw new RuntimeException('Нет журнала и каталога отката для этого обновления.');
    }

    if ($gaps !== []) {
        file_put_contents($journalPath, json_encode([
            'op' => 'rollback',
            'status' => 'recovery_required',
            'update_id' => $updateId,
            'reasons' => array_values(array_unique($gaps)),
            'time' => time(),
        ], JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND | LOCK_EX);

        fwrite(STDERR, "ОШИБКА: откат неполный, режим обслуживания оставлен включённым:\n - " . implode("\n - ", array_unique($gaps)) . "\n");
        exit(2);
    }

    // Режим обслуживания снимается ТОЛЬКО после проверки установленного кода
    // в отдельном процессе. Нет проверки — нет снятия.
    $verifyScript = $root . '/scripts/verify-installed.php';
    $php = PHP_BINARY !== '' ? PHP_BINARY : (rtrim((string) PHP_BINDIR, '/\\') . '/php');
    $verified = false;
    $verifyOutput = '';
    if (is_file($verifyScript) && is_file($php)) {
        $command = escapeshellarg($php) . ' ' . escapeshellarg($verifyScript) . ' 2>&1';
        $verifyOutput = trim((string) @shell_exec($command));
        $data = json_decode($verifyOutput, true);
        $verified = is_array($data) && ($data['ok'] ?? false) === true;
    }

    if (! $verified) {
        file_put_contents($journalPath, json_encode([
            'op' => 'rollback',
            'status' => 'recovery_required',
            'update_id' => $updateId,
            'reasons' => ['verify_failed: ' . mb_substr($verifyOutput, 0, 300)],
            'time' => time(),
        ], JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND | LOCK_EX);

        fwrite(STDERR, "ОШИБКА: файлы восстановлены, но установленный код не подтверждён проверкой. Режим обслуживания оставлен.\n");
        exit(2);
    }

    $down = $root . '/storage/framework/down';
    if (is_file($down)) {
        @unlink($down);
    }

    $markerDir = $root . '/storage/framework/updates';
    ensure_dir($markerDir);
    file_put_contents($journalPath, json_encode([
        'op' => 'emergency_recovery',
        'status' => 'done',
        'update_id' => $updateId,
        'verified' => $verifyOutput,
        'time' => time(),
    ], JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND | LOCK_EX);
    @file_put_contents(
        $markerDir . '/recovered-' . $updateId . '.json',
        json_encode(['update_id' => $updateId, 'recovered_at' => date('c')], JSON_UNESCAPED_UNICODE),
    );

    echo "OK: восстановлено обновление #{$updateId}, код проверен\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'ОШИБКА: ' . $e->getMessage() . "\n");
    exit(1);
}
