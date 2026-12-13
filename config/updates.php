<?php

declare(strict_types=1);

/*
 * One-click обновление системы (docs/ONE_CLICK_UPDATE.md).
 *
 * Всё, что решает «можно ли обновляться и откуда», лежит здесь, а не literals
 * по коду: лента, ключ проверки подписи, лимиты и политика бэкапа. Значения
 * осознанно консервативны: обновление кассовой системы — привилегированная
 * операция, и её параметры должны быть видимы в `artisan config:show updates`.
 */
return [
    /*
     * HTTPS-лента с манифестом релиза. Пусто — лента выключена, доступна только
     * ручная загрузка архива через админку.
     */
    'feed_url' => rtrim((string) env('NABILET_UPDATE_FEED_URL', 'https://github.com/fegerV/nabilet/releases/latest/download/manifest.json'), '/'),

    'channel' => (string) env('NABILET_UPDATE_CHANNEL', 'stable'),

    /*
     * Публичный ключ проверки подписи манифеста. В .env хранится base64 DER-ключа
     * или base64 PEM (допускается и готовый PEM с \n). Пустой ключ означает,
     * что подписанные лентой релизы НЕ принимаются — принимается только ручная
     * загрузка с проверкой sha256 из .sha256-файла.
     *
     * Ротация: во время перехода можно указать несколько доверенных ключей —
     * текущий (из `public_key` или первого элемента `public_keys`) и один-два
     * предыдущих. Подпись манифеста принимается, если её подтверждает ХОТЯ БЫ
     * ОДИН из них. После того как все установки получили новый ключ, старые
     * убираются из `public_keys`.
     */
    'public_key' => (string) env('NABILET_UPDATE_PUBLIC_KEY',
        is_file(__DIR__ . '/update-public.pem') ? file_get_contents(__DIR__ . '/update-public.pem') : ''),

    /*
     * Дополнительные доверенные публичные ключи для ротации. JSON-массив строк
     * (PEM или base64 DER) из `NABILET_UPDATE_PUBLIC_KEYS`. Не дублирует
     * `public_key`; вместе они образуют полный набор доверенных ключей.
     */
    'public_keys' => (function (): array {
        $raw = env('NABILET_UPDATE_PUBLIC_KEYS');
        if (! is_string($raw) || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode(trim($raw), true);

        return is_array($decoded)
            ? array_values(array_filter(array_map('strval', $decoded), static fn (string $v): bool => trim($v) !== ''))
            : [];
    })(),

    'timeout_seconds' => max(5, min(60, (int) env('NABILET_UPDATE_TIMEOUT', 15))),

    'max_bytes' => max(1024, (int) env('NABILET_UPDATE_MAX_BYTES', 64 * 1024 * 1024)),

    'max_unpacked_bytes' => max(1024, (int) env('NABILET_UPDATE_MAX_UNPACKED', 512 * 1024 * 1024)),

    'max_entries' => max(100, (int) env('NABILET_UPDATE_MAX_ENTRIES', 20000)),

    /*
     * Максимальный коэффициент сжатия ZIP (распакованный объём / размер архива).
     * Защита от zip bomb: обычный релиз сжимается в 5–20 раз, 250 — заведомо
     * аномалия. Малые архивы проверяются по абсолютному лимиту.
     */
    'max_compression_ratio' => max(20, (int) env('NABILET_UPDATE_MAX_RATIO', 250)),

    /*
     * Неподписанный пакет принимается только при явном true.
     *
     * Норма для production: пакет подписан ключом релиза (
     * NABILET_UPDATE_PRIVATE_KEY_PEM в CI, публичный ключ в config/update-public.pem
     * на каждом сервере). Без подписи штатный production-сценарий не должен
     * устанавливать пакет.
     *
     * Флаг существует только для:
     *   - чистых установок без настроенного ключа подписи,
     *   - разовой отладки на стенде.
     * После настройки подписи его нужно выключить.
     */
    'allow_unsigned' => filter_var(env('NABILET_UPDATE_ALLOW_UNSIGNED', false), FILTER_VALIDATE_BOOL),

    /*
     * Запас свободного места сверх расчётной потребности обновления, байты.
     * Нужен, чтобы сервер не оказался заполнен под 100 % после распаковки.
     */
    'disk_headroom_bytes' => max(0, (int) env('NABILET_UPDATE_DISK_HEADROOM', 64 * 1024 * 1024)),

    /*
     * Ограниченный web-driven runner: ускоряет шаги после подготовки, не
     * заменяя cron. Один HTTP-запрос выполняет не более одного шага и только
     * для статусов, где работа короткая (установка/миграции/проверка).
     */
    'web_runner_enabled' => filter_var(env('NABILET_UPDATE_WEB_RUNNER', true), FILTER_VALIDATE_BOOL),
    'web_runner_min_interval' => max(1, (int) env('NABILET_UPDATE_WEB_RUNNER_INTERVAL', 2)),

    /*
     * Предел выполнения одного шага в web-запросе. Браузер может закрыться,
     * поэтому шаг не отменяется (`ignore_user_abort`), а таймаут поднят выше
     * типового max_execution_time шаред-хостинга. Долгие миграции всё равно
     * подхватывает cron: `nabilet:update:tick` продолжает с записанного статуса.
     */
    'web_runner_time_limit' => max(30, min(300, (int) env('NABILET_UPDATE_WEB_RUNNER_TIME_LIMIT', 55))),

    'check_cache_key' => (string) env('NABILET_UPDATE_CHECK_CACHE_KEY', 'updates:feed:check'),

    'cache_ttl_seconds' => max(0, (int) env('NABILET_UPDATE_CHECK_CACHE_TTL', 900)),

    'keep_releases' => max(0, min(5, (int) env('NABILET_UPDATE_KEEP_RELEASES', 2))),

    /*
     * Автооткат кода, если после замены файлов обновление провалилось и сайт
     * остался в режиме обслуживания. Админка в этот момент недоступна, поэтому
     * ждать «кто-то нажмёт Откатить» нельзя. 0 отключает автооткат (для стендов,
     * где оператор сознательно чинит миграции вручную).
     */
    'auto_rollback_after_minutes' => max(0, (int) env('NABILET_UPDATE_AUTO_ROLLBACK_MINUTES', 10)),

    /*
     * Возраст блокировки шага, после которого её можно считать брошенной.
     * Должен быть больше типового времени swaps/миграций, иначе живая
     * операция потеряет лок посредине работы.
     */
    'lock_stale_minutes' => max(5, (int) env('NABILET_UPDATE_LOCK_STALE_MINUTES', 15)),

    /*
     * Максимальный возраст полной резервной копии. 26 часов признаны
     * неприемлемо долгим окном: за это время могли пройти новые продажи.
     */
    'backup_max_age_hours' => max(1, min(72, (int) env('NABILET_UPDATE_BACKUP_MAX_AGE_HOURS', 6))),

    /*
     * Без свежей full-копии обновление не стартует. Это не удобство, а единственный
     * способ вернуть билеты и деньги после неудачной миграции. Выключать можно
     * только на стенде, где нет данных клиентов.
     */
    'require_backup' => filter_var(env('NABILET_UPDATE_REQUIRE_BACKUP', true), FILTER_VALIDATE_BOOL),

    /*
     * Если Диск не подключён, делать полный бэкап локально в storage/app/backups.
     * Копия остаётся на том же сервере — это слабее 3-2-1, но лучше, чем
     * блокировать обновление вообще. false возвращает старое поведение.
     */
    'allow_local_backup' => filter_var(env('NABILET_UPDATE_ALLOW_LOCAL_BACKUP', true), FILTER_VALIDATE_BOOL),

    /*
     * Окно тишины перед подменой файлов и миграциями. Если за это время были
     * незавершённые платежи, возвраты или входящие вебхуки, обновление
     * останавливается до подмены: сайт продолжает работать на старой версии.
     * Значение 0 выключает ожидание и оставляет только предупреждения.
     */
    'checkpoint_quiet_minutes' => max(0, (int) env('NABILET_UPDATE_CHECKPOINT_QUIET_MINUTES', 5)),

    /* Сколько секунд ждать, пока воркеры отпустят выполняющиеся задачи. */
    'checkpoint_wait_seconds' => max(0, min(120, (int) env('NABILET_UPDATE_CHECKPOINT_WAIT', 20))),

    /*
     * Предельный срок остановки коммерческих записей. Отметка самоистекает,
     * чтобы упавший процесс не заблокировал продажи навсегда.
     */
    'quiesce_max_minutes' => max(1, min(120, (int) env('NABILET_UPDATE_QUIESCE_MINUTES', 20))),

    /*
     * Страховой снимок БД после остановки записей, привязанный к update_id.
     * Автоматически НЕ восстанавливается: после снятия блокировки в базе уже
     * есть новые заказы, и откат базы потерял бы их.
     */
    'db_snapshot_after_quiesce' => filter_var(env('NABILET_UPDATE_DB_SNAPSHOT', true), FILTER_VALIDATE_BOOL),

    /*
     * Пути, которые остаются доступны при остановке коммерческих записей:
     * админка обновления, вход, health и приём платёжных вебхуков. Вебхуки не
     * отбрасываются, а записываются — деньги не должны ждать конца обновления.
     */
    'quiesce_exempt_prefixes' => [
        'api/v1/admin/*',
        'api/v1/auth/login',
        'api/v1/auth/refresh',
        'api/v1/webhooks/*',
        'api/v1/payments/webhook*',
        'api/v1/payments/callback*',
        'up',
        'install',
        'install/*',
        'admin/updates',
    ],

    /*
     * Таймаут проверки установленного кода в отдельном PHP-процессе.
     * Именно этот процесс, а не текущий запрос, подтверждает версию после
     * подмены файлов и после отката.
     */
    'verify_process_timeout' => max(10, min(600, (int) env('NABILET_UPDATE_VERIFY_TIMEOUT', 120))),

    /*
     * Путь к PHP CLI. На шаред-хостинге PHP_BINARY у FPM указывает на fpm-бинарник,
     * поэтому проверку в новом процессе нужно запускать явным CLI-путём.
     * Пусто — определяется сам (PHP_BINARY в CLI, PHP_BINDIR/php в FPM).
     */
    'php_cli_binary' => (string) env('NABILET_PHP_CLI_BINARY', ''),

    /*
     * Каталоги, которые НЕ перезаписываются релизом. Список — единственный
     * источник правды для applier и preflight; добавление нового пользовательского
     * каталога делается здесь, а не в коде подмены.
     */
    'protected_paths' => [
        '.env',
        'storage',
        'bootstrap/cache',
        'public_html/.htaccess',
        'public_html/.user.ini',
        'public_html/favicon.svg',
        'public_html/robots.txt',
        'public_html/images',
        'public_html/storage',
    ],
];
