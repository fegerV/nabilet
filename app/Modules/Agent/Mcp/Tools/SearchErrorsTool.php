<?php

declare(strict_types=1);

namespace Nabilet\Modules\Agent\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Nabilet\Modules\Agent\Services\AgentDiagnostics;
use Nabilet\Modules\Agent\Support\AgentCapabilities;

#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
#[Name('search_errors')]
#[Description('Поиск ошибок по подстроке, уровню и лимиту (только обезличенные сообщения).')]
final class SearchErrorsTool extends Tool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->description('Подстрока в сообщении ошибки.')->default(''),
            'level' => $schema->string()->description('Уровень: DEBUG|INFO|WARNING|ERROR|CRITICAL|ALERT|EMERGENCY.')->default(''),
            'limit' => $schema->integer()->description('Сколько записей вернуть (1..50).')->default(20),
        ];
    }

    public function handle(Request $request)
    {
        $validated = $request->validate([
            'query' => ['sometimes', 'string', 'max:200'],
            'level' => ['sometimes', 'string', 'max:20'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);

        if (! AgentCapabilities::has($request->user(), AgentCapabilities::SYSTEM_READ)) {
            return Response::error('Для системной диагностики нужна способность agent:system:read.');
        }
        if (! \Nabilet\Modules\Core\Users\Support\StaffRole::isPlatformAdmin($request->user())) {
            return Response::error('Системная диагностика доступна только системному администратору.');
        }

        $report = app(AgentDiagnostics::class)->searchErrors(
            (string) ($validated['query'] ?? ''),
            (string) ($validated['level'] ?? ''),
            (int) ($validated['limit'] ?? 20),
        );

        return Response::structured(['section' => 'searchErrors', 'data' => $report]);
    }
}
