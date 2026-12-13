<?php

declare(strict_types=1);

/**
 * Проверка УСТАНОВЛЕННОГО кода в отдельном PHP-процессе.
 *
 * Запускается после подмены файлов и после отката. Отдельный процесс нужен
 * потому, что PHP, выполнивший `rename()` каталогов, всё ещё держит в памяти
 * классы прежней версии: проверка внутри того же запроса доказывает только то,
 * что старый код был загружен.
 *
 * Печатает один JSON-объект в stdout и завершается кодом 0 (даже при
 * неуспешной проверке): решение принимает вызывающая сторона по полю `ok`.
 *
 *   php scripts/verify-installed.php
 */

$root = dirname(__DIR__);
$result = ['ok' => false, 'version' => '', 'commit' => '', 'db' => false, 'error' => ''];

try {
    if (! is_file($root . '/vendor/autoload.php')) {
        throw new RuntimeException('нет vendor/autoload.php');
    }
    if (! is_file($root . '/bootstrap/app.php')) {
        throw new RuntimeException('нет bootstrap/app.php');
    }

    require $root . '/vendor/autoload.php';
    /** @var \Illuminate\Foundation\Application $app */
    $app = require $root . '/bootstrap/app.php';
    $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

    try {
        \Illuminate\Support\Facades\DB::select('SELECT 1');
        $result['db'] = true;
    } catch (\Throwable $e) {
        $result['error'] = 'БД недоступна: ' . $e->getMessage();
    }

    $identity = $app->make(\Nabilet\Modules\System\Services\InstalledRelease::class)->identity();
    $result['version'] = (string) ($identity['version'] ?? '');
    $result['commit'] = (string) ($identity['commit'] ?? '');

    $result['ok'] = $result['db'] && $result['version'] !== '';
} catch (\Throwable $e) {
    $result['error'] = $e->getMessage();
}

echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
exit(0);
