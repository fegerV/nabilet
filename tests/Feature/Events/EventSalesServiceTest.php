<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Nabilet\Core\Errors\ConflictError;
use Nabilet\Core\Errors\ValidationError;
use Nabilet\Core\Tenancy\OrganizationContext;
use Nabilet\Modules\Events\Models\Event;
use Nabilet\Modules\Events\Services\EventSalesService;
use Nabilet\Modules\Sessions\Models\Session;
use Nabilet\Modules\Sessions\StateMachines\SessionStateMachine;
use Nabilet\Tests\Support\SellableSeatFixtures;
use Tests\TestCase;

final class EventSalesServiceTest extends TestCase
{
    use RefreshDatabase;
    use SellableSeatFixtures;

    private function service(): EventSalesService
    {
        return app(EventSalesService::class);
    }

    private function seedEventWithPrimary(int $available = 3, int $price = 500000): array
    {
        [$org, $eventId, $sessionId, $inv] = $this->seedSellableSeat(available: $available, priceAmount: $price);

        $session = DB::table('sessions')->where('id', $sessionId)->first();
        DB::table('events')->where('id', $eventId)->update([
            'primary_session_id' => $sessionId,
            'starts_at' => $session->starts_at,
            'venue_id' => $session->venue_id,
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
