<?php

declare(strict_types=1);

namespace Nabilet\Modules\QA\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Nabilet\Modules\Agent\Support\AgentCapabilities;

/**
 * База MCP-инструментов центра тестирования.
 *
 * Полномочия отдельные и узкие:
 *   - listing/чтение статусов — `agent:tests:read`;
 *   - запуск/отмена/очистка — `agent:tests:run`.
 *
 * Агент не может передавать произвольные сценарии, SQL, shell или пути:
 * параметры типизированы, а сценарии берутся только из реестра.
 */
abstract class QATool extends Tool
{
    /** Способность, требуемая для вызова. */
    abstract public static function neededCapability(): string;

    /** Типизированная схема аргументов инструмента. */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    public function handle(Request $request)
    {
        if (! AgentCapabilities::has($request->user(), static::neededCapability())) {
            return Response::error(
                'Недостаточно полномочий: нужна способность ' . static::neededCapability()
                . '. Перевыпустите токен в разделе «ИИ-агент».'
            );
        }
        if (! \Nabilet\Modules\Core\Users\Support\StaffRole::isPlatformAdmin($request->user())) {
            return Response::error('Инструменты тестирования доступны только системному администратору.');
        }

        return $this->doHandle($request);
    }

    abstract protected function doHandle(Request $request): mixed;
}
