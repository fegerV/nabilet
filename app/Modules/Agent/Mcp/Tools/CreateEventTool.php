<?php

declare(strict_types=1);

namespace Nabilet\Modules\Agent\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Nabilet\Modules\Agent\Mcp\Tools\Concerns\PreparesAgentAction;
use Nabilet\Modules\Agent\Support\AgentCapabilities;

/**
 * Подготовка черновика мероприятия.
 *
 * НЕ публикует и НЕ открывает продажи: статус всегда draft, а публикация —
 * отдельный переход с проверками (EventPublicationPolicy). Агент не может
 * выставить проверенное решение заочно.
 */
#[Name('create_event')]
#[Description('Подготовить черновик мероприятия (афиша/описание/площадка/дата/схема). Требует одобрения человека; публикацию не выполняет.')]
final class CreateEventTool extends Tool
{
    use PreparesAgentAction;

    public function schema(JsonSchema $schema): array
    {
        return [
            'title' => $schema->string()->description('Название мероприятия.'),
            'venue_id' => $schema->string()->description('ID или public_id площадки из search_venues/search_halls.'),
            'venue_public_id' => $schema->string()->description('Публичный ID площадки (алиас venue_id).'),
            'starts_at' => $schema->string()->description('Дата и время начала в формате YYYY-MM-DD HH:MM:SS.'),
            'schema_version_id' => $schema->string()->description('ID или public_id опубликованной версии схемы из get_hall_schema.'),
            'schema_version_public_id' => $schema->string()->description('Публичный ID версии схемы (алиас schema_version_id).'),
            'slug' => $schema->string()->description('Необязательный латинский адрес страницы; если пусто — из названия.'),
            'description' => $schema->string()->description('Полное описание для витрины.'),
            'short_description' => $schema->string()->description('Краткое описание.'),
            'ends_at' => $schema->string()->description('Окончание (не ранее начала).'),
            'timezone' => $schema->string()->description('Часовой пояс, например Asia/Yekaterinburg.'),
            'poster' => $schema->string()->description('URL афиши, загруженной через медиатеку админки.'),
            'age_limit' => $schema->string()->description('Возрастное ограничение.'),
            'duration_minutes' => $schema->integer()->description('Длительность в минутах.'),
            'organization_id' => $schema->integer()->description('Организация, если у токена их несколько.'),
        ];
    }

    // Return type deliberately omitted: Response::structured() returns ResponseFactory.
    public function handle(Request $request)
    {
        $v = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'venue_id' => ['sometimes'],
            'venue_public_id' => ['sometimes', 'string', 'max:64'],
            'starts_at' => ['required', 'string'],
            'schema_version_id' => ['sometimes'],
            'schema_version_public_id' => ['sometimes', 'string', 'max:64'],
            'slug' => ['nullable', 'string'],
            'description' => ['nullable', 'string'],
            'short_description' => ['nullable', 'string'],
            'ends_at' => ['nullable', 'string'],
            'timezone' => ['nullable', 'string'],
            'poster' => ['nullable', 'string'],
            'age_limit' => ['nullable', 'string'],
            'duration_minutes' => ['nullable', 'integer'],
            'organization_id' => ['nullable', 'integer'],
        ]);

        if (empty($v['venue_id']) && empty($v['venue_public_id'])) {
            return Response::error('Укажите venue_id или venue_public_id площадки из search_venues/search_halls.');
        }
        if (empty($v['schema_version_id']) && empty($v['schema_version_public_id'])) {
            return Response::error('Укажите schema_version_id или schema_version_public_id из get_hall_schema.');
        }

        // Reject conflicting identifiers explicitly.
        if (isset($v['venue_id'], $v['venue_public_id']) && (string) $v['venue_id'] !== (string) $v['venue_public_id']) {
            return Response::error('Конфликтующие идентификаторы площадки: укажите только один.');
        }
        if (isset($v['schema_version_id'], $v['schema_version_public_id']) && (string) $v['schema_version_id'] !== (string) $v['schema_version_public_id']) {
            return Response::error('Конфликтующие идентификаторы версии схемы: укажите только один.');
        }

        // Normalize aliases into canonical keys for the action payload.
        if (isset($v['venue_public_id']) && ! isset($v['venue_id'])) {
            $v['venue_id'] = $v['venue_public_id'];
        }
        if (isset($v['schema_version_public_id']) && ! isset($v['schema_version_id'])) {
            $v['schema_version_id'] = $v['schema_version_public_id'];
        }
        unset($v['venue_public_id'], $v['schema_version_public_id']);

        $venueLabel = is_scalar($v['venue_id']) ? (string) $v['venue_id'] : '?';

        return $this->stage(
            $request,
            'create_event',
            AgentCapabilities::EVENTS_WRITE,
            $v,
            sprintf('Создать черновик «%s» на площадке %s, начало %s', $v['title'], $venueLabel, $v['starts_at']),
        );
    }
}
