<?php

declare(strict_types=1);

namespace Tests\Feature\Pricing;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Nabilet\Tests\Support\TestEventsFixtures;
use Tests\TestCase;

/**
 * Тарифные шаблоны: снять цены сеанса, применить к другому сеансу того же зала,
 * изоляция организаций и запрет для покупателя.
 */
final class PriceTemplateTest extends TestCase
{
    use RefreshDatabase;
    use TestEventsFixtures;

    public function test_tariff_template_round_trip_between_sessions_and_is_tenant_scoped(): void
    {
        $orgA = $this->seedQaOrganization('QA: тарифы A');
        $fixture = $this->seedSurguEvent($orgA);
        $sessionA = $fixture['session_id'];

        $rowIds = [];
        $rows = DB::table('inventory_items as ii')
            ->join('seats as s', 's.id', '=', 'ii.seat_id')
            ->join('hall_rows as hr', 'hr.id', '=', 's.row_id')
            ->join('sectors as sec', 'sec.id', '=', 'hr.sector_id')
            ->where('ii.session_id', $sessionA)
            ->select('hr.id as row_id', 'sec.name as sector')
            ->distinct()
            ->get();
        foreach ($rows as $row) {
            $rowIds[(string) $row->sector][] = (int) $row->row_id;
        }
        self::assertSame(['Партер', 'Балкон', 'Галёрка'], array_keys($rowIds));
        self::assertSame([8, 6, 6], array_values(array_map('count', $rowIds)));

        $prices = ['Партер' => 1_800_000, 'Балкон' => 1_200_000, 'Галёрка' => 700_000];
        $payload = [];
        foreach ($rowIds as $sector => $ids) {
            foreach ($ids as $rowId) {
                $payload[] = ['row_id' => $rowId, 'price_amount' => $prices[$sector]];
            }
        }
        $this->patchJson("/api/v1/inventory/sessions/{$sessionA}/prices", [
            'rows' => $payload,
            'session_only' => true,
        ])->assertOk()->assertJsonPath('data.rows_updated', 20);

        $create = $this->postJson('/api/v1/price-templates', [
            'name' => 'СурГУ — 3 зоны',
            'session_id' => $sessionA,
        ]);
        $create->assertCreated()
            ->assertJsonPath('data.name', 'СурГУ — 3 зоны');
        $templateId = (string) $create->json('data.id');
        self::assertNotSame('', $templateId);
        self::assertCount(20, $create->json('data.rows'));

        // Повторное сохранение под тем же именем обновляет шаблон, а не плодит копии.
        $this->postJson('/api/v1/price-templates', [
            'name' => 'СурГУ — 3 зоны',
            'session_id' => $sessionA,
        ])->assertCreated();
        $this->getJson('/api/v1/price-templates')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'СурГУ — 3 зоны');

        // Второй сеанс того же мероприятия, зала и версии схемы.
        $second = $this->postJson('/api/v1/sessions', [
            'event_id' => $fixture['event_id'],
            'venue_id' => $fixture['venue_id'],
            'hall_id' => $fixture['hall_id'],
            'schema_version_id' => $fixture['schema_version_id'],
            'starts_at' => now()->addDays(14)->setTime(19, 0)->toDateTimeString(),
            'sales_start_at' => now()->subDay()->toDateTimeString(),
            'sales_end_at' => now()->addDays(30)->toDateTimeString(),
        ])->assertCreated();
        $secondId = (int) $second->json('data.id');
        self::assertNotSame($sessionA, $secondId);

        $this->postJson("/api/v1/price-templates/{$templateId}/apply", [
            'session_id' => $secondId,
        ])->assertOk()
            ->assertJsonPath('data.matched_rows', 20)
            ->assertJsonPath('data.unmatched_rows', 0)
            ->assertJsonPath('data.session_only', true);

        foreach ($prices as $sector => $expected) {
            self::assertSame([$expected], $this->pricesBySector($secondId, $sector), "Цена сектора {$sector} не применилась");
        }
        // Сетка зала не тронута применением тарифа к сеансу.
        self::assertSame(
            1_500_000,
            (int) DB::table('hall_rows')->where('id', $rowIds['Партер'][0])->value('price_amount'),
            'Применение тарифа не должно менять сетку зала'
        );

        // Чужая организация не видит шаблон и не может его применить или удалить.
        $orgB = $this->seedQaOrganization('QA: тарифы B');
        $this->actingAsStaff($orgB);
        $this->getJson('/api/v1/price-templates')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson("/api/v1/price-templates/{$templateId}/apply", [
            'session_id' => $secondId,
        ])->assertNotFound();
        $this->deleteJson("/api/v1/price-templates/{$templateId}")->assertNotFound();

        // Покупатель не имеет доступа к тарифным шаблонам.
        $buyer = $this->seedQaBuyer('price-template-buyer@example.test');
        $this->actingAs($buyer, 'api');
        $this->getJson('/api/v1/price-templates')->assertForbidden();

        // Владелец удаляет шаблон.
        $this->actingAsStaff($orgA);
        $this->deleteJson("/api/v1/price-templates/{$templateId}")->assertNoContent();
        $this->getJson('/api/v1/price-templates')->assertOk()->assertJsonCount(0, 'data');
    }

    /** @return list<int> */
    private function pricesBySector(int $sessionId, string $sector): array
    {
        return DB::table('inventory_items as ii')
            ->join('seats as s', 's.id', '=', 'ii.seat_id')
            ->join('hall_rows as hr', 'hr.id', '=', 's.row_id')
            ->join('sectors as sec', 'sec.id', '=', 'hr.sector_id')
            ->where('ii.session_id', $sessionId)
            ->where('sec.name', $sector)
            ->distinct()
            ->orderBy('ii.price_amount')
            ->pluck('ii.price_amount')
            ->map(static fn ($v): int => (int) $v)
            ->all();
    }
}
