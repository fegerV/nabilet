<?php

declare(strict_types=1);

namespace Nabilet\Modules\QA\Services;

use Illuminate\Support\Facades\DB;

/**
 * Владелец правил удаления синтетических данных staging-QA.
 *
 * Раньше всё это жило в `CleanupSyntheticCommand`, и любой второй вход
 * (админский API, планировщик) обязан был бы скопировать тело метода. Здесь
 * правило одно: и команда, и HTTP-эндпоинт, и крон вызывают его.
 *
 * Безопасность (fail-closed):
 *   - запрещено в `APP_ENV=production`;
 *   - кандидаты — только организации, имя которых строго совпадает с
 *     `QA Staging <10+ цифр>` или `QA Staging qa-probe-<10+ цифр>`;
 *   - без штампа удаляются только организации старше `--older-than-hours`
 *     (по умолчанию 24 ч), чтобы не задеть текущий активный прогон;
 *   - все ID дочерних строк собираются ИСКЛЮЧИТЕЛЬНО из выбранной синтетической
 *     организации (по графу FK от `events`/`venues`/`orders`/`organizations`);
 *     порядок удаления соблюдает `ON DELETE RESTRICT` из `migrations.sql`;
 *   - всё в одной транзакции: любая ошибка откатывает удаление целиком.
 *
 * В схеме только 18 таблиц имеют `organization_id`; остальные связаны через
 * родительский ID, поэтому сборка ID идёт по графу FK, а не одним предикатом.
 * Не запускает миграции, не трогает реальные организации и их данные.
 */
final class SyntheticDataCleaner
{
    /** Таблицы с organization_id, удаляемые напрямую по organization_id=$orgId. */
    private const ORG_SCOPED_TABLES = [
        'user_organization',
        'user_roles',
        'api_keys',
        'audit_logs',
        'embed_domains',
        'storefront_settings',
        'checkin_devices',
        'pages',
        'webhooks',
        'media_assets',
        'offline_bundles',
        'promo_codes',
        'ab_experiments',
        'ticket_templates',
        'order_reminders',
    ];

    /** Строгое имя синтетической организации: `QA Staging <10+ цифр>` или `QA Staging qa-probe-<10+ цифр>`. */
    public const NAME_PATTERN = '/^QA Staging (?:\d{10,}|qa-probe-\d{10,})$/';

    /** Допустимый штамп прогона. */
    public const STAMP_PATTERN = '/^(?:\d{10,}|qa-probe-\d{10,})$/';

    public static function stampIsValid(string $stamp): bool
    {
        return preg_match(self::STAMP_PATTERN, $stamp) === 1;
    }

    /**
     * Кандидаты на удаление.
     *
     * @return list<array{id: int, public_id: string, name: string, created_at: string}>
     */
    public function candidates(string $stamp = '', int $olderThanHours = 24): array
    {
        $cutoff = now()->subHours(max(1, $olderThanHours))->toDateTimeString();

        $rows = DB::table('organizations')
            ->where('name', 'like', 'QA Staging %')
            ->orderBy('id')
            ->get(['id', 'public_id', 'name', 'created_at']);

        $targets = [];
        foreach ($rows as $org) {
            $name = (string) $org->name;
            if (preg_match(self::NAME_PATTERN, $name) !== 1) {
                continue;
            }
            if ($stamp !== '' && ! str_contains($name, $stamp)) {
                continue;
            }
            if ($stamp === '' && (string) $org->created_at > $cutoff) {
                continue;
            }
            $targets[] = [
                'id' => (int) $org->id,
                'public_id' => (string) $org->public_id,
                'name' => $name,
                'created_at' => (string) $org->created_at,
            ];
        }

        return $targets;
    }

    /**
     * Удалить выбранные организации вместе с деревом дочерних строк.
     *
     * @param list<array{id: int, public_id: string, name: string, created_at: string}> $targets
     * @return list<array{id: int, public_id: string, name: string}>
     */
    public function delete(array $targets): array
    {
        $deleted = [];
        foreach ($targets as $org) {
            DB::transaction(function () use ($org, &$deleted): void {
                $this->deleteOrganizationTree((int) $org['id']);
                $deleted[] = [
                    'id' => (int) $org['id'],
                    'public_id' => (string) $org['public_id'],
                    'name' => (string) $org['name'],
                ];
            });
        }

        return $deleted;
    }

    /**
     * Удалить всё дерево одной синтетической организации в порядке FK.
     * Каждый набор ID собирается только из строк этой организации.
     */
    private function deleteOrganizationTree(int $orgId): void
    {
        // Корневые ID, привязанные к организации напрямую.
        $events = $this->ids('events', $orgId);
        $venues = $this->ids('venues', $orgId);
        $orders = $this->ids('orders', $orgId);
        $checkinDevices = $this->ids('checkin_devices', $orgId);
        $pages = $this->ids('pages', $orgId);
        $promoCodes = $this->ids('promo_codes', $orgId);
        $experimentIds = $this->ids('ab_experiments', $orgId);
        $mediaAssets = $this->ids('media_assets', $orgId);
        $webhooks = $this->ids('webhooks', $orgId);

        // Производные ID по графу FK (таблицы без organization_id).
        $sessions = $this->collect('sessions', ['event_id' => $events, 'venue_id' => $venues]);
        $halls = $this->collect('halls', ['venue_id' => $venues]);
        $schemas = $this->collect('hall_schema_versions', ['hall_id' => $halls]);
        $sectors = $this->collect('sectors', ['schema_version_id' => $schemas]);
        $hallRows = $this->collect('hall_rows', ['sector_id' => $sectors]);
        $standingZones = $this->collect('standing_zones', ['sector_id' => $sectors]);
        $seats = $this->collect('seats', ['row_id' => $hallRows]);
        $inventory = $this->collect('inventory_items', ['session_id' => $sessions, 'seat_id' => $seats, 'standing_zone_id' => $standingZones]);
        $carts = $this->collect('carts', ['session_id' => $sessions]);
        $orderItems = $this->collect('order_items', ['order_id' => $orders, 'inventory_item_id' => $inventory]);
        $payments = $this->collect('payments', ['order_id' => $orders]);
        $tickets = $this->collect('tickets', ['order_id' => $orders, 'event_id' => $events, 'session_id' => $sessions, 'inventory_item_id' => $inventory]);
        $follows = $this->collect('event_follows', ['event_id' => $events]);
        $variantIds = $this->collect('ab_variants', ['experiment_id' => $experimentIds]);
        $eventDates = $this->collect('event_dates', ['event_id' => $events]);
        $offlineBundles = $this->collect('offline_bundles', ['checkin_device_id' => $checkinDevices, 'event_id' => $events, 'session_id' => $sessions]);

        // Порядок от листьев к корням: каждый DELETE снимает RESTRICT-ссылки
        // для последующих таблиц.
        $this->deleteWhere('ticket_scans', ['ticket_id' => $tickets, 'session_id' => $sessions, 'device_id' => $checkinDevices]);
        $this->deleteWhere('follow_notifications', ['follow_id' => $follows, 'event_id' => $events, 'session_id' => $sessions]);
        $this->deleteWhere('tickets', ['id' => $tickets, 'order_id' => $orders, 'session_id' => $sessions, 'inventory_item_id' => $inventory]);
        $this->deleteWhere('seat_holds', ['cart_id' => $carts, 'session_id' => $sessions, 'inventory_item_id' => $inventory]);
        $this->deleteWhere('order_items', ['id' => $orderItems, 'order_id' => $orders, 'inventory_item_id' => $inventory]);
        $this->deleteWhere('refunds', ['order_id' => $orders, 'payment_id' => $payments]);
        $this->deleteWhere('payment_transactions', ['payment_id' => $payments]);
        $this->deleteWhere('payments', ['id' => $payments, 'order_id' => $orders]);
        $this->deleteWhere('promo_code_redemptions', ['order_id' => $orders, 'promo_code_id' => $promoCodes]);
        $this->deleteWhere('order_reminders', ['order_id' => $orders, 'session_id' => $sessions]);
        $this->deleteWhere('orders', ['id' => $orders]);
        $this->deleteWhere('cart_items', ['cart_id' => $carts, 'inventory_item_id' => $inventory]);
        $this->deleteWhere('carts', ['id' => $carts, 'session_id' => $sessions]);
        $this->deleteWhere('inventory_items', ['id' => $inventory, 'session_id' => $sessions, 'seat_id' => $seats, 'standing_zone_id' => $standingZones]);
        $this->deleteWhere('sessions', ['id' => $sessions, 'event_id' => $events, 'venue_id' => $venues, 'hall_id' => $halls, 'schema_version_id' => $schemas]);

        // Дочерние таблицы событий (связь через event_id / event_date_id).
        foreach ([
            'event_favorites', 'event_follows', 'event_translations', 'event_artists',
            'event_faqs', 'event_schedule_items', 'event_speakers', 'event_sponsors',
            'artist_event', 'offline_bundles',
        ] as $table) {
            $this->deleteWhere($table, ['event_id' => $events]);
        }
        $this->deleteWhere('event_schedule_items', ['event_date_id' => $eventDates]);
        $this->deleteWhere('promo_codes', ['event_id' => $events, 'organization_id' => [$orgId]]);
        $this->deleteWhere('events', ['id' => $events]);

        // Схемы зала и места.
        $this->deleteWhere('seats', ['id' => $seats, 'row_id' => $hallRows]);
        $this->deleteWhere('hall_rows', ['id' => $hallRows, 'sector_id' => $sectors]);
        $this->deleteWhere('hall_tables', ['sector_id' => $sectors]);
        $this->deleteWhere('standing_zones', ['id' => $standingZones, 'sector_id' => $sectors]);
        $this->deleteWhere('sectors', ['id' => $sectors, 'schema_version_id' => $schemas]);
        $this->deleteWhere('hall_schema_versions', ['id' => $schemas, 'hall_id' => $halls]);
        $this->deleteWhere('halls', ['id' => $halls, 'venue_id' => $venues]);
        $this->deleteWhere('venue_translations', ['venue_id' => $venues]);
        $this->deleteWhere('venues', ['id' => $venues]);

        // Остальные дочерние таблицы, привязанные к организации или её объектам.
        $this->deleteWhere('page_translations', ['page_id' => $pages]);
        $this->deleteWhere('webhook_deliveries', ['webhook_id' => $webhooks]);
        $this->deleteWhere('media_links', ['media_asset_id' => $mediaAssets]);
        $this->deleteWhere('ab_assignments', ['experiment_id' => $experimentIds, 'variant_id' => $variantIds]);
        $this->deleteWhere('ab_metrics', ['experiment_id' => $experimentIds, 'variant_id' => $variantIds]);
        $this->deleteWhere('ab_variants', ['id' => $variantIds, 'experiment_id' => $experimentIds]);
        $this->deleteWhere('offline_bundles', ['id' => $offlineBundles]);

        foreach (self::ORG_SCOPED_TABLES as $table) {
            $this->deleteWhere($table, ['organization_id' => [$orgId]]);
        }
        $this->deleteWhere('ab_experiments', ['id' => $experimentIds]);
        $this->deleteWhere('promo_codes', ['organization_id' => [$orgId]]);
        $this->deleteWhere('media_assets', ['id' => $mediaAssets]);
        $this->deleteWhere('checkin_devices', ['id' => $checkinDevices]);
        $this->deleteWhere('pages', ['id' => $pages]);
        $this->deleteWhere('webhooks', ['id' => $webhooks]);
        $this->deleteWhere('ticket_templates', ['organization_id' => [$orgId]]);

        DB::table('organizations')->where('id', $orgId)->delete();
    }

    /** @return list<int> */
    private function ids(string $table, int $orgId): array
    {
        return DB::table($table)->where('organization_id', $orgId)->pluck('id')->map('intval')->all();
    }

    /**
     * Собрать ID дочерних строк по одному или нескольким родительским полям.
     *
     * @param array<string, list<int>> $byParents
     * @return list<int>
     */
    private function collect(string $table, array $byParents): array
    {
        $query = DB::table($table)->select('id');
        $any = false;
        foreach ($byParents as $column => $ids) {
            if ($ids === []) {
                continue;
            }
            if ($any) {
                $query->orWhereIn($column, $ids);
            } else {
                $query->whereIn($column, $ids);
                $any = true;
            }
        }
        if (! $any) {
            return [];
        }

        return $query->pluck('id')->map('intval')->all();
    }

    /**
     * Удалить строки по OR-группе `whereIn` (все ID уже проверены как
     * принадлежащие синтетической организации).
     *
     * @param array<string, list<int>> $byParents
     */
    private function deleteWhere(string $table, array $byParents): void
    {
        $query = DB::table($table);
        $any = false;
        foreach ($byParents as $column => $ids) {
            if ($ids === []) {
                continue;
            }
            if ($any) {
                $query->orWhereIn($column, $ids);
            } else {
                $query->whereIn($column, $ids);
                $any = true;
            }
        }
        if ($any) {
            $query->delete();
        }
    }
}
