<?php

declare(strict_types=1);

namespace Nabilet\Modules\Agent\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Nabilet\Core\Errors\NotFoundError;
use Nabilet\Core\Errors\ValidationError;
use Nabilet\Modules\Agent\Mcp\NabiletAgentServer;
use Nabilet\Modules\Agent\Models\AgentAction;
use Nabilet\Modules\Agent\Services\AgentActionService;
use Nabilet\Modules\Agent\Support\AgentCapabilities;
use Nabilet\Modules\Agent\Support\AgentScope;
use Nabilet\Modules\Events\Domain\EventStatus;
use Nabilet\Modules\Events\Models\Event;
use Nabilet\Modules\Orders\StateMachines\OrderStateMachine;

/**
 * REST-API ИИ-агента, совместимое с GPT Actions (OpenAPI + Bearer-токен).
 *
 * Аутентификация — персональный API-токен Sanctum (`Authorization: Bearer`),
 * способности — те же agent:* scopes, что и у MCP. Данные ограничены
 * организациями владельца токена (AgentScope). Опасные операции (создание
 * события, публикация схемы, возврат) только ПОДГОТАВЛИВАЮТ действие; его
 * исполняет человек в админке, затем агент вызывает confirm.
 */
final class AgentRestController extends Controller
{
    public function __construct(private readonly AgentActionService $actions)
    {
    }

    public function ping(Request $request): JsonResponse
    {
        return response()->json(['data' => ['pong' => true]]);
    }

    public function serverTime(Request $request): JsonResponse
    {
        return response()->json(['data' => [
            'server_time' => now()->toIso8601String(),
            'timezone' => date_default_timezone_get(),
        ]]);
    }

    /**
     * Список инструментов, доступных токену (выводится по способностям).
     */
    public function tools(Request $request): JsonResponse
    {
        $user = $request->user();
        $property = new \ReflectionProperty(NabiletAgentServer::class, 'tools');
        /** @var array<int, class-string> $classes */
        $classes = $property->getDefaultValue();
        $tools = [];

        foreach ($classes as $class) {
            if (! is_string($class) || ! class_exists($class)) {
                continue;
            }
            $capability = $this->requiredCapability($class);
            if ($capability === null || AgentCapabilities::has($user, $capability)) {
                $instance = new $class();
                $tools[] = [
                    'name' => $instance->name(),
                    'description' => $instance->description(),
                    'capability' => $capability,
                ];
            }
        }

        return response()->json(['data' => ['tools' => $tools]]);
    }

    public function events(Request $request): JsonResponse
    {
        $this->assertCapability($request, AgentCapabilities::READ);
        $scope = AgentScope::resolve($request->user());
        if ($scope === null) {
            return response()->json(['data' => ['count' => 0, 'events' => []]]);
        }

        $limit = min(100, max(1, (int) $request->query('limit', '20')));
        $query = trim((string) $request->query('query', ''));
        $status = (string) $request->query('status', '');

        $events = $scope->run(function (array $orgIds) use ($limit, $query, $status) {
            $builder = Event::query()
                ->whereIn('organization_id', $orgIds)
                ->orderByDesc('updated_at')
                ->limit($limit)
                ->select(['public_id', 'title', 'slug', 'status', 'updated_at']);

            if ($query !== '') {
                $builder->where('title', 'like', '%'.str_replace(['%', '_'], ['\\%', '\\_'], $query).'%');
            }
            if ($status !== '' && in_array($status, EventStatus::all(), true)) {
                $builder->where('status', $status);
            }

            return $builder->get()->map(fn ($event): array => [
                'public_id' => (string) $event->public_id,
                'title' => (string) $event->title,
                'slug' => (string) $event->slug,
                'status' => (string) $event->status,
                'updated_at' => (string) $event->updated_at?->toISOString(),
            ])->all();
        });

        return response()->json(['data' => ['count' => count($events), 'events' => $events]]);
    }

    public function orders(Request $request): JsonResponse
    {
        $this->assertCapability($request, AgentCapabilities::READ);
        $scope = AgentScope::resolve($request->user());
        if ($scope === null) {
            return response()->json(['data' => ['count' => 0, 'orders' => []]]);
        }

        $limit = min(100, max(1, (int) $request->query('limit', '20')));

        $orders = $scope->run(function (array $orgIds) use ($limit) {
            return DB::table('orders')
                ->whereIn('organization_id', $orgIds)
                ->orderByDesc('updated_at')
                ->limit($limit)
                ->get(['public_id', 'order_number', 'status', 'total_amount', 'currency', 'updated_at'])
                ->map(fn ($o): array => [
                    'public_id' => (string) $o->public_id,
                    'number' => (string) $o->order_number,
                    'status' => (string) $o->status,
                    'total_minor' => (int) $o->total_amount,
                    'currency' => (string) $o->currency,
                    'updated_at' => (string) $o->updated_at,
                ])
                ->all();
        });

        return response()->json(['data' => ['count' => count($orders), 'orders' => $orders]]);
    }

    public function salesSummary(Request $request): JsonResponse
    {
        $this->assertCapability($request, AgentCapabilities::READ);
        $scope = AgentScope::resolve($request->user());
        if ($scope === null) {
            return response()->json(['data' => ['count' => 0]]);
        }

        $rows = $scope->run(function (array $orgIds) {
            return DB::table('orders')
                ->whereIn('organization_id', $orgIds)
                ->where('status', OrderStateMachine::PAID)
                ->selectRaw(
                    'DATE(paid_at) as day, COUNT(*) as orders, SUM(total_amount) as revenue_minor'
                )
                ->groupBy('day')
                ->orderByDesc('day')
                ->limit(30)
                ->get();
        });

        return response()->json(['data' => [
            'count' => $rows->count(),
            'daily' => $rows->map(fn ($r): array => [
                'date' => (string) $r->day,
                'orders' => (int) $r->orders,
                'revenue_minor' => (int) $r->revenue_minor,
            ])->all(),
        ]]);
    }

    public function prepareRefund(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'order_public_id' => ['required', 'string', 'max:26'],
            'amount' => ['nullable', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:500'],
            'organization_id' => ['nullable', 'integer'],
        ]);

        $amount = isset($validated['amount'])
            ? ' на сумму '.$validated['amount'].' минорных единиц'
            : ' (полный возврат)';

        return $this->stage(
            $request,
            'refund',
            AgentCapabilities::REFUNDS_WRITE,
            $validated,
            sprintf('Вернуть по заказу %s%s. Причина: %s', $validated['order_public_id'], $amount, $validated['reason'] ?? 'не указана'),
        );
    }

    public function preparePublishSchema(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'hall_id' => ['required', 'integer'],
            'organization_id' => ['nullable', 'integer'],
        ]);

        return $this->stage(
            $request,
            'publish_schema',
            AgentCapabilities::SCHEMAS_PUBLISH,
            $validated,
            'Опубликовать текущую схему зала #'.$validated['hall_id'],
        );
    }

    public function prepareCreateEvent(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'organization_id' => ['nullable', 'integer'],
        ]);

        return $this->stage(
            $request,
            'create_event',
            AgentCapabilities::EVENTS_WRITE,
            $validated,
            'Создать черновик мероприятия «'.$validated['title'].'»',
        );
    }

    public function confirmAction(Request $request, string $publicId): JsonResponse
    {
        $this->assertCapability($request, AgentCapabilities::ACTIONS_CONFIRM);
        $scope = AgentScope::resolve($request->user());
        if ($scope === null) {
            throw new NotFoundError('AgentAction', $publicId);
        }

        $action = AgentAction::query()->where('public_id', $publicId)->first();
        if ($action === null || ! in_array((int) $action->organization_id, $scope->organizationIds, true)) {
            throw new NotFoundError('AgentAction', $publicId);
        }

        try {
            $result = $this->actions->execute($action, (object) $request->user());
        } catch (ValidationError $e) {
            throw $e;
        }

        return response()->json(['data' => [
            'action_public_id' => $publicId,
            'status' => $action->status,
            'result' => $result,
        ]]);
    }

    public function openapi(Request $request): JsonResponse
    {
        $server = url('/api/v1/agent');
        $tag = 'ИИ-агент (GPT Actions)';

        return response()->json([
            'openapi' => '3.0.3',
            'info' => [
                'title' => 'NABILET Agent REST API',
                'version' => '1.0.0',
                'description' => 'REST-интерфейс ИИ-агента. Все запросы требуют персонального API-токена в заголовке Authorization: Bearer <токен>. Опасные операции возвращают action_public_id и исполняются только после одобрения администратором.',
            ],
            'servers' => [['url' => $server]],
            'paths' => [
                '/ping' => ['get' => $this->op('ping', 'Проверка доступности.')],
                '/server-time' => ['get' => $this->op('serverTime', 'Текущее время сервера.')],
                '/tools' => ['get' => $this->op('tools', 'Список инструментов, доступных токену.')],
                '/events' => ['get' => $this->op('events', 'Список событий организации (read-only).')],
                '/orders' => ['get' => $this->op('orders', 'Список заказов организации (read-only).')],
                '/sales-summary' => ['get' => $this->op('salesSummary', 'Сводка продаж за последние 30 дней (read-only).')],
                '/actions/refund' => ['post' => $this->op('prepareRefund', 'Подготовить возврат (требует одобрения администратора).')],
                '/actions/publish-schema' => ['post' => $this->op('preparePublishSchema', 'Подготовить публикацию схемы зала (требует одобрения).')],
                '/actions/create-event' => ['post' => $this->op('prepareCreateEvent', 'Подготовить создание мероприятия (требует одобрения).')],
                '/actions/{publicId}/confirm' => ['post' => $this->op('confirmAction', 'Исполнить одобренное действие.')],
            ],
            'components' => [
                'securitySchemes' => [
                    'BearerAuth' => ['type' => 'http', 'scheme' => 'bearer', 'bearerFormat' => 'token'],
                ],
            ],
            'security' => [['BearerAuth' => []]],
        ]);
    }

    /** @return array<string, mixed> */
    private function op(string $operationId, string $summary): array
    {
        return [
            'summary' => $summary,
            'operationId' => $operationId,
            'security' => [['BearerAuth' => []]],
            'responses' => [
                '200' => ['description' => 'Успешно'],
                '401' => ['description' => 'Не авторизован'],
                '403' => ['description' => 'Недостаточно scope'],
                '429' => ['description' => 'Слишком много запросов'],
            ],
        ];
    }

    /** @param array<string, mixed> $payload */
    private function stage(Request $request, string $action, string $capability, array $payload, string $summary): JsonResponse
    {
        try {
            $pending = $this->actions->prepare(
                $request->user(),
                $action,
                $capability,
                $payload,
                $summary,
                isset($payload['organization_id']) ? (int) $payload['organization_id'] : null,
            );
        } catch (ValidationError $e) {
            throw $e;
        }

        return response()->json(['data' => [
            'status' => 'pending_approval',
            'action_public_id' => $pending->public_id,
            'action' => $pending->action,
            'summary' => $pending->summary,
            'expires_at' => $pending->expires_at?->toIso8601String(),
            'next_step' => 'Администратор должен одобрить действие в админке. Затем вызовите /actions/{publicId}/confirm.',
        ]], 202);
    }

    private function assertCapability(Request $request, string $capability): void
    {
        if (! AgentCapabilities::has($request->user(), $capability)) {
            throw \Nabilet\Core\Errors\AuthError::forbidden($capability);
        }
    }

    private function requiredCapability(string $class): ?string
    {
        $capabilities = AgentCapabilities::class;

        if (is_subclass_of($class, \Nabilet\Modules\Agent\Mcp\Tools\DiagnosticsTool::class)) {
            $method = new \ReflectionMethod($class, 'section');
            $section = (string) $method->invoke(new $class());
            return in_array($section, ['applicationVersion', 'apiCapabilities'], true)
                ? $capabilities::READ
                : $capabilities::SYSTEM_READ;
        }
        if (is_subclass_of($class, \Nabilet\Modules\Agent\Mcp\Tools\ContentTool::class)) {
            return $capabilities::CONTENT_READ;
        }
        if (is_subclass_of($class, \Nabilet\Modules\Agent\Mcp\Tools\PrepareContentTool::class)) {
            return $capabilities::CONTENT_WRITE;
        }

        return match ($class) {
            \Nabilet\Modules\Agent\Mcp\Tools\SalesSummaryTool::class,
            \Nabilet\Modules\Agent\Mcp\Tools\SearchEventsTool::class,
            \Nabilet\Modules\Agent\Mcp\Tools\GetEventTool::class,
            \Nabilet\Modules\Agent\Mcp\Tools\SearchOrdersTool::class,
            \Nabilet\Modules\Agent\Mcp\Tools\GetOrderTool::class => $capabilities::READ,
            \Nabilet\Modules\Agent\Mcp\Tools\CreateEventTool::class => $capabilities::EVENTS_WRITE,
            \Nabilet\Modules\Agent\Mcp\Tools\PublishSchemaTool::class => $capabilities::SCHEMAS_PUBLISH,
            \Nabilet\Modules\Agent\Mcp\Tools\RefundTool::class => $capabilities::REFUNDS_WRITE,
            \Nabilet\Modules\Agent\Mcp\Tools\ConfirmAgentActionTool::class => $capabilities::ACTIONS_CONFIRM,
            default => null,
        };
    }
}
