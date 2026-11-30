<?php

use Laravel\Mcp\Facades\Mcp;
use Nabilet\Modules\Agent\Http\Middleware\EnsureAgentAbility;
use Nabilet\Modules\Agent\Mcp\NabiletAgentServer;
use Nabilet\Modules\OAuth\Http\Middleware\ResolveOAuthAccessToken;

/*
 * MCP-сервер внешнего ИИ-агента (модуль Agent).
 *
 * Полномочия, по слоям:
 *   ResolveOAuthAccessToken — OAuth 2.1 access token (mcp_at_*) превращается
 *                         в того же пользователя + «текущий токен» с abilities.
 *                         Sanctum PAT и api-guard Bearer не затрагиваются.
 *   auth:sanctum        — Bearer-токен Sanctum (PAT, ability `agent:read`);
 *                         сессионные cookie витрины/админки здесь не работают.
 *   EnsureAgentAbility  — токен обязан быть staff-токеном С ability
 *                         `agent:read`; PAT без неё отвечает 403 на любом
 *                         вызове, включая tools/list.
 *   throttle:60,1       — 60 вызовов в минуту на токен: MCP-клиент спокойно
 *                         укладывается, сканирующий перебор — нет.
 *
 * Транспорт — Streamable HTTP (POST /mcp), работает на shared hosting как
 * обычный web-маршрут, без долгоживущих процессов.
 *
 * Данные каждого инструмента ограничены организациями владельца токена
 * (`AgentScope`); инструменты объявлены read-only аннотациями.
 */
Mcp::web('/mcp', NabiletAgentServer::class)
    ->middleware([ResolveOAuthAccessToken::class, 'auth:sanctum', EnsureAgentAbility::class, 'throttle:60,1']);

// OAuth 2.1 machine endpoints: token/register/revoke живут в той же группе
// без CSRF (клиент не может получить Laravel CSRF-токен).
if (file_exists(__DIR__ . '/../app/Modules/OAuth/routes/oauth.php')) {
    require __DIR__ . '/../app/Modules/OAuth/routes/oauth.php';
}
