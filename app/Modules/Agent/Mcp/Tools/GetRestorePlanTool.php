<?php

declare(strict_types=1);

namespace Nabilet\Modules\Agent\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Nabilet\Modules\Agent\Services\AgentDiagnostics;
use Nabilet\Modules\Agent\Support\AgentCapabilities;
use Nabilet\Modules\Core\Users\Support\StaffRole;

/**
 * План восстановления — только чтение и подготовка, БЕЗ исполнения.
 *
 * Восстановление необратимо заменяет данные, поэтому агент не выполняет его
 * сам: инструмент возвращает шаги, проверки, предупреждения и ссылку для
 * подтверждения человеком в админке (`requires_human_confirmation=true`).
 */
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
#[Name('get_restore_plan')]
#[Description('План восстановления из локальной копии: проверки, шаги, предупреждения и ссылка на подтверждение человеком. Ничего не исполняет.')]
final class GetRestorePlanTool extends Tool
{
    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'file' => $schema->string()->description('Имя локальной копии из list_backups.'),
            'target' => $schema->string()->description('Что восстанавливать: full, database или files.'),
        ];
    }

    // Return type deliberately omitted: Response factories are not `Response`.
    public function handle(Request $request)
    {
        $v = $request->validate([
            'file' => ['required', 'string', 'max:255'],
            'target' => ['required', 'string', 'in:full,database,files'],
        ]);

        if (! AgentCapabilities::has($request->user(), AgentCapabilities::SYSTEM_READ)) {
            return Response::error(
                'Для планирования восстановления нужна способность agent:system:read. '
                . 'Перевыпустите токен в разделе «ИИ-агент».'
            );
        }
        if (! StaffRole::isPlatformAdmin($request->user())) {
            return Response::error(
                'Планирование восстановления доступно только системному администратору '
                . '(NABILET_PLATFORM_ADMINS).'
            );
        }

        $plan = app(AgentDiagnostics::class)->restorePlan((string) $v['file'], (string) $v['target']);

        return Response::structured($plan);
    }
}
