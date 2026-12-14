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
 * Диагностический инструмент: текущее время сервера.
 *
 * Не требует OAuth, возвращает только время (и часовой пояс) — ни данных,
 * ни секретов. Помогает отличить проблему сети от проблемы приложения.
 */
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
#[Name('get_server_time')]
#[Description('Текущее время и часовой пояс сервера. Без данных и секретов.')]
final class GetServerTimeTool extends Tool
{
    public function handle(Request $request)
    {
        return Response::structured([
            'server_time' => now()->toIso8601String(),
            'timezone' => date_default_timezone_get(),
        ]);
    }
}
