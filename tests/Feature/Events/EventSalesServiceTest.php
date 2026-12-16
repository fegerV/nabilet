<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Nabilet\Core\Errors\ConflictError;
use Nabilet\Core\Errors\ValidationError;
use Nabilet\Core\Tenancy\OrganizationContext;
use Nabilet\Modules\Events\Models\Event;
use Nabilet\Modules\Events\Services\EventSalesService;
use Nabilet\Modules\Core\Support\PublicId;
use Nabilet\Modules\Sessions\Models\Session;
use Nabilet\Modules\Sessions\StateMachines\SessionStateMachine;
use Nabilet\Modules\Tickets\Services\TicketTemplateService;
use Nabilet\Tests\Support\SellableSeatFixtures;
use Tests\TestCase;

final class EventSalesServiceTest extends TestCase
{
    use RefreshDatabase;
    use SellableSeatFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        // Тестовое окружение не должно зависеть от `.env`: демо-оплата — явная
        // настройка каждого теста готовности. Тест «без настроенной оплаты»
        // снимает её сам (см. test_readiness_fails_when_payment_is_not_configured).
        Config::set('nabilet.payment.demo_mode', true);
        Config::set('nabilet.payment.yookassa.shop_id', '');
        Config::set('nabilet.payment.yookassa.secret_key', '');
    }

    private function service(): EventSalesService
    {
        return app(EventSalesService::class);
    }

    /** Явно выключить все способы настройки оплаты. */
    private function disablePayment(): void
    {
        Config::set('nabilet.payment.demo_mode', false);
        Config::set('nabilet.payment.yookassa.shop_id', '');
        Config::set('nabilet.payment.yookassa.secret_key', '');
    }

    private function seedEventWithPrimary(int $available = 3, int $price = 500000): array
    {
        [$org, $eventId, $sessionId, $inv] = $this->seedSellableSeat(available: $available, priceAmount: $price);

        $session = DB::table('sessions')->where('id', $sessionId)->first();
        $template = app(TicketTemplateService::class)->ensureDefaultTemplate($org);
        DB::table('events')->where('id', $eventId)->update([
            'primary_session_id' => $sessionId,
            'starts_at' => $session->starts_at,
            'venue_id' => $session->venue_id,
            'ticket_template_id' => $template->id,
        ]);

        return [$org, $eventId, $sessionId, $inv];
    }

    public function test_readiness_is_true_for_a_ready_event(): void
    {
        [, $eventId, ,] = $this->seedEventWithPrimary();

        $event = app(OrganizationContext::class)->withoutScope(fn () => Event::query()->findOrFail($eventId));
        $result = $this->service()->readiness($event);

        $this->assertTrue($result['ready']);
        $this->assertSame(0, $result['unpriced_items']);
    }

    public function test_readiness_fails_when_payment_is_not_configured(): void
    {
        [, $eventId] = $this->seedEventWithPrimary();

        $this->disablePayment();

        $event = app(OrganizationContext::class)->withoutScope(fn () => Event::query()->findOrFail($eventId));
        $result = $this->service()->readiness($event);

        $this->assertFalse($result['ready']);
        $this->assertFalse($result['checks']['payment_configured']);

        $this->expectException(ValidationError::class);
        $this->service()->launch($event);
    }

    public function test_readiness_fails_without_active_ticket_template(): void
    {
        [, $eventId] = $this->seedEventWithPrimary();

        DB::table('events')->where('id', $eventId)->update(['ticket_template_id' => null]);

        $event = app(OrganizationContext::class)->withoutScope(fn () => Event::query()->findOrFail($eventId));
        $result = $this->service()->readiness($event);

        $this->assertFalse($result['ready']);
        $this->assertFalse($result['checks']['ticket_template_active']);
    }

    public function test_readiness_fails_when_event_date_is_in_the_past(): void
    {
        [$org, $eventId, $sessionId] = $this->seedEventWithPrimary();

        $past = now()->subDay()->toDateTimeString();
        DB::table('events')->where('id', $eventId)->update(['starts_at' => $past]);
        DB::table('sessions')->where('id', $sessionId)->update(['starts_at' => $past]);

        $event = app(OrganizationContext::class)->withoutScope(fn () => Event::query()->findOrFail($eventId));
        $result = $this->service()->readiness($event);

        $this->assertFalse($result['ready']);
        $this->assertFalse($result['checks']['event_date_future']);
        $this->assertFalse($result['checks']['has_sellable_sessions']);
    }

    public function test_readiness_fails_when_event_is_cancelled(): void
    {
        [, $eventId] = $this->seedEventWithPrimary();

        DB::table('events')->where('id', $eventId)->update(['status' => 'cancelled']);

        $event = app(OrganizationContext::class)->withoutScope(fn () => Event::query()->findOrFail($eventId));
        $result = $this->service()->readiness($event);

        $this->assertFalse($result['ready']);
        $this->assertFalse($result['checks']['event_status_valid']);
    }

    public function test_readiness_fails_when_sales_window_has_ended(): void
    {
        [, $eventId, $sessionId] = $this->seedEventWithPrimary();

        DB::table('sessions')->where('id', $sessionId)->update([
            'sales_end_at' => now()->subHour()->toDateTimeString(),
        ]);

        $event = app(OrganizationContext::class)->withoutScope(fn () => Event::query()->findOrFail($eventId));
        $result = $this->service()->readiness($event);

        $this->assertFalse($result['ready']);
        $this->assertFalse($result['checks']['sales_window_valid']);
    }

    public function test_readiness_returns_human_readable_labels(): void
    {
        [, $eventId] = $this->seedEventWithPrimary();

        $event = app(OrganizationContext::class)->withoutScope(fn () => Event::query()->findOrFail($eventId));
        $result = $this->service()->readiness($event);

        foreach (array_keys($result['checks']) as $key) {
            $this->assertArrayHasKey($key, $result['labels']);
            $this->assertNotSame('', $result['labels'][$key]);
            $this->assertArrayHasKey($key, $result['steps']);
        }
        $this->assertSame('Есть продаваемый инвентарь', $result['labels']['has_inventory']);
    }

    public function test_launch_keeps_individual_sales_window_and_is_idempotent_for_multiple_sessions(): void
    {
        [$org, $eventId, $sessionId] = $this->seedEventWithPrimary();

        DB::table('sessions')->where('id', $sessionId)->update(['status' => SessionStateMachine::DRAFT]);

        $session = DB::table('sessions')->where('id', $sessionId)->first();
        $now = now()->toDateTimeString();
        $customStart = now()->addDays(3)->toDateTimeString();
        $secondSessionId = (int) DB::table('sessions')->insertGetId([
            'public_id' => PublicId::generate(),
            'organization_id' => $org,
            'event_id' => $eventId,
            'venue_id' => $session->venue_id,
            'hall_id' => $session->hall_id,
            'schema_version_id' => $session->schema_version_id,
            'starts_at' => now()->addDays(2)->toDateTimeString(),
            'sales_start_at' => $customStart,
            'timezone' => 'Asia/Almaty',
            'status' => SessionStateMachine::DRAFT,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $zoneId = DB::table('inventory_items')->where('session_id', $sessionId)->value('standing_zone_id');
        DB::table('inventory_items')->insert([
            'public_id' => PublicId::generate(),
            'organization_id' => $org,
            'session_id' => $secondSessionId,
            'type' => 'standing',
            'standing_zone_id' => $zoneId,
            'price_amount' => 500000,
            'currency' => 'RUB',
            'capacity' => 2,
            'available_quantity' => 2,
            'status' => 'available',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $event = app(OrganizationContext::class)->withoutScope(fn () => Event::query()->findOrFail($eventId));
        $this->service()->launch($event);

        $this->assertSame(SessionStateMachine::ON_SALE, DB::table('sessions')->where('id', $sessionId)->value('status'));
        $this->assertSame(SessionStateMachine::ON_SALE, DB::table('sessions')->where('id', $secondSessionId)->value('status'));
        $asString = static fn ($v): ?string => $v === null ? null : \Illuminate\Support\Carbon::parse($v)->toDateTimeString();
        $this->assertSame($asString($customStart), $asString(DB::table('sessions')->where('id', $secondSessionId)->value('sales_start_at')));
        $firstStart = DB::table('sessions')->where('id', $sessionId)->value('sales_start_at');
        $this->assertNotNull($firstStart);

        // Повторный запуск ничего не переписывает.
        $this->service()->launch($event);
        $this->assertSame($asString($firstStart), $asString(DB::table('sessions')->where('id', $sessionId)->value('sales_start_at')));
        $this->assertSame($asString($customStart), $asString(DB::table('sessions')->where('id', $secondSessionId)->value('sales_start_at')));
    }

    public function test_launch_does_not_open_cancelled_or_completed_sessions(): void
    {
        [$org, $eventId, $sessionId] = $this->seedEventWithPrimary();

        $session = DB::table('sessions')->where('id', $sessionId)->first();
        $now = now()->toDateTimeString();
        $cancelledId = (int) DB::table('sessions')->insertGetId([
            'public_id' => PublicId::generate(),
            'organization_id' => $org,
            'event_id' => $eventId,
            'venue_id' => $session->venue_id,
            'hall_id' => $session->hall_id,
            'schema_version_id' => $session->schema_version_id,
            'starts_at' => now()->addDays(2)->toDateTimeString(),
            'timezone' => 'Asia/Almaty',
            'status' => SessionStateMachine::CANCELLED,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('sessions')->where('id', $sessionId)->update(['status' => SessionStateMachine::DRAFT]);

        $event = app(OrganizationContext::class)->withoutScope(fn () => Event::query()->findOrFail($eventId));
        $this->service()->launch($event);

        $this->assertSame(SessionStateMachine::CANCELLED, DB::table('sessions')->where('id', $cancelledId)->value('status'));
        $this->assertSame(SessionStateMachine::ON_SALE, DB::table('sessions')->where('id', $sessionId)->value('status'));
    }

    public function test_readiness_fails_when_no_primary_session(): void
    {
        [$org, $eventId, $sessionId,] = $this->seedEventWithPrimary();

        DB::table('events')->where('id', $eventId)->update(['primary_session_id' => null]);
        DB::table('sessions')->where('id', $sessionId)->delete();

        $event = app(OrganizationContext::class)->withoutScope(fn () => Event::query()->findOrFail($eventId));
        $result = $this->service()->readiness($event);

        $this->assertFalse($result['ready']);
        $this->assertFalse($result['checks']['has_sessions']);
        $this->assertFalse($result['checks']['has_published_schema']);
    }

    public function test_readiness_fails_when_unpriced_items_exist(): void
    {
        [, $eventId, $sessionId, $inv] = $this->seedEventWithPrimary(price: 0);

        DB::table('inventory_items')->where('id', $inv)->update(['price_amount' => 0]);

        $event = app(OrganizationContext::class)->withoutScope(fn () => Event::query()->findOrFail($eventId));
        $result = $this->service()->readiness($event);

        $this->assertFalse($result['ready']);
        $this->assertFalse($result['checks']['all_prices_positive']);
        $this->assertGreaterThan(0, $result['unpriced_items']);
    }

    public function test_launch_sets_sessions_to_on_sale(): void
    {
        [, $eventId, $sessionId,] = $this->seedEventWithPrimary();

        DB::table('sessions')->where('id', $sessionId)->update(['status' => SessionStateMachine::DRAFT]);

        $event = app(OrganizationContext::class)->withoutScope(fn () => Event::query()->findOrFail($eventId));
        $updated = $this->service()->launch($event);

        $this->assertNotNull($updated);

        $status = DB::table('sessions')->where('id', $sessionId)->value('status');
        $this->assertSame(SessionStateMachine::ON_SALE, $status);
    }

    public function test_launch_with_future_date_sets_scheduled(): void
    {
        [, $eventId, $sessionId,] = $this->seedEventWithPrimary();

        DB::table('sessions')->where('id', $sessionId)->update(['status' => SessionStateMachine::DRAFT]);

        $future = now()->addDays(2)->toDateTimeString();
        $event = app(OrganizationContext::class)->withoutScope(fn () => Event::query()->findOrFail($eventId));
        $this->service()->launch($event, $future);

        $status = DB::table('sessions')->where('id', $sessionId)->value('status');
        $this->assertSame(SessionStateMachine::SCHEDULED, $status);
    }

    public function test_launch_refuses_when_not_ready(): void
    {
        [$org, $eventId, $sessionId, $inv] = $this->seedEventWithPrimary();

        DB::table('inventory_items')->where('id', $inv)->update(['price_amount' => 0]);
        DB::table('sessions')->where('id', $sessionId)->update(['status' => SessionStateMachine::DRAFT]);

        $event = app(OrganizationContext::class)->withoutScope(fn () => Event::query()->findOrFail($eventId));

        $thrown = false;
        try {
            $this->service()->launch($event);
        } catch (ValidationError $e) {
            $thrown = true;
        }

        $this->assertTrue($thrown, 'launch должен отказывать при неготовности');
    }

    public function test_launch_is_idempotent_when_already_on_sale(): void
    {
        [, $eventId, $sessionId,] = $this->seedEventWithPrimary();

        DB::table('sessions')->where('id', $sessionId)->update(['status' => SessionStateMachine::ON_SALE]);
        $beforeStart = DB::table('sessions')->where('id', $sessionId)->value('sales_start_at');

        $event = app(OrganizationContext::class)->withoutScope(fn () => Event::query()->findOrFail($eventId));
        $this->service()->launch($event);

        $afterStart = DB::table('sessions')->where('id', $sessionId)->value('sales_start_at');
        $this->assertSame($beforeStart, $afterStart);
    }

    public function test_launch_rejects_invalid_scheduled_at(): void
    {
        [, $eventId, $sessionId,] = $this->seedEventWithPrimary();

        DB::table('sessions')->where('id', $sessionId)->update(['status' => SessionStateMachine::DRAFT]);

        $event = app(OrganizationContext::class)->withoutScope(fn () => Event::query()->findOrFail($eventId));

        $thrown = false;
        try {
            $this->service()->launch($event, 'not-a-date');
        } catch (ValidationError $e) {
            $thrown = true;
        }

        $this->assertTrue($thrown);
    }

    public function test_stop_sets_sessions_to_closed(): void
    {
        [, $eventId, $sessionId,] = $this->seedEventWithPrimary();

        DB::table('sessions')->where('id', $sessionId)->update(['status' => SessionStateMachine::ON_SALE]);

        $event = app(OrganizationContext::class)->withoutScope(fn () => Event::query()->findOrFail($eventId));
        $this->service()->stop($event);

        $status = DB::table('sessions')->where('id', $sessionId)->value('status');
        $this->assertSame(SessionStateMachine::CLOSED, $status);
    }

    public function test_resume_reopens_closed_sessions(): void
    {
        [, $eventId, $sessionId,] = $this->seedEventWithPrimary();

        DB::table('sessions')->where('id', $sessionId)->update(['status' => SessionStateMachine::CLOSED]);

        $event = app(OrganizationContext::class)->withoutScope(fn () => Event::query()->findOrFail($eventId));
        $this->service()->resume($event);

        $status = DB::table('sessions')->where('id', $sessionId)->value('status');
        $this->assertSame(SessionStateMachine::ON_SALE, $status);
    }

    public function test_resume_does_not_touch_non_closed_sessions(): void
    {
        [, $eventId, $sessionId,] = $this->seedEventWithPrimary();

        DB::table('sessions')->where('id', $sessionId)->update(['status' => SessionStateMachine::COMPLETED]);

        $event = app(OrganizationContext::class)->withoutScope(fn () => Event::query()->findOrFail($eventId));
        $this->service()->resume($event);

        $status = DB::table('sessions')->where('id', $sessionId)->value('status');
        $this->assertSame(SessionStateMachine::COMPLETED, $status);
    }
}
