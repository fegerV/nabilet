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
use Laravel\Mcp\Enums\ProtocolVersion;

/**
 * Диагностический инструмент: версия протокола MCP.
 *
 * Не требует OAuth, возвращает лишь версию протокола, используемую сервером.
 */
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
#[Name('get_mcp_protocol_version')]
#[Description('Версия протокола MCP, поддерживаемая сервером.')]
final class GetMcpProtocolVersionTool extends Tool
{
    public function handle(Request $request)
    {
        return Response::structured([
            'protocol_version' => ProtocolVersion::LATEST->value,
        ]);
    }
}
