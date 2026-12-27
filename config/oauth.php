<?php

declare(strict_types=1);

/*
 * OAuth 2.1 для MCP-сервера (MCP Authorization, RFC 8414/8707/9207/9728/7591).
 *
 * Всё, что решает «как долго живёт токен и откуда берутся публичные адреса»,
 * лежит здесь. Публичные URL НЕ хардкодятся: они всегда строятся из
 * config('app.url') — корректно настроенный APP_URL установки является
 * единственным источником истины (CRM на любом домене, не только daragent.ru).
 */
return [
    'enabled' => filter_var(env('NABILET_OAUTH_ENABLED', true), FILTER_VALIDATE_BOOL),

    // Переключатели advertise-уровня. Выключаются в админке, если конкретный
    // механизм регистрации клиента на этой установке работает ненадёжно.
    'cimd_enabled' => filter_var(env('NABILET_OAUTH_CIMD_ENABLED', true), FILTER_VALIDATE_BOOL),
    'dcr_enabled' => filter_var(env('NABILET_OAUTH_DCR_ENABLED', true), FILTER_VALIDATE_BOOL),

    // CIMD и JWKS требуют публичного DNS и cURL с закреплением проверенного IP.
    // При недоступности безопасного транспорта используйте DCR/регистрацию клиента.

    // Короткоживущий access token. MCP-сессия не должна зависеть от
    // бессрочного PAT — обновление идёт через refresh token.
    'access_token_ttl_seconds' => max(60, min(3600, (int) env('NABILET_OAUTH_ACCESS_TTL', 900))),

    // Refresh token живёт дольше и вращается при каждом обмене.
    'refresh_token_ttl_seconds' => max(3600, min(30 * 86400, (int) env('NABILET_OAUTH_REFRESH_TTL', 14 * 86400))),

    // Authorization code — одноразовый и очень короткоживущий (OAuth 2.1 §4.1.2).
    'authorization_code_ttl_seconds' => max(30, min(300, (int) env('NABILET_OAUTH_CODE_TTL', 60))),

    // Сколько живёт подтверждённое согласие пользователя для того же клиента.
    'consent_ttl_seconds' => max(3600, min(365 * 86400, (int) env('NABILET_OAUTH_CONSENT_TTL', 30 * 86400))),

    // CIMD-документ client_id — внешний HTTPS URL; кешируем, но не бесконечно.
    'cimd_cache_seconds' => max(60, min(86400, (int) env('NABILET_OAUTH_CIMD_CACHE', 3600))),
    'cimd_timeout_seconds' => max(2, min(15, (int) env('NABILET_OAUTH_CIMD_TIMEOUT', 5))),
    'cimd_max_bytes' => max(1024, min(65536, (int) env('NABILET_OAUTH_CIMD_MAX_BYTES', 16384))),

    // JWKS клиента (private_key_jwt) загружается тем же защищённым
    // загрузчиком, что и CIMD-документ: лимит размера и таймаут.
    'jwks_timeout_seconds' => max(2, min(15, (int) env('NABILET_OAUTH_JWKS_TIMEOUT', 5))),
    'jwks_max_bytes' => max(1024, min(262144, (int) env('NABILET_OAUTH_JWKS_MAX_BYTES', 65536))),

    'max_redirect_uris' => max(1, min(20, (int) env('NABILET_OAUTH_MAX_REDIRECT_URIS', 5))),
    // Меньше, чем поддерживается scopes, нельзя: ChatGPT запрашивает широкий
    // набор. Ограничение остаётся защитой от мусорных запросов.
    'max_scopes' => 32,

    // TTL серверной транзакции согласия (pending/authenticated).
    'authorization_request_ttl_seconds' => max(120, min(3600, (int) env('NABILET_OAUTH_REQUEST_TTL', 600))),

    // Префикс токенов: по нему /mcp отличает OAuth-токен от Sanctum PAT и
    // от api-guard Bearer-сессии, не ломая обратную совместимость.
    'access_token_prefix' => 'mcp_at_',
    'refresh_token_prefix' => 'mcp_rt_',
];
