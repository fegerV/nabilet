<?php

declare(strict_types=1);

namespace Nabilet\Modules\Pricing\Services;

use Illuminate\Support\Facades\DB;
use Nabilet\Core\Errors\NotFoundError;
use Nabilet\Core\Errors\ValidationError;
use Nabilet\Modules\Core\Settings\SettingsStore;
use Nabilet\Modules\Events\Models\Session;
use Nabilet\Modules\Inventory\Services\InventoryService;

/**
 * Сохраняемые тарифные шаблоны: именованный набор цен рядов и стоячих зон.
 *
 * Хранятся в `settings` (scope = price_templates:{organizationId}) — отдельная
 * таблица не нужна. Шаблон не привязан к id конкретного сеанса: ряд описан
 * сектором и номером, стоячая зона — названием. Поэтому его можно применить к
 * другому сеансу того же зала, в том числе после публикации новой версии схемы.
 * Применение меняет только цены сеанса (session_only = true): сетка зала,
 * проданные места и холды не затрагиваются.
 */
final class PriceTemplateService
{
    private const KEY = 'templates';

    private SettingsStore $store;

    public function __construct(
        private readonly InventoryService $inventory,
    ) {
        $this->store = new SettingsStore();
    }

    /**
     * @return list<array{id: string, name: string, rows: list<array{kind: string, sector: string, row_number: string, zone_name: string, price_amount: int}>, created_at: string}>
     */
    public function all(int $organizationId): array
    {
        $raw = $this->store->values($this->scope($organizationId))[self::KEY] ?? [];

        return is_array($raw) ? array_values(array_filter($raw, 'is_array')) : [];
    }

    /**
     * Снять текущие цены сеанса в шаблон. Одноимённый шаблон обновляется.
     *
     * @return array{id: string, name: string, rows: list<array{kind: string, sector: string, row_number: string, zone_name: string, price_amount: int}>, created_at: string}
     */
    public function saveFromSession(int $organizationId, string $name, int $sessionId): array
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) {
            throw new ValidationError(['name' => ['Укажите название тарифа (до 100 символов).']]);
        }

        $this->findSession($organizationId, $sessionId);
        $rows = $this->snapshotRows($sessionId);
        if ($rows === []) {
            throw new ValidationError(['session_id' => ['В сеансе нет инвентаря для сохранения тарифа.']]);
        }

        $templates = $this->all($organizationId);
        $template = [
            'id' => (string) \Illuminate\Support\Str::ulid()->toBase32(),
            'name' => $name,
            'rows' => $rows,
            'created_at' => now()->toIso8601String(),
        ];

        $replaced = false;
        foreach ($templates as $index => $existing) {
            if (mb_strtolower(trim((string) ($existing['name'] ?? ''))) === mb_strtolower($name)) {
                $template['id'] = (string) ($existing['id'] ?? $template['id']);
                $templates[$index] = $template;
                $replaced = true;
                break;
            }
        }
        if (! $replaced) {
            if (count($templates) >= 100) {
                throw new ValidationError(['name' => ['Достигнут предел 100 тарифных шаблонов.']]);
            }
            $templates[] = $template;
        }

        $this->store->write($this->scope($organizationId), self::KEY, array_values($templates));

        return $template;
    }

    public function delete(int $organizationId, string $templateId): void
    {
        $templates = $this->all($organizationId);
        $kept = array_values(array_filter(
            $templates,
            static fn (array $t): bool => (string) ($t['id'] ?? '') !== $templateId,
        ));
        if (count($kept) === count($templates)) {
            throw new NotFoundError('PriceTemplate', $templateId);
        }

        $this->store->write($this->scope($organizationId), self::KEY, $kept);
    }

    /**
     * Применить шаблон к сеансу: цены меняются только у свободных мест этого
     * сеанса; строкам, которых нет в зале, шаблон не мешает.
     *
     * @return array<string, mixed>
     */
    public function apply(int $organizationId, string $templateId, int $sessionId): array
    {
        $template = null;
        foreach ($this->all($organizationId) as $candidate) {
            if ((string) ($candidate['id'] ?? '') === $templateId) {
                $template = $candidate;
                break;
            }
        }
        if ($template === null) {
            throw new NotFoundError('PriceTemplate', $templateId);
        }

        $this->findSession($organizationId, $sessionId);
        $index = $this->targetIndex($sessionId);
        $payload = [];
        $unmatched = 0;

        foreach ((array) ($template['rows'] ?? []) as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $kind = (string) ($entry['kind'] ?? '');
            $key = $this->key(
                $kind,
                (string) ($entry['sector'] ?? ''),
                (string) ($entry['row_number'] ?? ''),
                (string) ($entry['zone_name'] ?? ''),
            );
            if (! isset($index[$key])) {
                $unmatched++;
                continue;
            }

            $price = max(0, (int) ($entry['price_amount'] ?? 0));
            $payload[] = $index[$key] + ['price_amount' => $price];
        }

        if ($payload === []) {
            throw new ValidationError(['template' => ['Тариф не подходит к залу этого сеанса: совпадений по рядам и зонам нет.']]);
        }

        $result = $this->inventory->updateRowPrices($sessionId, $payload, true);
        $result['template_id'] = $templateId;
        $result['matched_rows'] = count($payload);
        $result['unmatched_rows'] = $unmatched;

        return $result;
    }

    private function findSession(int $organizationId, int $sessionId): Session
    {
        $session = Session::query()
            ->where('organization_id', $organizationId)
            ->whereKey($sessionId)
            ->first();
        if ($session === null) {
            throw new NotFoundError('Session', (string) $sessionId);
        }

        return $session;
    }

    /**
     * @return list<array{kind: string, sector: string, row_number: string, zone_name: string, price_amount: int}>
     */
    private function snapshotRows(int $sessionId): array
    {
        /** @var array<string, array{kind: string, sector: string, row_number: string, zone_name: string, prices: list<int>}> $grouped */
        $grouped = [];

        $seats = DB::table('inventory_items as ii')
            ->join('seats as s', 's.id', '=', 'ii.seat_id')
            ->join('hall_rows as hr', 'hr.id', '=', 's.row_id')
            ->join('sectors as sec', 'sec.id', '=', 'hr.sector_id')
            ->where('ii.session_id', $sessionId)
            ->whereNotNull('ii.seat_id')
            ->orderBy('ii.id')
            ->get(['sec.name as sector', 'hr.number as row_number', 'ii.price_amount as price_amount']);

        foreach ($seats as $row) {
            $sector = trim((string) $row->sector);
            $rowNumber = trim((string) $row->row_number);
            $key = $this->key('seat', $sector, $rowNumber, '');
            $grouped[$key] ??= [
                'kind' => 'seat',
                'sector' => $sector,
                'row_number' => $rowNumber,
                'zone_name' => '',
                'prices' => [],
            ];
            $grouped[$key]['prices'][] = (int) $row->price_amount;
        }

        $standing = DB::table('inventory_items as ii')
            ->join('standing_zones as sz', 'sz.id', '=', 'ii.standing_zone_id')
            ->where('ii.session_id', $sessionId)
            ->whereNotNull('ii.standing_zone_id')
            ->orderBy('ii.id')
            ->get(['sz.name as zone_name', 'ii.price_amount as price_amount']);

        foreach ($standing as $row) {
            $zoneName = trim((string) $row->zone_name);
            $key = $this->key('standing', '', '', $zoneName);
            $grouped[$key] ??= [
                'kind' => 'standing',
                'sector' => '',
                'row_number' => '',
                'zone_name' => $zoneName,
                'prices' => [],
            ];
            $grouped[$key]['prices'][] = (int) $row->price_amount;
        }

        $result = [];
        foreach ($grouped as $group) {
            // Базовая цена ряда: самое частое значение. VIP-места со своей
            // ценой внутри ряда не должны перетягивать тариф на себя.
            $counts = array_count_values($group['prices']);
            $max = max($counts);
            $tied = array_keys($counts, $max, true);
            sort($tied, SORT_NUMERIC);
            $result[] = [
                'kind' => $group['kind'],
                'sector' => $group['sector'],
                'row_number' => $group['row_number'],
                'zone_name' => $group['zone_name'],
                'price_amount' => (int) $tied[0],
            ];
        }

        usort($result, static fn (array $a, array $b): int => [$a['kind'], $a['sector'], $a['row_number'], $a['zone_name']]
            <=> [$b['kind'], $b['sector'], $b['row_number'], $b['zone_name']]);

        return $result;
    }

    /**
     * @return array<string, array{row_id?: int, standing_zone_id?: int}>
     */
    private function targetIndex(int $sessionId): array
    {
        $index = [];

        $rows = DB::table('inventory_items as ii')
            ->join('seats as s', 's.id', '=', 'ii.seat_id')
            ->join('hall_rows as hr', 'hr.id', '=', 's.row_id')
            ->join('sectors as sec', 'sec.id', '=', 'hr.sector_id')
            ->where('ii.session_id', $sessionId)
            ->whereNotNull('ii.seat_id')
            ->distinct()
            ->get(['sec.name as sector', 'hr.number as row_number', 'hr.id as row_id']);

        foreach ($rows as $row) {
            $index[$this->key('seat', (string) $row->sector, (string) $row->row_number, '')] = [
                'row_id' => (int) $row->row_id,
            ];
        }

        $zones = DB::table('inventory_items as ii')
            ->join('standing_zones as sz', 'sz.id', '=', 'ii.standing_zone_id')
            ->where('ii.session_id', $sessionId)
            ->whereNotNull('ii.standing_zone_id')
            ->distinct()
            ->get(['sz.name as zone_name', 'sz.id as standing_zone_id']);

        foreach ($zones as $zone) {
            $index[$this->key('standing', '', '', (string) $zone->zone_name)] = [
                'standing_zone_id' => (int) $zone->standing_zone_id,
            ];
        }

        return $index;
    }

    private function key(string $kind, string $sector, string $rowNumber, string $zoneName): string
    {
        $norm = static fn (string $value): string => mb_strtolower(trim($value));

        return $kind === 'standing'
            ? 'standing|' . $norm($zoneName)
            : 'seat|' . $norm($sector) . '|' . $norm($rowNumber);
    }

    private function scope(int $organizationId): string
    {
        return 'price_templates:' . $organizationId;
    }
}
