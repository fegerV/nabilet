<?php

declare(strict_types=1);

namespace Nabilet\Modules\Agent\Mcp\Tools\Diagnostic;

use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;

/**
 * Диагностический инструмент: проверка доступности MCP-сервера.
 *
 * Не требует OAuth, токенов и не имеет доступа к данным. Используется
 * исключительно чтобы убедиться, что endpoint доступен извне (ChatGPT).
 */
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
#[Name('ping')]
#[Description('Проверка доступности MCP-сервера. Возвращает {"pong":true}.')]
final class PingTool extends Tool
{
    public function handle(Request $request)
    {
        return Response::structured(['pong' => true]);
    }
}
