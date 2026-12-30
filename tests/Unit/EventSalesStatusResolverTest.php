<?php

declare(strict_types=1);

namespace Nabilet\Tests\Unit;

use DateTimeImmutable;
use Nabilet\Modules\Events\Domain\EventSalesFacts;
use Nabilet\Modules\Events\Domain\EventSalesStatus;
use Nabilet\Modules\Events\Domain\EventSalesStatusResolution;
use Nabilet\Modules\Events\Domain\EventSalesStatusResolver;
use Nabilet\Modules\Events\Domain\EventStatus;
use Nabilet\Modules\Events\Domain\SessionSalesFacts;
use Nabilet\Modules\Sessions\StateMachines\SessionStateMachine;
use Nabilet\Tests\Support\TestCase;

/**
 * Эффективный статус продаж мероприятия — чистое правило без БД и фреймворка.
 *
 * ПОЧЕМУ ОТДЕЛЬНЫЙ UNIT-ТЕСТ. Резолвер решает, что увидит покупатель на
 * карточке: можно ли нажать «Купить», почему нельзя и к какому сеансу
 * относится дата. Он не читает модель и не ходит в БД, поэтому проверяется
 * здесь, а Feature-тест ниже закрепляет, что `EventResource` действительно
 * отдаёт эти значения через API.
 */
final class EventSalesStatusResolverTest extends TestCase
{
    private const NOW = '2026-12-15 12:00:00';

    private function resolver(): EventSalesStatusResolver
    {
        return new EventSalesStatusResolver();
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::NOW);
    }

    private function event(
        string $status = EventStatus::PUBLISHED,
        ?int $minPriceAmount = 500_000,
    ): EventSalesFacts {
        return new EventSalesFacts($status, $minPriceAmount);
    }

    /**
     * @param  list<array{available_quantity: int, price_amount: int}>  $inventoryItems
     */
    private function session(
        string $status = SessionStateMachine::ON_SALE,
        ?string $startsAt = '2026-12-20 19:00:00',
        ?string $salesStartAt = '2026-12-01 10:00:00',
        ?string $salesEndAt = '2026-12-19 23:59:59',
        ?int $availableSeatsCount = 5,
        array $inventoryItems = [],
        int $id = 10,
    ): SessionSalesFacts {
        return new SessionSalesFacts(
            id: $id,
            status: $status,
            startsAt: $startsAt !== null ? new DateTimeImmutable($startsAt) : null,
            salesStartAt: $salesStartAt !== null ? new DateTimeImmutable($salesStartAt) : null,
            salesEndAt: $salesEndAt !== null ? new DateTimeImmutable($salesEndAt) : null,
            availableSeatsCount: $availableSeatsCount,
            inventoryItems: $inventoryItems,
        );
    }

    private function assertResolution(
        EventSalesStatusResolution $resolution,
        string $status,
        ?int $sessionId,
        string $message = '',
    ): void {
        $this->assertSame($status, $resolution->status, $message . ' status');
        $this->assertSame($sessionId, $resolution->sessionId, $message . ' sessionId');
    }

    public function test_published_on_sale_session_with_open_window_reports_on_sale(): void
    {
        $event = $this->event();
        $session = $this->session();

        $resolution = $this->resolver()->resolve($event, [$session], $this->now());

        $this->assertResolution($resolution, EventSalesStatus::ON_SALE, 10);
        $this->assertTrue($this->resolver()->isSessionSalesOpen($event, $session, $this->now()));
    }

    public function test_cancelled_event_overrides_an_on_sale_session(): void
    {
        $event = $this->event(EventStatus::CANCELLED);
        $session = $this->session();

        $resolution = $this->resolver()->resolve($event, [$session], $this->now());

        $this->assertResolution($resolution, EventSalesStatus::CANCELLED, null);
        $this->assertFalse(
            $this->resolver()->isSessionSalesOpen($event, $session, $this->now()),
            'Отменённое мероприятие не продаёт даже сеанс в статусе on_sale.'
        );
    }

    public function test_completed_and_archived_events_are_ended(): void
    {
        foreach ([EventStatus::COMPLETED, EventStatus::ARCHIVED] as $status) {
            $resolution = $this->resolver()->resolve(
                $this->event($status),
                [$this->session()],
                $this->now()
            );

            $this->assertResolution($resolution, EventSalesStatus::ENDED, null, $status);
        }
    }

    public function test_draft_and_scheduled_events_report_sales_closed(): void
    {
        foreach ([EventStatus::DRAFT, EventStatus::SCHEDULED] as $status) {
            $resolution = $this->resolver()->resolve(
                $this->event($status),
                [$this->session()],
                $this->now()
            );

            $this->assertResolution($resolution, EventSalesStatus::SALES_CLOSED, null, $status);
        }
    }

    public function test_sales_open_keeps_the_legacy_event_status_allow_list(): void
    {
        // `sales_open` не должен поменять семантику: список допустимых статусов
        // мероприятия прежний (draft/scheduled/published), несмотря на то что
        // карточка для draft/scheduled показывает `sales_closed`.
        $session = $this->session();

        foreach ([EventStatus::DRAFT, EventStatus::SCHEDULED, EventStatus::PUBLISHED] as $status) {
            $this->assertTrue(
                $this->resolver()->isSessionSalesOpen($this->event($status), $session, $this->now()),
                $status
            );
        }

        foreach ([EventStatus::CANCELLED, EventStatus::COMPLETED, EventStatus::ARCHIVED] as $status) {
            $this->assertFalse(
                $this->resolver()->isSessionSalesOpen($this->event($status), $session, $this->now()),
                $status
            );
        }
    }

    public function test_scheduled_session_with_future_sales_start_is_coming_soon(): void
    {
        $event = $this->event();
        $session = $this->session(
            status: SessionStateMachine::SCHEDULED,
            salesStartAt: '2026-12-16 10:00:00',
        );

        $resolution = $this->resolver()->resolve($event, [$session], $this->now());

        $this->assertResolution($resolution, EventSalesStatus::COMING_SOON, 10);
        $this->assertFalse($this->resolver()->isSessionSalesOpen($event, $session, $this->now()));
    }

    public function test_on_sale_session_with_future_sales_start_is_coming_soon_and_not_on_sale(): void
    {
        $event = $this->event();
        $session = $this->session(salesStartAt: '2026-12-16 10:00:00');

        $resolution = $this->resolver()->resolve($event, [$session], $this->now());

        $this->assertResolution($resolution, EventSalesStatus::COMING_SOON, 10);
        $this->assertFalse(
            $this->resolver()->isSessionSalesOpen($event, $session, $this->now()),
            'Сеанс on_sale с ещё не открытым окном купить нельзя.'
        );
    }

    public function test_on_sale_session_with_zero_seats_reports_sold_out(): void
    {
        $event = $this->event();
        $session = $this->session(availableSeatsCount: 0);

        $resolution = $this->resolver()->resolve($event, [$session], $this->now());

        $this->assertResolution($resolution, EventSalesStatus::SOLD_OUT, 10);
        $this->assertFalse($this->resolver()->isSessionSalesOpen($event, $session, $this->now()));
    }

    public function test_sold_out_session_status_reports_sold_out(): void
    {
        $event = $this->event();
        $session = $this->session(status: SessionStateMachine::SOLD_OUT, availableSeatsCount: 5);

        $resolution = $this->resolver()->resolve($event, [$session], $this->now());

        $this->assertResolution($resolution, EventSalesStatus::SOLD_OUT, 10);
        $this->assertFalse($this->resolver()->isSessionSalesOpen($event, $session, $this->now()));
    }

    public function test_closed_sales_window_reports_sales_closed_even_with_seats_left(): void
    {
        $event = $this->event();
        $session = $this->session(salesEndAt: '2026-12-14 23:59:59', availableSeatsCount: 5);

        $resolution = $this->resolver()->resolve($event, [$session], $this->now());

        $this->assertResolution($resolution, EventSalesStatus::SALES_CLOSED, 10);
        $this->assertFalse($this->resolver()->isSessionSalesOpen($event, $session, $this->now()));
    }

    public function test_closed_session_reports_sales_closed(): void
    {
        $event = $this->event();
        $session = $this->session(status: SessionStateMachine::CLOSED, availableSeatsCount: 5);

        $resolution = $this->resolver()->resolve($event, [$session], $this->now());

        $this->assertResolution($resolution, EventSalesStatus::SALES_CLOSED, 10);
    }

    public function test_non_positive_min_price_reports_sales_closed_not_on_sale(): void
    {
        $event = $this->event(minPriceAmount: 0);
        $session = $this->session();

        $resolution = $this->resolver()->resolve($event, [$session], $this->now());

        $this->assertResolution($resolution, EventSalesStatus::SALES_CLOSED, 10);
        $this->assertFalse($this->resolver()->isSessionSalesOpen($event, $session, $this->now()));
    }

    public function test_unknown_min_price_keeps_legacy_on_sale_behavior(): void
    {
        // Админские пути не считают `min_price_amount`; прежний гейт в этом
        // случае не блокировал продажу, и новый статус не должен её закрывать.
        $event = $this->event(minPriceAmount: null);
        $session = $this->session();

        $resolution = $this->resolver()->resolve($event, [$session], $this->now());

        $this->assertResolution($resolution, EventSalesStatus::ON_SALE, 10);
    }

    public function test_inventory_fallback_counts_only_items_with_positive_price_and_stock(): void
    {
        $event = $this->event();
        $session = $this->session(
            availableSeatsCount: null,
            inventoryItems: [
                ['available_quantity' => 3, 'price_amount' => 500_00],
                ['available_quantity' => 2, 'price_amount' => 0],
                ['available_quantity' => 0, 'price_amount' => 500_00],
                ['available_quantity' => 1, 'price_amount' => 100_00],
            ],
        );

        $this->assertSame(4, $session->availableSeats());

        $resolution = $this->resolver()->resolve($event, [$session], $this->now());

        $this->assertResolution($resolution, EventSalesStatus::ON_SALE, 10);
    }

    public function test_inventory_fallback_with_only_unpriced_items_reports_sold_out(): void
    {
        $event = $this->event();
        $session = $this->session(
            availableSeatsCount: null,
            inventoryItems: [
                ['available_quantity' => 2, 'price_amount' => 0],
                ['available_quantity' => 0, 'price_amount' => 500_00],
            ],
        );

        $resolution = $this->resolver()->resolve($event, [$session], $this->now());

        $this->assertResolution($resolution, EventSalesStatus::SOLD_OUT, 10);
    }

    public function test_before_open_wins_over_zero_seats(): void
    {
        // Окно ещё не открылось: карточка обещает старт продаж, а не
        // «распродано», даже если остаток уже нулевой.
        $event = $this->event();
        $session = $this->session(
            salesStartAt: '2026-12-16 10:00:00',
            availableSeatsCount: 0,
        );

        $resolution = $this->resolver()->resolve($event, [$session], $this->now());

        $this->assertResolution($resolution, EventSalesStatus::COMING_SOON, 10);
    }

    public function test_closed_window_wins_over_zero_seats(): void
    {
        // После закрытия окна это «продажи закрыты», а не «всё продано».
        $event = $this->event();
        $session = $this->session(
            salesEndAt: '2026-12-14 23:59:59',
            availableSeatsCount: 0,
        );

        $resolution = $this->resolver()->resolve($event, [$session], $this->now());

        $this->assertResolution($resolution, EventSalesStatus::SALES_CLOSED, 10);
    }

    public function test_published_event_without_sessions_is_coming_soon(): void
    {
        $resolution = $this->resolver()->resolve($this->event(), [], $this->now());

        $this->assertResolution($resolution, EventSalesStatus::COMING_SOON, null);
    }

    public function test_only_past_sessions_report_ended(): void
    {
        $resolution = $this->resolver()->resolve(
            $this->event(),
            [$this->session(startsAt: '2026-12-14 19:00:00', id: 10)],
            $this->now()
        );

        $this->assertResolution($resolution, EventSalesStatus::ENDED, null);
    }

    public function test_past_sessions_are_ignored_and_nearest_future_session_is_selected(): void
    {
        // Порядок намеренно не по дате: как пришло из БД, так и передали.
        $sessions = [
            $this->session(startsAt: '2026-12-25 19:00:00', id: 1),
            $this->session(startsAt: '2026-12-14 19:00:00', id: 2),
            $this->session(startsAt: '2026-12-17 19:00:00', id: 3),
        ];

        $resolution = $this->resolver()->resolve($this->event(), $sessions, $this->now());

        $this->assertResolution($resolution, EventSalesStatus::ON_SALE, 3);
    }

    public function test_cancelled_future_session_is_skipped_when_another_future_exists(): void
    {
        $sessions = [
            $this->session(
                status: SessionStateMachine::CANCELLED,
                startsAt: '2026-12-16 19:00:00',
                id: 1,
            ),
            $this->session(startsAt: '2026-12-18 19:00:00', id: 2),
        ];

        $resolution = $this->resolver()->resolve($this->event(), $sessions, $this->now());

        $this->assertResolution($resolution, EventSalesStatus::ON_SALE, 2);
    }

    public function test_completed_future_session_is_skipped_when_another_future_exists(): void
    {
        $sessions = [
            $this->session(
                status: SessionStateMachine::COMPLETED,
                startsAt: '2026-12-16 19:00:00',
                id: 1,
            ),
            $this->session(startsAt: '2026-12-18 19:00:00', id: 2),
        ];

        $resolution = $this->resolver()->resolve($this->event(), $sessions, $this->now());

        $this->assertResolution($resolution, EventSalesStatus::ON_SALE, 2);
    }

    public function test_cancelled_future_session_is_reported_when_no_other_future_remains(): void
    {
        $resolution = $this->resolver()->resolve(
            $this->event(),
            [$this->session(status: SessionStateMachine::CANCELLED, id: 7)],
            $this->now()
        );

        // id отменённого сеанса нужен фронту: по нему карточка показывает дату
        // и подпись «Сеанс отменён» (event.status при этом остаётся published).
        $this->assertResolution($resolution, EventSalesStatus::CANCELLED, 7);
    }

    public function test_completed_future_session_alone_reports_sales_closed(): void
    {
        $resolution = $this->resolver()->resolve(
            $this->event(),
            [$this->session(status: SessionStateMachine::COMPLETED, id: 7)],
            $this->now()
        );

        $this->assertResolution($resolution, EventSalesStatus::SALES_CLOSED, 7);
    }

    public function test_sales_open_and_on_sale_status_never_contradict(): void
    {
        $event = $this->event();
        $scenarios = [
            'on_sale' => [$this->session(id: 1), EventSalesStatus::ON_SALE],
            'coming_soon' => [
                $this->session(id: 2, salesStartAt: '2026-12-16 10:00:00'),
                EventSalesStatus::COMING_SOON,
            ],
            'sold_out' => [$this->session(id: 3, availableSeatsCount: 0), EventSalesStatus::SOLD_OUT],
            'sales_closed' => [
                $this->session(id: 4, salesEndAt: '2026-12-14 23:59:59'),
                EventSalesStatus::SALES_CLOSED,
            ],
            'closed' => [
                $this->session(id: 5, status: SessionStateMachine::CLOSED),
                EventSalesStatus::SALES_CLOSED,
            ],
            'cancelled_session' => [
                $this->session(id: 6, status: SessionStateMachine::CANCELLED),
                EventSalesStatus::CANCELLED,
            ],
            'scheduled' => [
                $this->session(id: 7, status: SessionStateMachine::SCHEDULED),
                EventSalesStatus::COMING_SOON,
            ],
        ];

        foreach ($scenarios as $name => [$session, $expectedStatus]) {
            $resolution = $this->resolver()->resolve($event, [$session], $this->now());

            $this->assertSame($expectedStatus, $resolution->status, $name);
            $this->assertSame(
                $expectedStatus === EventSalesStatus::ON_SALE,
                $this->resolver()->isSessionSalesOpen($event, $session, $this->now()),
                $name . ': sales_open обязан совпадать с on_sale'
            );
        }
    }
}
