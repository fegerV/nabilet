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

    /*
     * Максимальный возраст метки планировщика (`nabilet:update:tick`).
     * 180 секунд — дефолт для минутного крона. При интервале крона 5 минут
     * (Timeweb, виртуальный хостинг) значение обязано быть больше интервала,
     * иначе предполётная проверка всегда считает планировщик «мёртвым».
     */
    'heartbeat_max_age_seconds' => max(60, (int) env('NABILET_UPDATE_HEARTBEAT_MAX_AGE', 180)),

    /*
     * Интервал крона `artisan schedule:run` на этом хостинге (секунды).
     * Владелец «как часто просыпается планировщик»: `HostingReadiness` сверяет
     * его с `heartbeat_max_age_seconds`. На виртуальном хостинге крон не
     * ежеминутный (Timeweb — 5 минут), а `UpdatePreflight` считает протухшую
     * метку БЛОКИРУЮЩЕЙ проблемой: если допустимый возраст меньше интервала,
     * обновление не применится никогда, хотя крон работает.
     */
    'cron_interval_seconds' => max(60, (int) env('NABILET_UPDATE_CRON_INTERVAL_SECONDS', 60)),

    /*
     * Список разрешённых хостов скачивания архива (защита от SSRF и от
     * перенаправления на чужой сервер). Пустой список — только требование HTTPS.
     *
     * GitHub отдаёт ассеты релиза через перенаправление: `github.com` →
     * `objects.githubusercontent.com` (старые ассеты) либо
     * `release-assets.githubusercontent.com` (новые). Оба обязаны быть в списке,
     * иначе `on_redirect` отклонит легитимное скачивание.
     */
    'allowed_download_hosts' => (function (): array {
        $raw = env('NABILET_UPDATE_ALLOWED_HOSTS', 'github.com,objects.githubusercontent.com,release-assets.githubusercontent.com,api.github.com');
        if (! is_string($raw)) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn (string $h): string => strtolower(trim($h)),
            explode(',', $raw),
        ), static fn (string $h): bool => $h !== ''));
    })(),

    /*
     * HTTPS Pull Deploy: автоматическая подтяжка подписанных обновлений канала
     * сайта по крону, без входящего SSH. Включается только осознанно.
     */
    'pull_enabled' => filter_var(env('NABILET_UPDATE_PULL_ENABLED', false), FILTER_VALIDATE_BOOL),

    /*
     * Бюджет времени одного запуска `nabilet:update:pull` (секунды). Команда
     * только проверяет и ставит обновление в очередь; скачивание, распаковка и
     * миграции выполняет `nabilet:update:tick` отдельными процессами.
     */
    'pull_max_run_seconds' => max(10, min(300, (int) env('NABILET_UPDATE_PULL_MAX_RUN_SECONDS', 50))),

    'max_bytes' => max(1024, (int) env('NABILET_UPDATE_MAX_BYTES', 64 * 1024 * 1024)),

    'max_unpacked_bytes' => max(1024, (int) env('NABILET_UPDATE_MAX_UNPACKED', 512 * 1024 * 1024)),

    'max_entries' => max(100, (int) env('NABILET_UPDATE_MAX_ENTRIES', 20000)),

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
     * Возраст последнего изменения активного обновления, после которого
     * диагностика считает его зависшим: причина появляется в админском
     * статусе и MCP-диагностике, а тик пишет предупреждение в канал `alerts`.
     */
    'stuck_after_minutes' => max(1, (int) env('NABILET_UPDATE_STUCK_AFTER_MINUTES', 15)),

    /*
     * Корень сайта, каталоги которого заменяет UpdateApplier. null — base_path().
     * Отдельный шов для интеграционных тестов полного обновления, чтобы они
     * не подменяли файлы реального рабочего каталога.
     */
    'site_root' => null,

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
