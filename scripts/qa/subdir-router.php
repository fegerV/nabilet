<?php

declare(strict_types=1);

/**
 * Роутер для теста установки NABILET в подкаталог (/nabilet/).
 *
 *   php -S 127.0.0.1:8090 -t <docroot> <docroot>/router.php
 *   QA_SUBDIR_APP_ROOT=<extracted-site>  (каталог с public_html/)
 *
 * Имитирует .htaccess внутри /nabilet/public_html: запрещает dotfiles и
 * системные каталоги, отдаёт реальные файлы, остальное — во фронт-контроллер.
 * Ключевой момент: переписываем SCRIPT_NAME в /nabilet/index.php, чтобы
 * Laravel вычислил baseUrl='/nabilet' и отдал <base href="/nabilet/">,
 * /nabilet/api/v1/* и корректные SPA-маршруты.
 */
$prefix = '/nabilet';
$appRoot = rtrim(str_replace('\\', '/', (string) (getenv('QA_SUBDIR_APP_ROOT') ?: '')), '/');
if ($appRoot === '' || ! is_dir($appRoot . '/public_html')) {
    http_response_code(500);
    exit('QA_SUBDIR_APP_ROOT must point to the extracted site root');
}

$uriPath = rawurldecode((string) (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/'));
if ($uriPath !== $prefix && ! str_starts_with($uriPath, $prefix . '/')) {
    http_response_code(404);
    exit('Not found');
}
$path = substr($uriPath, strlen($prefix)) ?: '/';

$segment = str_starts_with($path, '.') || str_contains($path, '/.');
$isWellKnown = preg_match('#^/\.well-known/oauth-(protected-resource|authorization-server)(/.*)?$#', $path) === 1;
if ($segment && ! $isWellKnown) {
    http_response_code(403);
    exit('Forbidden');
}
if (preg_match('#^/(app|bootstrap|config|database|lang|public|resources|routes|dist|vendor)(/|$)#', $path) === 1) {
    http_response_code(403);
    exit('Forbidden');
}

$publicRoot = $appRoot . '/public_html';
$storageRoot = realpath($appRoot . '/storage/app/public') ?: '';
$file = realpath($publicRoot . $path);
$allowed = is_file($file) && str_starts_with($file, $publicRoot);
if (! $allowed && str_starts_with($path, '/storage/') && $storageRoot !== '') {
    $candidate = realpath($appRoot . '/storage/app/public/' . substr($path, strlen('/storage/')));
    if (is_file($candidate) && str_starts_with($candidate, $storageRoot)) {
        $file = $candidate;
        $allowed = true;
    }
}
if ($path !== '/' && $allowed) {
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    $mime = match ($ext) {
        'js', 'mjs' => 'application/javascript',
        'css' => 'text/css',
        'json', 'webmanifest' => 'application/json',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'jpg', 'jpeg' => 'image/jpeg',
        'ico' => 'image/x-icon',
        'txt' => 'text/plain; charset=utf-8',
        'html' => 'text/html; charset=utf-8',
        'php' => null,
        default => 'application/octet-stream',
    };
    if ($mime === null) {
        // PHP-файл из public_html не отдаём как статику — только через index.php.
        $_SERVER['SCRIPT_NAME'] = $prefix . '/index.php';
        $_SERVER['SCRIPT_FILENAME'] = $publicRoot . '/index.php';
        require $publicRoot . '/index.php';
        exit;
    }
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . (string) filesize($file));
    readfile($file);
    exit;
}

$_SERVER['SCRIPT_NAME'] = $prefix . '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $publicRoot . '/index.php';
require $publicRoot . '/index.php';
