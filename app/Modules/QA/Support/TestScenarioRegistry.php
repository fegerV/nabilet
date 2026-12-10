<?php

declare(strict_types=1);

namespace Nabilet\Modules\QA\Support;

/**
 * Реестр заранее определённых тестовых сценариев.
 *
 * Сценарии делятся на два режима:
 *
 *   - `diagnostics` — проверки без изменения коммерческих данных. Разрешены
 *     в production (только чтение).
 *   - `sandbox` — функциональные тесты с изменением данных. Разрешены ТОЛЬКО
 *     в изолированном окружении (`NABILET_QA_SANDBOX=true` + отдельная БД
 *     `qa_sandbox`); в противном случае запуск отклоняется кодом
 *     `SANDBOX_NOT_CONFIGURED`.
 *
 * Идентификаторы фиксированы и являются частью контракта MCP: агент не может
 * передать произвольный сценарий, PHP, SQL или путь.
 */
final class TestScenarioRegistry
{
    public const MODE_DIAGNOSTICS = 'diagnostics';
    public const MODE_SANDBOX = 'sandbox';

    /**
     * @return array<string, array{title: string, description: string, mode: string, mutates: bool, steps: list<string>}>
     */
    public static function all(): array
    {
        return [
            'diagnostics.homepage' => [
                'title' => 'Главная страница',
                'description' => 'SPA-оболочка отдаётся с HTTP 200 и содержит #app.',
                'mode' => self::MODE_DIAGNOSTICS,
                'mutates' => false,
                'steps' => ['GET /', 'проверка статуса', 'наличие #app'],
            ],
            'diagnostics.api_health' => [
                'title' => 'Здоровье API',
                'description' => '/api/v1/health отвечает ok и версией.',
                'mode' => self::MODE_DIAGNOSTICS,
                'mutates' => false,
                'steps' => ['GET /api/v1/health', 'проверка JSON'],
            ],
            'diagnostics.database_invariants' => [
                'title' => 'Инварианты базы',
                'description' => 'Таблицы, миграции и триггеры схемы на месте.',
                'mode' => self::MODE_DIAGNOSTICS,
                'mutates' => false,
                'steps' => ['число таблиц', 'применённые миграции', 'триггеры схемы зала'],
            ],
            'diagnostics.scheduler_heartbeat' => [
                'title' => 'Планировщик',
                'description' => 'Heartbeat планировщика свежий (cron настроен).',
                'mode' => self::MODE_DIAGNOSTICS,
                'mutates' => false,
                'steps' => ['чтение маркера tick', 'свежесть за 3 минуты'],
            ],
            'diagnostics.backup_recent' => [
                'title' => 'Свежая резервная копия',
                'description' => 'Существует недавняя локальная копия.',
                'mode' => self::MODE_DIAGNOSTICS,
                'mutates' => false,
                'steps' => ['поиск копий', 'давность'],
            ],
            'diagnostics.frontend_assets' => [
                'title' => 'Собранные ассеты',
                'description' => 'Каталог ассетов содержит JS и CSS.',
                'mode' => self::MODE_DIAGNOSTICS,
                'mutates' => false,
                'steps' => ['public_html/assets', 'dist/assets'],
            ],
            'diagnostics.storage_writable' => [
                'title' => 'Права на запись',
                'description' => 'storage/, storage/app/public и bootstrap/cache доступны для записи.',
                'mode' => self::MODE_DIAGNOSTICS,
                'mutates' => false,
                'steps' => ['storage', 'storage/app/public', 'bootstrap/cache'],
            ],
            'sandbox.ticket_purchase' => [
                'title' => 'Покупка билета (sandbox)',
                'description' => 'Мероприятие → зал → схема → сеанс → заказ → оплата → билет → QR → повторный скан.',
                'mode' => self::MODE_SANDBOX,
                'mutates' => true,
                'steps' => ['seed данных sandbox', 'заказ', 'оплата', 'выпуск билета', 'проверка QR', 'проход по билету', 'повторный скан'],
            ],
            'sandbox.event_crud' => [
                'title' => 'Мероприятие (sandbox)',
                'description' => 'Создание мероприятия моделью приложения и проверка читаемости.',
                'mode' => self::MODE_SANDBOX,
                'mutates' => true,
                'steps' => ['seed данных', 'создание мероприятия', 'чтение мероприятия'],
            ],
            'sandbox.queue_roundtrip' => [
                'title' => 'Очередь (sandbox)',
                'description' => 'Задача проходит через очередь и исполняется.',
                'mode' => self::MODE_SANDBOX,
                'mutates' => true,
                'steps' => ['постановка задачи', 'исполнение'],
            ],
            'sandbox.backup_create_verify' => [
                'title' => 'Резервная копия (sandbox)',
                'description' => 'Создание локальной копии и её проверка в изолированной БД.',
                'mode' => self::MODE_SANDBOX,
                'mutates' => true,
                'steps' => ['локальная копия', 'проверка копии'],
            ],
        ];
    }

    public static function get(string $id): ?array
    {
        return self::all()[$id] ?? null;
    }

    public static function exists(string $id): bool
    {
        return array_key_exists($id, self::all());
    }

    public static function mode(string $id): ?string
    {
        return self::get($id)['mode'] ?? null;
    }

    /** @return list<string> */
    public static function ids(?string $mode = null): array
    {
        $ids = [];
        foreach (self::all() as $id => $scenario) {
            if ($mode === null || $scenario['mode'] === $mode) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    public static function mutates(string $id): bool
    {
        return (bool) (self::get($id)['mutates'] ?? false);
    }
}
