<?php

declare(strict_types=1);

namespace Tests\Feature\Pricing;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Nabilet\Modules\Payments\Providers\PaymentProviderInterface;
use Nabilet\Modules\Payments\Services\PaymentProviderRegistry;
use Nabilet\Tests\Support\ScriptedPaymentProvider;
use Nabilet\Tests\Support\TestEventsFixtures;
use Tests\TestCase;

/**
 * Тарифные шаблоны и копирование цен: снимок цен сеанса, перенос на другой
 * сеанс по секторам и рядам, сохранение VIP/проданных/удержанных мест и
 * изоляция между организациями.
 */
final class PriceTemplateTest extends TestCase
{
    use RefreshDatabase;
    use TestEventsFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        // Готовность мероприятия к продажам требует настроенной оплаты.
        // Тестовый (демо) режим и скриптовый провайдер — штатные фикстуры
        // набора; производственная проверка готовности не ослабляется.
        Config::set('nabilet.payment.demo_mode', true);
        Config::set('nabilet.payment.yookassa.shop_id', '');
        Config::set('nabilet.payment.yookassa.secret_key', '');

        $this->app->make(PaymentProviderRegistry::class)
            ->register('yookassa', fn (): PaymentProviderInterface => new ScriptedPaymentProvider());
    }

    public function test_tariff_template_round_trip_between_sessions_and_is_tenant_scoped(): void
    {
        $orgA = $this->seedQaOrganization('QA: зал A');
        $this->actingAsStaff($orgA);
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
            'name' => 'Тариф 3 зоны',
            'session_id' => $sessionA,
        ]);
        $create->assertCreated()
            ->assertJsonPath('data.name', 'Тариф 3 зоны');
        $templateId = (string) $create->json('data.id');
        self::assertNotSame('', $templateId);
        self::assertCount(20, $create->json('data.rows'));

        // Повторное сохранение с тем же именем заменяет тариф, а не плодит копии.
        $this->postJson('/api/v1/price-templates', [
            'name' => 'Тариф 3 зоны',
            'session_id' => $sessionA,
        ])->assertCreated();
        $this->getJson('/api/v1/price-templates')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Тариф 3 зоны');

        // Второй сеанс того же мероприятия: инвентарь отдельный, схема та же.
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
        // Сетка зала не должна измениться от применения тарифа к сеансу.
        self::assertSame(
            1_500_000,
            (int) DB::table('hall_rows')->where('id', $rowIds['Партер'][0])->value('price_amount'),
            'Применение тарифа не должно менять цену ряда в сетке зала'
        );

        // Тарифы не видны другой организации и не применяются к её сеансам.
        $orgB = $this->seedQaOrganization('QA: зал B');
        $this->actingAsStaff($orgB);
        $this->getJson('/api/v1/price-templates')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson("/api/v1/price-templates/{$templateId}/apply", [
            'session_id' => $secondId,
        ])->assertNotFound();
        $this->deleteJson("/api/v1/price-templates/{$templateId}")->assertNotFound();

        // Копирование цен тоже ограничено своей организацией.
        $this->postJson('/api/v1/price-templates/copy', [
            'source_session_id' => $sessionA,
            'target_session_id' => $secondId,
        ])->assertNotFound();

        // Обычный покупатель не имеет доступа к тарифам.
        $buyer = $this->seedQaBuyer('price-template-buyer@example.test');
        $this->actingAs($buyer, 'api');
        $this->getJson('/api/v1/price-templates')->assertForbidden();

        // Удаление тарифа.
        $this->actingAsStaff($orgA);
        $this->deleteJson("/api/v1/price-templates/{$templateId}")->assertNoContent();
        $this->getJson('/api/v1/price-templates')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_copy_prices_uses_row_mode_and_preserves_vip_sold_and_held_prices(): void
    {
        $orgA = $this->seedQaOrganization('QA: копирование цен');
        $this->actingAsStaff($orgA);
        $fixture = $this->seedSurguEvent($orgA);
        $sessionA = $fixture['session_id'];

        // VIP-место — первое место первого ряда «Партер»: его цена 5 000 000,
        // остальные места ряда — 1 800 000. Копирование не должно взять цену
        // первого места как базовую цену всего ряда.
        $vipSeatId = (int) DB::table('seats as s')
            ->join('hall_rows as hr', 'hr.id', '=', 's.row_id')
            ->join('sectors as sec', 'sec.id', '=', 'hr.sector_id')
            ->where('sec.schema_version_id', $fixture['schema_version_id'])
            ->where('sec.name', 'Партер')
            ->where('hr.number', '1')
            ->orderBy('s.id')
            ->value('s.id');
        self::assertGreaterThan(0, $vipSeatId);
        DB::table('seats')->where('id', $vipSeatId)->update(['price_amount' => 5_000_000]);
        DB::table('inventory_items')
            ->where('session_id', $sessionA)
            ->where('seat_id', $vipSeatId)
            ->update(['price_amount' => 5_000_000]);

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
        ])->assertOk();
        self::assertSame(
            5_000_000,
            (int) DB::table('inventory_items')->where('session_id', $sessionA)->where('seat_id', $vipSeatId)->value('price_amount'),
            'VIP-место в исходном сеансе должно сохранить свою цену'
        );

        // Целевой сеанс той же схемы.
        $second = $this->postJson('/api/v1/sessions', [
            'event_id' => $fixture['event_id'],
            'venue_id' => $fixture['venue_id'],
            'hall_id' => $fixture['hall_id'],
            'schema_version_id' => $fixture['schema_version_id'],
            'starts_at' => now()->addDays(14)->setTime(19, 0)->toDateTimeString(),
            'sales_start_at' => now()->subDay()->toDateTimeString(),
            'sales_end_at' => now()->addDays(30)->toDateTimeString(),
        ])->assertCreated();
        $sessionB = (int) $second->json('data.id');

        // Занятое место (проданное/удержанное) в целевом сеансе сохраняет цену.
        $busyItem = (int) DB::table('inventory_items as ii')
            ->join('seats as s', 's.id', '=', 'ii.seat_id')
            ->join('hall_rows as hr', 'hr.id', '=', 's.row_id')
            ->join('sectors as sec', 'sec.id', '=', 'hr.sector_id')
            ->where('ii.session_id', $sessionB)
            ->where('sec.name', 'Партер')
            ->where('hr.number', '1')
            ->where('s.id', '<>', $vipSeatId)
            ->orderBy('ii.id')
            ->value('ii.id');
        self::assertGreaterThan(0, $busyItem);
        DB::table('inventory_items')->where('id', $busyItem)->update([
            'available_quantity' => 0,
            'price_amount' => 123_456,
        ]);

        $copy = $this->postJson('/api/v1/price-templates/copy', [
            'source_session_id' => $sessionA,
            'target_session_id' => $sessionB,
        ])->assertOk()
            ->assertJsonPath('data.matched_rows', 20)
            ->assertJsonPath('data.unmatched_rows', 0)
            ->assertJsonPath('data.session_only', true);

        self::assertGreaterThan(0, (int) $copy->json('data.items_kept_individual'));

        // Партер: обычные места получили моду ряда (1 800 000), а не цену
        // первого VIP-места (5 000 000). VIP и занятое место не изменились.
        $parterPrices = DB::table('inventory_items as ii')
            ->join('seats as s', 's.id', '=', 'ii.seat_id')
            ->join('hall_rows as hr', 'hr.id', '=', 's.row_id')
            ->join('sectors as sec', 'sec.id', '=', 'hr.sector_id')
            ->where('ii.session_id', $sessionB)
            ->where('sec.name', 'Партер')
            ->where('ii.id', '<>', $busyItem)
            ->where('ii.seat_id', '<>', $vipSeatId)
            ->distinct()
            ->pluck('ii.price_amount')
            ->map(static fn ($v): int => (int) $v)
            ->all();
        self::assertSame([1_800_000], $parterPrices, 'Обычные места Партера должны получить моду ряда');
        self::assertSame(
            5_000_000,
            (int) DB::table('inventory_items')->where('session_id', $sessionB)->where('seat_id', $vipSeatId)->value('price_amount'),
            'VIP-место в целевом сеансе должно сохранить индивидуальную цену'
        );
        self::assertSame(
            123_456,
            (int) DB::table('inventory_items')->where('id', $busyItem)->value('price_amount'),
            'Проданное/удержанное место должно сохранить свою цену'
        );
        foreach (['Балкон' => 1_200_000, 'Галёрка' => 700_000] as $sector => $expected) {
            self::assertSame([$expected], $this->pricesBySector($sessionB, $sector), "Цена сектора {$sector} в целевом сеансе");
        }
        self::assertSame(
            1_500_000,
            (int) DB::table('hall_rows')->where('id', $rowIds['Партер'][0])->value('price_amount'),
            'Копирование цен не должно менять сетку зала'
        );

        // Новая версия схемы зала через штатный HTTP-поток (черновик →
        // публикация): новые id секторов/рядов/мест, те же названия и номера.
        // Сопоставление должно идти по названию сектора и номеру ряда.
        $sectorsV2 = [];
        $zones = [
            ['name' => 'Партер', 'code' => 'parter', 'price' => 1_500_000, 'from_row' => 1, 'to_row' => 8],
            ['name' => 'Балкон', 'code' => 'balcony', 'price' => 1_000_000, 'from_row' => 9, 'to_row' => 14],
            ['name' => 'Галёрка', 'code' => 'gallery', 'price' => 600_000, 'from_row' => 15, 'to_row' => 20],
        ];
        foreach ($zones as $sectorIndex => $zone) {
            $seats = [];
            for ($row = $zone['from_row']; $row <= $zone['to_row']; $row++) {
                for ($number = 1; $number <= 20; $number++) {
                    $seats[] = [
                        'id' => 'v2-' . $sectorIndex . '-' . $row . '-' . $number,
                        'row' => $row,
                        'number' => $number,
                        'x' => ($number - 1) * 24,
                        'y' => ($row - $zone['from_row']) * 24,
                    ];
                }
            }
            $sectorsV2[] = [
                'name' => $zone['name'],
                'code' => $zone['code'],
                'type' => 'seated',
                'x' => 0,
                'y' => $sectorIndex * 300,
                'width' => 900,
                'height' => 300,
                'priceMinor' => $zone['price'],
                'seats' => $seats,
            ];
        }
        $hallPublicId = (string) DB::table('halls')->where('id', $fixture['hall_id'])->value('public_id');
        $draftV2 = $this->postJson("/api/v1/halls/{$hallPublicId}/schema-versions/draft", [
            'payload' => [
                'canvas' => ['width' => 1200, 'height' => 900],
                'sectors' => $sectorsV2,
                'staticObjects' => [],
            ],
        ])->assertSuccessful();
        $schemaV2 = (int) $draftV2->json('data.id');
        self::assertNotSame($fixture['schema_version_id'], $schemaV2);
        $this->postJson("/api/v1/halls/{$hallPublicId}/schema-versions/{$schemaV2}/publish", [
            'base_revision' => 1,
        ])->assertSuccessful();

        $third = $this->postJson('/api/v1/sessions', [
            'event_id' => $fixture['event_id'],
            'venue_id' => $fixture['venue_id'],
            'hall_id' => $fixture['hall_id'],
            'schema_version_id' => $schemaV2,
            'starts_at' => now()->addDays(15)->setTime(19, 0)->toDateTimeString(),
            'sales_start_at' => now()->subDay()->toDateTimeString(),
            'sales_end_at' => now()->addDays(30)->toDateTimeString(),
        ])->assertCreated();
        $sessionC = (int) $third->json('data.id');

        $this->postJson('/api/v1/price-templates/copy', [
            'source_session_id' => $sessionA,
            'target_session_id' => $sessionC,
        ])->assertOk()
            ->assertJsonPath('data.matched_rows', 20)
            ->assertJsonPath('data.unmatched_rows', 0);

        foreach ($prices as $sector => $expected) {
            self::assertSame([$expected], $this->pricesBySector($sessionC, $sector), "Сектор {$sector} после копирования на схему v2");
        }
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
