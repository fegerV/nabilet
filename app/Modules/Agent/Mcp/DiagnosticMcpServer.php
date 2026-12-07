<?php

declare(strict_types=1);

namespace Nabilet\Modules\Agent\Mcp;

use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;
use Nabilet\Modules\Agent\Mcp\Tools\Diagnostic\GetMcpProtocolVersionTool;
use Nabilet\Modules\Agent\Mcp\Tools\Diagnostic\GetServerTimeTool;
use Nabilet\Modules\Agent\Mcp\Tools\Diagnostic\PingTool;

/**
 * Диагностический MCP-сервер (`/mcp-test`) без OAuth и токенов.
 *
 * Назначение: проверить доступность MCP из ChatGPT и исключить OAuth из
 * диагностического процесса. Доступен только когда в админке включён режим
 * «Диагностический MCP»; автоотключение через 60 минут.
 *
 * БЕЗОПАСНОСТЬ: сервер отдаёт только три безобидных инструмента (ping,
 * get_server_time, get_mcp_protocol_version). Никакого доступа к данным
 * организаций, заказам, клиентам, настройкам и операциям записи.
 */
#[Name('nabilet-agent-diagnostic')]
#[Version('1.0.0')]
#[Instructions(
    'Диагностический MCP-сервер NABILET. Доступен без токенов и используется '
    .'только для проверки доступности MCP из ChatGPT. Инструменты: ping, '
    .'get_server_time, get_mcp_protocol_version. Данные организаций, заказы, '
    .'клиенты и настройки недоступны.'
)]
final class DiagnosticMcpServer extends Server
{
    /** @var array<int, class-string<\Laravel\Mcp\Server\Tool>> */
    protected array $tools = [
        PingTool::class,
        GetServerTimeTool::class,
        GetMcpProtocolVersionTool::class,
    ];
}
