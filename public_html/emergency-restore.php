<?php

declare(strict_types=1);

/**
 * Независимый аварийный интерфейс восстановления.
 *
 * Работает БЕЗ Laravel, vendor и базы данных: только PHP + ZipArchive. Его
 * можно открыть по прямому URL, когда основное приложение не запускается
 * (повреждён vendor, битые файлы, неудачное обновление, режим обслуживания).
 *
 * Что умеет:
 *   - показать состояние последних локальных резервных копий;
 *   - восстановить ФАЙЛЫ/медиа (storage_public) из локального ZIP-архива;
 *   - для восстановления БД — показать понятное объяснение ограничений и
 *     требование наличия `mysql` CLI либо перехода в мастер восстановления
 *     (когда Laravel доступен).
 *
 * Безопасность:
 *   - только файловое хранилище (никакого Laravel/БД);
 *   - имя архива и путь строго валидируются (без обхода каталогов);
 *   - извлечение защищено от ZIP Slip (повторная проверка путей);
 *   - никакой автозагрузки исполняемых файлов из архива;
 *   - интерфейс по умолчанию выключен и включается файлом-маркером
 *     `storage/framework/backups/emergency.enable` (не постоянный endpoint).
 */

$root = dirname(__DIR__);
$backupDir = $root . '/storage/app/backups';
$marker = $root . '/storage/framework/backups/emergency.enable';
$keyFile = $root . '/storage/framework/backups/emergency.key.json';

/**
 * Отключить аварийный режим (маркер + ключ).
 * Формат emergency.key.json совпадает с App\Modules\Backups\Services\
 * EmergencyAccess: хранится только SHA-256 ключа и метка expires_at.
 */
function emergency_disable(string $marker, string $keyFile): void
{
    @unlink($marker);
    @unlink($keyFile);
}

/** @return array{hash:string,expires_at:int}|null */
function emergency_key_state(string $marker, string $keyFile): ?array
{
    if (! is_file($marker) || ! is_file($keyFile)) {
        return null;
    }
    $data = json_decode((string) file_get_contents($keyFile), true);
    if (! is_array($data) || ! isset($data['hash'], $data['expires_at'])) {
        emergency_disable($marker, $keyFile);

        return null;
    }
    if ((int) $data['expires_at'] <= time()) {
        emergency_disable($marker, $keyFile);

        return null;
    }

    return ['hash' => (string) $data['hash'], 'expires_at' => (int) $data['expires_at']];
}

function emergency_key_valid(string $marker, string $keyFile, string $key): bool
{
    $state = emergency_key_state($marker, $keyFile);
    if ($state === null || $key === '') {
        return false;
    }

    return hash_equals($state['hash'], hash('sha256', $key));
}

/** Найти корень по artisan. */
function emergency_root(string $dir): ?string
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

function emergency_safe_name(string $name): bool
{
    return $name !== '' && $name === basename($name) && preg_match('/^[A-Za-z0-9._-]+$/', $name) === 1;
}

function emergency_list_backups(string $dir): array
{
    $out = [];
    if (! is_dir($dir)) {
        return $out;
    }
    foreach (glob($dir . '/*') ?: [] as $path) {
        if (! is_file($path)) {
            continue;
        }
        $name = basename($path);
        $out[] = [
            'name' => $name,
            'size' => filesize($path),
            'modified_at' => filemtime($path),
        ];
    }
    usort($out, static fn (array $a, array $b): int => $b['modified_at'] <=> $a['modified_at']);

    return $out;
}

function emergency_delete_tree(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }
    foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $e) {
        $p = $dir . '/' . $e;
        is_dir($p) ? emergency_delete_tree($p) : @unlink($p);
    }
    @rmdir($dir);
}

/** Восстановить файлы (storage_public) из локального ZIP. */
function emergency_restore_files(string $root, string $backupDir, string $name): array
{
    $zipPath = $backupDir . '/' . $name;
    if (! is_file($zipPath)) {
        return ['ok' => false, 'error' => 'Архив не найден'];
    }

    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) {
        return ['ok' => false, 'error' => 'Не удалось открыть ZIP'];
    }

    $stage = sys_get_temp_dir() . '/nabilet-emergency-' . bin2hex(random_bytes(6));
    if (! mkdir($stage, 0775, true) && ! is_dir($stage)) {
        $zip->close();

        return ['ok' => false, 'error' => 'Не удалось создать временный каталог'];
    }

    $prefix = 'storage_public/';
    $restored = 0;
    try {
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = (string) $zip->getNameIndex($i);
            if (! str_starts_with($entry, $prefix)) {
                continue;
            }
            $relative = substr($entry, strlen($prefix));
            if ($relative === '' || str_starts_with($relative, '/') || str_contains($relative, '..')) {
                throw new RuntimeException('Недопустимый путь в архиве: '.$entry);
            }
            $target = $stage . '/' . $relative;
            if (substr($entry, -1) === '/') {
                if (! is_dir($target) && ! mkdir($target, 0775, true)) {
                    throw new RuntimeException('Не удалось создать каталог: '.$target);
                }
                continue;
            }
            $dir = dirname($target);
            if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
                throw new RuntimeException('Не удалось создать каталог: '.$dir);
            }
            $data = $zip->getFromIndex($i);
            if ($data === false || file_put_contents($target, $data) === false) {
                throw new RuntimeException('Не удалось восстановить файл: '.$relative);
            }
            $restored++;
        }
    } finally {
        $zip->close();
    }

    $dest = $root . '/storage/app/public';
    if (! is_dir($dest) && ! mkdir($dest, 0775, true) && ! is_dir($dest)) {
        emergency_delete_tree($stage);

        return ['ok' => false, 'error' => 'Не удалось создать каталог storage/app/public'];
    }

    // Очистить текущее содержимое и заменить восстановленным.
    foreach (array_diff(scandir($dest) ?: [], ['.', '..']) as $e) {
        $p = $dest . '/' . $e;
        is_dir($p) ? emergency_delete_tree($p) : @unlink($p);
    }
    foreach (array_diff(scandir($stage) ?: [], ['.', '..']) as $e) {
        $src = $stage . '/' . $e;
        $dst = $dest . '/' . $e;
        if (is_dir($src)) {
            // Прямое копирование (без symlink).
            if (! rename($src, $dst)) {
                emergency_delete_tree($stage);

                return ['ok' => false, 'error' => 'Не удалось применить восстановление'];
            }
        } else {
            if (! copy($src, $dst)) {
                emergency_delete_tree($stage);

                return ['ok' => false, 'error' => 'Не удалось применить восстановление'];
            }
        }
    }
    emergency_delete_tree($stage);

    return ['ok' => true, 'restored_files' => $restored];
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = (string) ($_GET['action'] ?? '');
$providedKey = (string) ($_POST['key'] ?? $_GET['key'] ?? '');

// Режим выключен или ключ истёк — 404 (неотличимо от отсутствия страницы).
if (emergency_key_state($marker, $keyFile) === null) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Emergency restore interface is disabled.\n";
    exit;
}

// Ключ неверный/отсутствует — 403 без доступа к данным и без подсказок.
if (! emergency_key_valid($marker, $keyFile, $providedKey)) {
    http_response_code(403);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    ?><!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Доступ закрыт — Nabilet</title></head>
<body style="margin:0;background:#0b1020;color:#e8ecf7;font:16px/1.55 system-ui,-apple-system,'Segoe UI',Roboto,sans-serif">
<div style="max-width:520px;margin:60px auto;padding:0 20px">
  <h1 style="font-size:20px;margin:0 0 8px">Доступ закрыт</h1>
  <p style="color:#a9b4cf;margin:0">
    Аварийный интерфейс включён, но одноразовый ключ не передан или неверен.
    Откройте ссылку с ключом из админки («Бэкапы → Аварийное восстановление»).
  </p>
  <form method="get" style="margin-top:16px;display:flex;gap:8px">
    <input type="password" name="key" autocomplete="off" placeholder="Одноразовый ключ"
           style="flex:1;padding:9px 12px;border-radius:10px;border:1px solid #253050;background:#121a30;color:#e8ecf7">
    <button type="submit" style="background:#4f7cff;color:#fff;border:0;border-radius:10px;padding:9px 16px;cursor:pointer">Войти</button>
  </form>
</div>
</body></html><?php
    exit;
}

// POST-обработка восстановления файлов.
if ($method === 'POST' && $action === 'restore-files') {
    $name = (string) ($_POST['file'] ?? '');
    if (! emergency_safe_name($name)) {
        http_response_code(422);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'Некорректное имя архива']);
        exit;
    }

    $result = emergency_restore_files($root, $backupDir, $name);
    // Успешное восстановление закрывает доступ автоматически.
    if (($result['ok'] ?? false) === true) {
        emergency_disable($marker, $keyFile);
    }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($result, JSON_UNESCAPED_UNICODE);
    exit;
}

$backups = emergency_list_backups($backupDir);
$mysqlAvailable = function_exists('exec') && str_contains((string) @shell_exec('command -v mysql 2>/dev/null'), 'mysql');

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
http_response_code(200);
?>
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Аварийное восстановление — Nabilet</title>
<style>
  :root { color-scheme: dark; }
  body { margin:0; background:#0b1020; color:#e8ecf7; font:16px/1.55 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif; }
  .wrap { max-width:760px; margin:0 auto; padding:28px 20px 60px; }
  h1 { font-size:22px; margin:0 0 6px; }
  .sub { color:#a9b4cf; margin:0 0 24px; }
  .card { background:#121a30; border:1px solid #253050; border-radius:16px; padding:20px; margin-bottom:16px; }
  .card h2 { font-size:16px; margin:0 0 12px; }
  table { width:100%; border-collapse:collapse; font-size:13px; }
  th,td { text-align:left; padding:8px 10px; border-bottom:1px solid #1d2742; }
  th { color:#8390ad; font-weight:500; }
  code { font-family:ui-monospace,monospace; background:#0d1430; padding:1px 6px; border-radius:6px; }
  .warn { border:1px solid #7a3b3b; background:#2a1417; color:#ffb4b4; padding:10px 14px; border-radius:12px; margin-top:8px; font-size:14px; }
  .ok { border:1px solid #3b7a5b; background:#14281c; color:#a4e3c0; padding:10px 14px; border-radius:12px; margin-top:8px; font-size:14px; }
  button,input { font:inherit; }
  button { background:#4f7cff; color:#fff; border:0; border-radius:10px; padding:9px 16px; cursor:pointer; }
  button:hover { background:#3f68e0; }
  .mono { font-family:ui-monospace,monospace; }
  .dimmer { color:#8390ad; font-size:13px; }
  a { color:#8fb0ff; }
</style>
</head>
<body>
<div class="wrap">
  <h1>Аварийное восстановление</h1>
  <p class="sub">Независимый интерфейс — работает без Laravel, vendor и базы данных.</p>

  <div class="card">
    <h2>Локальные резервные копии (<?= count($backups) ?>)</h2>
    <?php if ($backups === []): ?>
      <p class="dimmer">Резервных копий в storage/app/backups нет.</p>
    <?php else: ?>
      <table>
        <tr><th>Имя</th><th>Размер</th><th>Дата</th><th></th></tr>
        <?php foreach ($backups as $b): ?>
          <tr>
            <td class="mono"><?= htmlspecialchars($b['name']) ?></td>
            <td><?= number_format($b['size']) ?> Б</td>
            <td><?= date('Y-m-d H:i', (int) $b['modified_at']) ?></td>
            <td>
              <form method="post" style="margin:0" onsubmit="return confirm('Восстановить файлы из этой копии? Текущие медиа будут заменены.');">
                <input type="hidden" name="action" value="restore-files">
                <input type="hidden" name="file" value="<?= htmlspecialchars($b['name']) ?>">
                <button type="submit">Восстановить файлы</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
      </table>
    <?php endif; ?>
    <p class="dimmer" style="margin-top:12px">
      Восстановление файлов заменяет <code>storage/app/public</code> содержимым <code>storage_public/</code> из архива.
    </p>
  </div>

  <div class="card">
    <h2>Восстановление базы данных</h2>
    <?php if ($mysqlAvailable): ?>
      <p class="dimmer">
        CLI-утилита <code>mysql</code> обнаружена. Для наката БД из дампа используйте:
      </p>
      <p class="dimmer">
        Проверьте дамп командой <code>bash database/backup/restore.sh &lt;дамп.sql&gt; --verify-only</code>,
        создайте страховочную копию БД и накатывайте дамп через
        <code>bash database/backup/restore.sh &lt;дамп.sql&gt; --force</code>.
        Полный архив <code>full_*.zip</code> требует сначала извлечь <code>database.sql</code>.
        Пошаговая инструкция: <code>docs/EMERGENCY-RESTORE.md</code>. Либо запустите мастер
        восстановления из админки, когда Laravel доступен.
      </p>
    <?php else: ?>
      <div class="warn">
        CLI-утилита <code>mysql</code> не обнаружена. На этом хостинге полное восстановление БД
        из интерфейса невозможно: импорт дампа требует наличия <code>mysql</code> либо рабочего
        приложения. Перейдите в «Бэкапы → Восстановление» (когда Nabilet доступен) или
        восстановите БД средствами хостинга. Файлы и медиа можно вернуть здесь.
      </div>
    <?php endif; ?>
  </div>

  <div class="card">
    <h2>Справка</h2>
    <p class="dimmer">
      Этот интерфейс включён файлом <code>storage/framework/backups/emergency.enable</code>.
      После завершения восстановления удалите маркер, чтобы отключить доступ.
    </p>
  </div>
</div>
</body>
</html>
