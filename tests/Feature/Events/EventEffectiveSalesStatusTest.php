<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Nabilet\Tests\Support\SellableSeatFixtures;
use Nabilet\Tests\Support\StaffAuth;
use Tests\TestCase;

/**
 * Единый эффективный статус продаж в публичной карточке мероприятия.
 *
 * Раньше карточка выводила `event.status = published` как «В продаже» и рядом
 * собственный вывод по сеансу — одновременно могли стоять «В продаже» и
 * «Скоро в продаже». Теперь `EventResource` отдаёт `sales_status` (и
 * `salesStatus`) плюс `sales_session_id` (и `salesSessionId`), а `sales_open`
 * считается тем же правилом. Здесь закреплён контракт API: статус, сеанс и
 * признак покупки не могут противоречить друг другу.
 *
 * ВРЕМЯ ДЕТЕРМИНИРОВАНО: `Carbon::setTestNow()` фиксирует «сейчас», все окна и
 * даты сеансов заданы относительно этой точки. `RefreshDatabase` откатывает
 * каждый тест, реальные данные не затрагиваются.
 */
final class EventEffectiveSalesStatusTest extends TestCase
{
    use RefreshDatabase;
    use SellableSeatFixtures;
    use StaffAuth;

    private const NOW = '2026-12-15 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse(self::NOW));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @return array{org: int, event: int, session: int, inventory: int}
     */
    private function seedEvent(
        string $eventStatus = 'published',
        string $sessionStatus = 'on_sale',
        int $available = 5,
        int $priceAmount = 500_000,
        ?string $startsAt = null,
        ?string $salesStartAt = '2026-12-01 10:00:00',
        ?string $salesEndAt = '2026-12-19 23:59:59',
    ): array {
        [$organizationId, $eventId, $sessionId, $inventoryId] =
            $this->seedSellableSeat($available, $priceAmount);

        DB::table('events')->where('id', $eventId)->update([
            'status' => $eventStatus,
        ]);

        DB::table('sessions')->where('id', $sessionId)->update([
            'status' => $sessionStatus,
            'starts_at' => $startsAt ?? '2026-12-20 19:00:00',
            'sales_start_at' => $salesStartAt,
            'sales_end_at' => $salesEndAt,
        ]);

        return [
            'org' => $organizationId,
            'event' => $eventId,
            'session' => $sessionId,
            'inventory' => $inventoryId,
        ];
    }

    /**
     * Ещё один сеанс события со своим инвентарём.
     *
     * Своя стоячая зона, а не переиспользование чужой: `ck_inventory_target`
     * требует один якорь, а `standing_zones` принадлежат версии схемы зала.
     */
    private function addSession(
        int $eventId,
        string $startsAt,
        string $status = 'on_sale',
        int $available = 5,
        int $priceAmount = 500_000,
    ): int {
        $now = now()->toDateTimeString();
        $template = DB::table('sessions')->where('event_id', $eventId)->orderBy('id')->firstOrFail();
        $zoneId = $this->seedStandingZone((int) $template->schema_version_id, $priceAmount);

        $sessionId = (int) DB::table('sessions')->insertGetId([
            'public_id' => (string) Str::ulid()->toBase32(),
            'organization_id' => $template->organization_id,
            'event_id' => $eventId,
            'venue_id' => $template->hall_id,
            'hall_id' => $template->hall_id,
            'schema_version_id' => $template->schema_version_id,
            'starts_at' => $startsAt,
            'timezone' => 'Asia/Almaty',
            'status' => $status,
            'sales_start_at' => '2026-12-01 10:00:00',
            'sales_end_at' => '2026-12-19 23:59:59',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('inventory_items')->insert([
            'public_id' => (string) Str::ulid()->toBase32(),
            'organization_id' => $template->organization_id,
            'session_id' => $sessionId,
            'type' => 'standing',
            'standing_zone_id' => $zoneId,
            'price_amount' => $priceAmount,
            'currency' => 'RUB',
            'capacity' => $available,
            'available_quantity' => $available,
            'status' => 'available',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $sessionId;
    }

    /**
     * @return array<string, mixed>
     */
    private function detailBySlug(int $eventId): array
    {
        $slug = (string) DB::table('events')->where('id', $eventId)->value('slug');

        $response = $this->getJson('/api/v1/events/by-slug/' . $slug);
        $response->assertOk();

        return $response->json('data');
    }

    /**
     * Публичная карточка отменённого мероприятия отвечает 404, поэтому
     * контракт для него проверяем на том же `EventResource` через админский
     * список (staff-токен).
     *
     * @return array<string, mixed>
     */
    private function detailFromStaffList(int $organizationId, int $eventId, string $status): array
    {
        $this->actingAsStaff($organizationId);

        $response = $this->getJson('/api/v1/events?status=' . $status . '&per_page=100');
        $response->assertOk();

        foreach ($response->json('data') as $event) {
            if ((int) $event['id'] === $eventId) {
                return $event;
            }
        }

        self::fail(sprintf('Событие %d отсутствует в списке со статусом %s.', $eventId, $status));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function sessionById(array $data, int $sessionId): array
    {
        foreach ($data['sessions'] as $session) {
            if ((int) $session['id'] === $sessionId) {
                return $session;
            }
        }

        self::fail(sprintf('Сеанс %d отсутствует в ответе.', $sessionId));
    }

    /**
     * Контракт и главный инвариант: `sales_open` выбранного сеанса истинен
     * ровно тогда, когда статус — `on_sale`.
     *
     * @param  array<string, mixed>  $data
     */
    private function assertSalesContract(
        array $data,
        string $expectedStatus,
        ?int $expectedSessionId,
    ): void {
        self::assertSame($expectedStatus, $data['sales_status']);
        self::assertSame($expectedStatus, $data['salesStatus']);
        self::assertSame($expectedSessionId, $data['sales_session_id']);
        self::assertSame($expectedSessionId, $data['salesSessionId']);

        if ($expectedSessionId === null) {
            return;
        }

        $session = $this->sessionById($data, $expectedSessionId);

        self::assertSame(
            $expectedStatus === 'on_sale',
            $session['sales_open'],
            'sales_open выбранного сеанса обязан совпадать с sales_status === on_sale.'
        );
        self::assertSame($session['sales_open'], $session['salesOpen']);
    }

    public function test_on_sale_event_has_one_authoritative_status_and_session(): void
    {
        $seed = $this->seedEvent();

        $data = $this->detailBySlug($seed['event']);

        $this->assertSalesContract($data, 'on_sale', $seed['session']);

        $session = $this->sessionById($data, $seed['session']);
        self::assertTrue($session['sales_open']);
        // Существующие поля не удалены и не изменились.
        self::assertSame(5, $session['available_seats']);
        self::assertSame(500_000, $data['price_from_minor']);
    }

    public function test_coming_soon_when_sales_window_is_not_open_yet(): void
    {
        foreach (['scheduled', 'on_sale'] as $sessionStatus) {
            $seed = $this->seedEvent(
                sessionStatus: $sessionStatus,
                salesStartAt: '2026-12-16 10:00:00',
            );

            $data = $this->detailBySlug($seed['event']);

            $this->assertSalesContract($data, 'coming_soon', $seed['session']);
            self::assertFalse(
                $this->sessionById($data, $seed['session'])['sales_open'],
                $sessionStatus . ': до открытия окна покупка невозможна.'
            );
        }
    }

    public function test_sold_out_when_no_seats_or_session_marked_sold_out(): void
    {
        $noSeats = $this->seedEvent(available: 0);
        $this->assertSalesContract(
            $this->detailBySlug($noSeats['event']),
            'sold_out',
            $noSeats['session']
        );

        $markedSoldOut = $this->seedEvent(sessionStatus: 'sold_out');
        $this->assertSalesContract(
            $this->detailBySlug($markedSoldOut['event']),
            'sold_out',
            $markedSoldOut['session']
        );
    }

    public function test_sales_closed_when_window_closed_or_session_closed(): void
    {
        $windowClosed = $this->seedEvent(salesEndAt: '2026-12-14 23:59:59');
        $this->assertSalesContract(
            $this->detailBySlug($windowClosed['event']),
            'sales_closed',
            $windowClosed['session']
        );

        $sessionClosed = $this->seedEvent(sessionStatus: 'closed');
        $this->assertSalesContract(
            $this->detailBySlug($sessionClosed['event']),
            'sales_closed',
            $sessionClosed['session']
        );
    }

    public function test_cancelled_event_overrides_an_on_sale_session(): void
    {
        $seed = $this->seedEvent(eventStatus: 'cancelled', sessionStatus: 'on_sale');

        $data = $this->detailFromStaffList($seed['org'], $seed['event'], 'cancelled');

        // Статус уровня мероприятия: он не относится к конкретному сеансу.
        $this->assertSalesContract($data, 'cancelled', null);
        self::assertFalse(
            $this->sessionById($data, $seed['session'])['sales_open'],
            'Отменённое мероприятие не продаёт билеты даже через on_sale-сеанс.'
        );
    }

    public function test_ended_event_or_only_past_sessions_report_ended(): void
    {
        $completedEvent = $this->seedEvent(eventStatus: 'completed');
        $completedData = $this->detailBySlug($completedEvent['event']);
        $this->assertSalesContract($completedData, 'ended', null);
        self::assertFalse(
            $this->sessionById($completedData, $completedEvent['session'])['sales_open']
        );

        // Опубликованное событие, у которого остались только прошедшие сеансы.
        $pastOnly = $this->seedEvent(
            startsAt: '2026-12-10 19:00:00',
            sessionStatus: 'completed',
        );
        $this->assertSalesContract($this->detailBySlug($pastOnly['event']), 'ended', null);

        // Прошедший сеанс в on_sale игнорируется именно по дате начала, а не по
        // статусу: его нельзя выбрать представительным.
        $pastOnSale = $this->seedEvent(
            startsAt: '2026-12-10 19:00:00',
            sessionStatus: 'on_sale',
        );
        $this->assertSalesContract($this->detailBySlug($pastOnSale['event']), 'ended', null);
    }

    public function test_nearest_future_active_session_is_selected_over_past_and_cancelled(): void
    {
        $seed = $this->seedEvent(); // ближайший по умолчанию — 2026-12-20
        $this->addSession($seed['event'], '2026-12-10 19:00:00'); // прошедший
        $nearest = $this->addSession($seed['event'], '2026-12-17 19:00:00');
        $cancelled = $this->addSession($seed['event'], '2026-12-16 19:00:00', 'cancelled');

        $data = $this->detailBySlug($seed['event']);

        // Сеансы пришли не по дате (id: база, прошедший, ближний, отменённый).
        // Ближайший отменённый пропускается, потому что есть другой будущий;
        // прошедший не считается вовсе.
        $this->assertSalesContract($data, 'on_sale', $nearest);
        self::assertNotSame($nearest, $cancelled);
        self::assertNotSame($seed['session'], $data['sales_session_id']);
        self::assertCount(4, $data['sessions']);
    }

    public function test_selected_session_sales_open_never_contradicts_status(): void
    {
        $cases = [
            'on_sale' => [$this->seedEvent(), true],
            'coming_soon' => [
                $this->seedEvent(salesStartAt: '2026-12-16 10:00:00'),
                false,
            ],
            'sold_out' => [$this->seedEvent(available: 0), false],
            'sales_closed' => [
                $this->seedEvent(salesEndAt: '2026-12-14 23:59:59'),
                false,
            ],
        ];

        foreach ($cases as $status => [$seed, $expectedSalesOpen]) {
            $data = $this->detailBySlug($seed['event']);

            self::assertSame($status, $data['sales_status'], $status);
            self::assertSame($seed['session'], $data['sales_session_id'], $status);

            $session = $this->sessionById($data, $seed['session']);
            self::assertSame($expectedSalesOpen, $session['sales_open'], $status);
            self::assertSame(
                $status === 'on_sale',
                $session['sales_open'],
                $status . ': статус on_sale и sales_open обязаны совпадать.'
            );
        }
    }
}
