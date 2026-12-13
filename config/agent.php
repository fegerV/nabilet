<?php

declare(strict_types=1);

/*
 * Настройки ИИ-агента (модуль Agent).
 *
 * Значения по умолчанию для свежей установки. Реальные переключатели
 * хранятся в таблице agent_settings и меняются из админки без доступа к
 * серверу (значения из БД перекрывают эти дефолты — см. AgentSettings).
 */
return [
    // Диагностический MCP-режим (/mcp-test) без OAuth и токенов.
    // По умолчанию выключен; включается в админке и автоматически отключается
    // через 60 минут.
    'diagnostic_mcp_enabled' => filter_var(env('NABILET_AGENT_DIAGNOSTIC_MCP', false), FILTER_VALIDATE_BOOL),

    // Диагностический MCP: лимит запросов в минуту (IP).
    'diagnostic_mcp_rate_limit' => max(1, (int) env('NABILET_AGENT_DIAGNOSTIC_RATE', 30)),

    // REST-API для GPT Actions: лимит запросов в минуту на токен.
    'rest_api_rate_limit' => max(1, (int) env('NABILET_AGENT_REST_RATE', 60)),

    // Сколько секунд живёт сгенерированная OpenAPI-схема (служебная).
    'openapi_cache_seconds' => max(60, (int) env('NABILET_AGENT_OPENAPI_CACHE', 3600)),
];
