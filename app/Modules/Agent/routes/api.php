<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Nabilet\Modules\Agent\Http\Controllers\Admin\AgentAdminController;
use Nabilet\Modules\Agent\Http\Controllers\AgentRestController;
use Nabilet\Modules\Agent\Http\Middleware\EnsureAgentAbility;

/*
 * Управление ИИ-агентом из админки.
 *
 * Раньше токен можно было выпустить только `php artisan` — на шаред-хостинге
 * терминала нет, и подключить агента было невозможно. Эти пути работают под
 * обычной админской сессией (auth:api + admin); организация берётся из
 * членства пользователя, а plaintext токена отдаётся один раз в create/rotate.
 *
 * `/mcp` (MCP-трафик самого агента) живёт в routes/ai.php под auth:sanctum —
 * эти два канала намеренно разные: человек управляет доступом, агент им пользуется.
 */
Route::prefix('admin/agent')->middleware(['auth:api', 'admin'])->group(function (): void {
    Route::get('connection', [AgentAdminController::class, 'connection']);
    Route::get('connection-extras', [AgentAdminController::class, 'connectionExtras']);
    Route::get('readiness', [AgentAdminController::class, 'readiness']);
    Route::get('oauth-overview', [AgentAdminController::class, 'oauthOverview']);
    Route::get('diagnostic-report', [AgentAdminController::class, 'diagnosticReport']);
    Route::post('diagnostic-toggle', [AgentAdminController::class, 'setDiagnostic']);
    Route::get('tokens', [AgentAdminController::class, 'tokens']);
    Route::post('tokens', [AgentAdminController::class, 'issueToken']);
    Route::delete('tokens/{token}', [AgentAdminController::class, 'revokeToken'])->whereNumber('token');
    Route::post('tokens/{token}/rotate', [AgentAdminController::class, 'rotateToken'])->whereNumber('token');

    Route::get('actions', [AgentAdminController::class, 'pendingActions']);
    Route::post('actions/{action}/approve', [AgentAdminController::class, 'approve'])->whereNumber('action');
    Route::post('actions/{action}/reject', [AgentAdminController::class, 'reject'])->whereNumber('action');
});

/*
 * REST-API ИИ-агента для GPT Actions. Все эндпоинты работают под
 * персональным API-токеном (Sanctum PAT) в заголовке Authorization: Bearer,
 * с теми же agent:* способностями, что и MCP. Создание события, публикация
 * схемы и возврат только Г ОТЯТ действие; исполнение — после одобрения
 * человеком в админке через /actions/{publicId}/confirm.
 */
Route::prefix('agent')->middleware(['auth:sanctum', EnsureAgentAbility::class, 'throttle:agent-rest'])->group(function (): void {
    Route::get('ping', [AgentRestController::class, 'ping']);
    Route::get('server-time', [AgentRestController::class, 'serverTime']);
    Route::get('tools', [AgentRestController::class, 'tools']);
    Route::get('events', [AgentRestController::class, 'events']);
    Route::get('orders', [AgentRestController::class, 'orders']);
    Route::get('sales-summary', [AgentRestController::class, 'salesSummary']);
    Route::post('actions/refund', [AgentRestController::class, 'prepareRefund']);
    Route::post('actions/publish-schema', [AgentRestController::class, 'preparePublishSchema']);
    Route::post('actions/create-event', [AgentRestController::class, 'prepareCreateEvent']);
    Route::post('actions/{publicId}/confirm', [AgentRestController::class, 'confirmAction']);
    Route::get('openapi.json', [AgentRestController::class, 'openapi']);
});
