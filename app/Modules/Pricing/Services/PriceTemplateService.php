<?php

declare(strict_types=1);

namespace Nabilet\Modules\Pricing\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Nabilet\Core\Errors\NotFoundError;
use Nabilet\Core\Errors\ValidationError;
use Nabilet\Modules\Core\Settings\SettingsStore;
use Nabilet\Modules\Events\Models\Session;
use Nabilet\Modules\Inventory\Services\InventoryService;

/**
 * Тарифные шаблоны: снимок цен рядов и стоячих зон сеанса для повторного
 * применения на других сеансах этого зала.
 *
 * Хранятся в `settings` (scope = price_templates:{organizationId}) и не зависят
 * от id конкретных рядов: привязка идёт по названию сектора и номеру ряда
 * (или названию стоячей зоны), поэтому шаблон переживает новую версию схемы
 * зала и применяется к любому сеансу с тем же залом.
 *
 * Цена строки — самое частое значение среди мест ряда (мода), а не цена первого
 * места: VIP-место в начале ряда не должно становиться «базовой» ценой всего
 * ряда. Индивидуальные цены мест (VIP) и занятые позиции (проданные билеты,
 * действующие брони) при применении не перезаписываются — это гарантирует
 * InventoryService::updateRowPrices().
 */
final class PriceTemplateService
{
    private const KEY = 'templates';
    private const MAX_TEMPLATES = 100;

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

        if (! is_array($raw)) {
            return [];
        }

        $templates = [];
        foreach ($raw as $item) {
            if (! is_array($item)) {
                continue;
            }
            $templates[] = $this->normalizeTemplate($item);
        }

        return $templates;
    }

    /**
     * Сохранить текущие цены сеанса как именованный тариф. Одноимённый тариф
     * заменяется (id сохраняется), чтобы двойное сохранение не плодило копии.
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
            'id' => (string) Str::ulid()->toBase32(),
            'name' => $name,
            'rows' => $rows,
            'created_at' => now()->toIso8601String(),
        ];

        $replaced = false;
        foreach ($templates as $index => $existing) {
            if (mb_strtolower($existing['name']) === mb_strtolower($name)) {
                $template['id'] = $existing['id'];
                $templates[$index] = $template;
                $replaced = true;
                break;
            }
        }
        if (! $replaced) {
            if (count($templates) >= self::MAX_TEMPLATES) {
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
            static fn (array $t): bool => $t['id'] !== $templateId,
        ));
        if (count($kept) === count($templates)) {
            throw new NotFoundError('PriceTemplate', $templateId);
        }

        $this->store->write($this->scope($organizationId), self::KEY, $kept);
    }

    /**
     * Применить тариф к сеансу: цены меняются только у свободных мест без
     * индивидуальной цены; сетка зала, VIP-места, проданные билеты и брони не
     * затрагиваются.
     *
     * @return array<string, mixed>
     */
    public function apply(int $organizationId, string $templateId, int $sessionId): array
    {
        $template = null;
        foreach ($this->all($organizationId) as $candidate) {
            if ($candidate['id'] === $templateId) {
                $template = $candidate;
                break;
            }
        }
        if ($template === null) {
            throw new NotFoundError('PriceTemplate', $templateId);
        }

        $this->findSession($organizationId, $sessionId);
        $result = $this->applyRows($sessionId, $template['rows']);
        $result['template_id'] = $templateId;

        return $result;
    }

    /**
     * Скопировать цены другого сеанса в целевой сеанс.
     *
     * Бизнес-логика та же, что у тарифного шаблона: снимок рядов исходного
     * сеанса (мода по ряду/зоне, не первое место) → сопоставление с целевым
     * сеансом по сектору, номеру ряда и названию стоячей зоны. Цены меняются
     * только у свободных мест без индивидуальной цены и только в этом сеансе.
     *
     * @return array<string, mixed>
     */
    public function copyFromSession(int $organizationId, int $sourceSessionId, int $targetSessionId): array
    {
        $this->findSession($organizationId, $sourceSessionId);
        $this->findSession($organizationId, $targetSessionId);

        if ($sourceSessionId === $targetSessionId) {
            throw new ValidationError(['source_session_id' => ['Исходный и целевой сеанс должны быть разными.']]);
        }

        $rows = $this->snapshotRows($sourceSessionId);
        if ($rows === []) {
            throw new ValidationError(['source_session_id' => ['В исходном сеансе нет инвентаря для копирования цен.']]);
        }

        $result = $this->applyRows($targetSessionId, $rows);
        $result['source_session_id'] = $sourceSessionId;
        $result['target_session_id'] = $targetSessionId;

        return $result;
    }

    /**
     * Общий путь применения снимка цен (тариф или копирование) к сеансу.
     *
     * @param  list<array{kind: string, sector: string, row_number: string, zone_name: string, price_amount: int}>  $rows
     * @return array<string, mixed>
     */
    private function applyRows(int $sessionId, array $rows): array
    {
        $index = $this->targetIndex($sessionId);
        $payload = [];
        $unmatched = 0;

        foreach ($rows as $entry) {
            $key = $this->key(
                $entry['kind'],
                $entry['sector'],
                $entry['row_number'],
                $entry['zone_name'],
            );
            if (! isset($index[$key])) {
                $unmatched++;
                continue;
            }

            $price = max(0, $entry['price_amount']);
            $target = $index[$key];
            if (isset($target['row_id'])) {
                $payload[] = ['row_id' => $target['row_id'], 'price_amount' => $price];
            } else {
                $payload[] = ['standing_zone_id' => $target['standing_zone_id'], 'price_amount' => $price];
            }
        }

        if ($payload === []) {
            throw new ValidationError(['session_id' => ['Ни одна строка тарифа не найдена в этом сеансе: проверьте названия секторов и рядов.']]);
        }

        $result = $this->inventory->updateRowPrices($sessionId, $payload, true);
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
     * Нормализация и проверка сохранённого шаблона.
     *
     * @param array<string, mixed> $item
     * @return array{id: string, name: string, rows: list<array{kind: string, sector: string, row_number: string, zone_name: string, price_amount: int}>, created_at: string}
     */
    private function normalizeTemplate(array $item): array
    {
        $id = $item['id'] ?? null;
        $name = $item['name'] ?? null;
        $rows = $item['rows'] ?? null;
        $createdAt = $item['created_at'] ?? null;

        if (! is_string($id) || $id === '' || ! is_string($name) || $name === ''
            || ! is_string($createdAt) || ! is_array($rows)) {
            throw new ValidationError(['templates' => ['Повреждённая запись тарифа в хранилище.']]);
        }

        $normalizedRows = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                throw new ValidationError(['templates' => ['Повреждена строка тарифного шаблона.']]);
            }
            $kind = $row['kind'] ?? null;
            $sector = $row['sector'] ?? null;
            $rowNumber = $row['row_number'] ?? null;
            $zoneName = $row['zone_name'] ?? null;
            $price = $row['price_amount'] ?? null;
            // У рядного места нет стоячей зоны (`zone_name = ''`), у стоячей
            // зоны нет сектора и номера ряда (`sector = row_number = ''`) —
            // это штатный формат снимка, а не повреждение записи.
            if (! is_string($kind) || ! in_array($kind, ['seat', 'standing'], true)
                || ! is_string($sector) || ! is_string($rowNumber) || ! is_string($zoneName)
                || ! is_int($price)) {
                throw new ValidationError(['templates' => ['Повреждена строка тарифного шаблона.']]);
            }
            if ($kind === 'seat' && (trim($sector) === '' || trim($rowNumber) === '')) {
                throw new ValidationError(['templates' => ['Повреждена строка тарифного шаблона.']]);
            }
            if ($kind === 'standing' && trim($zoneName) === '') {
                throw new ValidationError(['templates' => ['Повреждена строка тарифного шаблона.']]);
            }
            $normalizedRows[] = [
                'kind' => $kind,
                'sector' => $sector,
                'row_number' => $rowNumber,
                'zone_name' => $zoneName,
                'price_amount' => $price,
            ];
        }

        return [
            'id' => $id,
            'name' => $name,
            'rows' => $normalizedRows,
            'created_at' => $createdAt,
        ];
    }

    /**
     * Снимок цен сеанса по строкам (сектор + номер ряда / стоячая зона).
     *
     * Базовая цена строки — мода: самое частое значение среди мест. VIP-места
     * с индивидуальной ценой не перетягивают цену ряда, даже если такое место
     * стоит первым. При равенстве частот выбирается меньшая цена.
     *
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
     * Индекс строк и стоячих зон целевого сеанса. Сопоставление — по названию
     * сектора и номеру ряда (не по id): у другой версии схемы зала свои id.
     *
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
        if ($kind === 'standing') {
            return 'standing|' . $this->normalizeName($zoneName);
        }

        return 'seat|' . $this->normalizeName($sector) . '|' . $this->normalizeNumber($rowNumber);
    }

    private function normalizeName(string $value): string
    {
        $value = trim($value);
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

        return mb_strtolower($value);
    }

    /** «01» и «1» — один ряд; пробелы и регистр не важны. */
    private function normalizeNumber(string $value): string
    {
        $value = $this->normalizeName($value);

        return preg_match('/^\d+$/', $value) === 1 ? (string) (int) $value : $value;
    }

    private function scope(int $organizationId): string
    {
        return 'price_templates:' . $organizationId;
    }
}
