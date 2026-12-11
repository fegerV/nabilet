<?php

declare(strict_types=1);

namespace Nabilet\Modules\Agent\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Nabilet\Core\Errors\NotFoundError;
use Symfony\Component\HttpFoundation\Response;
use Nabilet\Modules\Agent\Support\AgentSettings;

/**
 * Пропускает запрос только если диагностический MCP-режим включён.
 *
 * Режим включается в админке и автоматически отключается через 60 минут.
 * Пока выключен — /mcp-test отвечает 404, чтобы не светить публичный
 * endpoint без аутентификации.
 */
final class EnsureDiagnosticMcpEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! AgentSettings::diagnosticMcpEnabled()) {
            throw new NotFoundError('DiagnosticMcpRoute');
        }

        return $next($request);
    }
}
