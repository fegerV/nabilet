<?php

declare(strict_types=1);

/**
 * Standalone maintenance/status page.
 *
 * This file boots nothing: no Laravel, no vendor, no database. It only reads the
 * durable update state written by the scheduler, so it keeps answering even
 * while the application code is being replaced or the database is unavailable.
 * It is copied to public_html on every release and can be opened directly at
 * /maintenance.php.
 */
$root = dirname(__DIR__);
$updates = $root . '/storage/app/updates';
$heartbeat = $root . '/storage/framework/updates/tick.marker';

$state = null;
$stateFile = null;
foreach (glob($updates . '/*/state.json') ?: [] as $candidate) {
    if (! is_file($candidate)) {
        continue;
    }
    if ($stateFile === null || filemtime($candidate) > filemtime($stateFile)) {
        $stateFile = $candidate;
    }
}
if ($stateFile !== null) {
    $decoded = json_decode((string) @file_get_contents($stateFile), true);
    if (is_array($decoded)) {
        $state = $decoded;
    }
}

$status = is_array($state) && is_string($state['status'] ?? null) ? $state['status'] : 'unknown';
$labels = [
    'preparing' => 'Подготовка',
    'ready' => 'Готово к установке',
    'applying' => 'Замена файлов',
    'migrating' => 'Обновление базы данных',
    'verifying' => 'Проверка сайта',
    'done' => 'Обновление завершено',
    'failed' => 'Обновление остановлено',
    'failed_after_swap' => 'Требуется восстановление',
    'rolling_back' => 'Откат',
    'rolled_back' => 'Откат завершён',
    'cancelled' => 'Отменено',
    'unknown' => 'Нет активного обновления',
];
$progress = [
    'preparing' => 15, 'ready' => 30, 'applying' => 45, 'migrating' => 60,
    'verifying' => 80, 'done' => 100, 'failed' => 100, 'failed_after_swap' => 100,
    'rolling_back' => 50, 'rolled_back' => 100, 'cancelled' => 100,
];
$schedulerFresh = is_file($heartbeat) && (time() - (int) filemtime($heartbeat)) < 300;
$stateAge = $stateFile !== null ? max(0, time() - (int) @filemtime($stateFile)) : null;
$activeStatuses = ['preparing', 'ready', 'applying', 'migrating', 'verifying', 'rolling_back'];
$stuck = in_array($status, $activeStatuses, true)
    && (! $schedulerFresh || ($stateAge !== null && $stateAge > 900));
$payload = [
    'status' => $status,
    'label' => $labels[$status] ?? $labels['unknown'],
    'progress' => $progress[$status] ?? 0,
    'step' => is_array($state) && is_string($state['step'] ?? null) ? $state['step'] : null,
    'target_version' => is_array($state) && is_string($state['target_version'] ?? null) ? $state['target_version'] : null,
    'scheduler_fresh' => $schedulerFresh,
    'state_age_seconds' => $stateAge,
    'stuck' => $stuck,
    'checked_at' => gmdate('c'),
];

if (($_GET['format'] ?? '') === 'json') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$failed = in_array($status, ['failed', 'failed_after_swap'], true);
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
http_response_code($failed ? 503 : 200);
?>
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta http-equiv="refresh" content="10">
<title><?= htmlspecialchars($payload['label'], ENT_QUOTES, 'UTF-8') ?> — Nabilet</title>
<style>
  :root { color-scheme: dark; }
  body { margin:0; min-height:100vh; display:grid; place-items:center; background:#0b1020; color:#e8ecf7;
         font:16px/1.55 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif; }
  main { width:min(560px,92vw); padding:28px; border:1px solid #253050; border-radius:18px; background:#121a30; }
  h1 { margin:0 0 6px; font-size:22px; }
  p { margin:8px 0; color:#a9b4cf; }
  .bar { height:10px; margin:18px 0 10px; border-radius:999px; background:#1d2742; overflow:hidden; }
  .bar span { display:block; height:100%; width:<?= (int) $payload['progress'] ?>%; background:linear-gradient(90deg,#4f7cff,#59d2a4); }
  .meta { display:flex; flex-wrap:wrap; gap:8px 18px; font-size:13px; color:#8390ad; }
  .warn { margin-top:16px; padding:12px 14px; border:1px solid #7a3b3b; border-radius:12px; background:#2a1417; color:#ffb4b4; }
  a { color:#8fb0ff; }
  code { font-family:ui-monospace,SFMono-Regular,Menlo,monospace; }
</style>
</head>
<body>
<main>
  <h1><?= htmlspecialchars($payload['label'], ENT_QUOTES, 'UTF-8') ?></h1>
  <p>Сайт временно недоступен во время обновления. Страница обновляется автоматически; закрывать браузер не нужно.</p>
  <div class="bar"><span></span></div>
  <div class="meta">
    <?php if ($payload['target_version'] !== null): ?><span>Версия: <code><?= htmlspecialchars($payload['target_version'], ENT_QUOTES, 'UTF-8') ?></code></span><?php endif; ?>
    <?php if ($payload['step'] !== null): ?><span>Шаг: <code><?= htmlspecialchars($payload['step'], ENT_QUOTES, 'UTF-8') ?></code></span><?php endif; ?>
    <span>Планировщик: <?= $schedulerFresh ? 'работает' : 'нет отметки' ?></span>
  </div>
  <?php if ($failed): ?>
    <div class="warn">Автоматическое обновление остановлено. Не пытайтесь запускать его повторно: администратору нужно проверить журнал и при необходимости выполнить аварийный откат.</div>
  <?php elseif ($stuck): ?>
    <div class="warn">Обновление не продвигается: планировщик давно не отмечался или шаг не меняется. Проверьте cron и журнал обновления.</div>
  <?php elseif (!$schedulerFresh): ?>
    <div class="warn">Планировщик давно не отмечался. Если прогресс не меняется, проверьте задание cron.</div>
  <?php endif; ?>
  <p style="margin-top:18px"><a href="/maintenance.php">Обновить сейчас</a> · <a href="/maintenance.php?format=json">Состояние</a></p>
</main>
</body>
</html>
