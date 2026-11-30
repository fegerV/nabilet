<?php

declare(strict_types=1);

/**
 * Однотренний вход для планировщика на TimeWeb.
 *
 * В панели хостинга «Cron» просят только «Путь до файла» и интерпретатор PHP —
 * передать аргумент `schedule:run` через UI нельзя. Этот файл лежит ВНЕ
 * DocumentRoot (в корне сайта, рядом с artisan) и вызывает ровно одну команду.
 *
 * Задача в TimeWeb:
 *   Интерпретатор: Сценарий PHP 8.4
 *   Путь до файла: /home/c/ce99429/DarAgent/cron.php
 *   Расписание: каждую минуту (* * * * * *)
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

// Никаких пользовательских аргументов: cron запускает только schedule:run.
$_SERVER['argv'] = ['artisan', 'schedule:run'];
$_SERVER['argc'] = 2;

require __DIR__ . '/artisan';
