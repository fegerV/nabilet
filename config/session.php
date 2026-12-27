<?php

declare(strict_types=1);

return [

    'driver' => env('SESSION_DRIVER', 'database'),

    'lifetime' => (int) env('SESSION_LIFETIME', 120),

    'expire_on_close' => false,

    'encrypt' => false,

    'files' => storage_path('framework/sessions'),

    'connection' => env('SESSION_CONNECTION'),

    // NB: this schema's `sessions` table is the DOMAIN event-sessions table
    // (event_id, venue_id, hall_id, starts_at …), not Laravel's HTTP session
    // store. Pointing the session driver at it broke every web route (StartSession
    // failed to write → 500). The dedicated `web_sessions` table is created by
    // database/migrations/2026_10_12_000600_create_web_sessions_table.php.
    'table' => 'web_sessions',

    'store' => env('SESSION_STORE'),

    'lottery' => [2, 100],

    /*
     * The API is bearer-token based, so cookies matter only for the admin SPA
     * and the installer. `same_site=lax` plus `secure` in production keeps the
     * installer flow from leaking a session over plain HTTP.
     */
    'cookie' => env('SESSION_COOKIE', 'nabilet_session'),

    'path' => '/',

    'domain' => env('SESSION_DOMAIN'),

    // Cookie обязан быть Secure на любом HTTPS-стенде (production, staging,
    // pull-deploy), а не только при APP_ENV=production: иначе сессия OAuth и
    // XSRF-токен уходят по открытому HTTP. Явный SESSION_SECURE_COOKIE=true
    // всё ещё можно задать на http-стенде (loopback-тесты).
    'secure' => is_string(env('SESSION_SECURE_COOKIE')) && env('SESSION_SECURE_COOKIE') !== ''
        ? filter_var(env('SESSION_SECURE_COOKIE'), FILTER_VALIDATE_BOOL)
        : (env('APP_ENV') === 'production' || str_starts_with((string) env('APP_URL', ''), 'https://')),

    'http_only' => true,

    // OAuth consent переживает cross-site redirect из ChatGPT: `lax` отправляет
    // cookie на top-level GET, но не на встроенные запросы — это нужный баланс.
    // SameSite=None не нужен: форма согласия и login — same-origin POST, а
    // ChatGPT возвращается в браузер редиректом верхнего уровня (GET).
    'same_site' => env('SESSION_SAME_SITE', 'lax'),

    'partitioned' => false,

];
