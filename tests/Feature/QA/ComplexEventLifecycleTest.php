<?php

declare(strict_types=1);

namespace Tests\Feature\QA;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Nabilet\Core\Tenancy\OrganizationContext;
use Nabilet\Modules\Analytics\Services\AnalyticsReportService;
use Nabilet\Modules\Cart\Support\CartToken;
use Nabilet\Modules\Payments\Providers\PaymentProviderInterface;
use Nabilet\Modules\Payments\Services\PaymentProviderRegistry;
use Nabilet\Modules\Tickets\Services\TicketTemplateService;
use Nabilet\Tests\Support\ScriptedPaymentProvider;
use Nabilet\Tests\Support\TestEventsFixtures;
use Tests\TestCase;

/**
 * Комплексные сценарии QA на трёх тестовых мероприятиях:
 * «Вавилон» (300 standing), «Театр СурГУ» (400 мест, 3 зоны),
 * «Филармония» (600 мест, 5 зон, 2 сеанса).
 *
 * Все покупки идут реальным гостевым HTTP-путём: корзина → заказ → платёж →
 * вебхук → билеты. Платёжный провайдер — скриптовая заглушка, реальные деньги
 * не участвуют.
 */
final class ComplexEventLifecycleTest extends TestCase
{
    use RefreshDatabase;
    use TestEventsFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'nabilet.payment.demo_mode' => true,
            'nabilet.payment.yookassa.webhook_ip_allowlist' => ['127.0.0.1'],
            'nabilet.payment.yookassa.webhook_secret' => null,
        ]);
        Queue::fake();

        $this->app->make(PaymentProviderRegistry::class)
            ->register('yookassa', fn (): PaymentProviderInterface => new ScriptedPaymentProvider());
    }

    /* ------------------------------------------------------------------ */
    /* Этап 2: форма трёх тестовых мероприятий                            */
    /* ------------------------------------------------------------------ */

    public function test_three_test_events_have_the_required_capacity_and_price_zones(): void
    {
        $orgId = $this->seedQaOrganization('QA: три мероприятия');

        $babylon = $this->seedBabylonEvent($orgId);
        $babylonItems = DB::table('inventory_items')->where('session_id', $babylon['session_id'])->get();
        self::assertCount(1, $babylonItems);
        self::assertSame('standing', $babylonItems[0]->type);
        self::assertSame(300, (int) $babylonItems[0]->capacity);
        self::assertSame(300, (int) $babylonItems[0]->available_quantity);
        self::assertSame(3_000_000, (int) $babylonItems[0]->price_amount);

        $surgu = $this->seedSurguEvent($orgId);
        $surguItems = DB::table('inventory_items')->where('session_id', $surgu['session_id'])->get();
        self::assertCount(400, $surguItems);
        self::assertSame(400, $surguItems->where('type', 'seat')->count());
        $surguPrices = $surguItems->pluck('price_amount')->map(fn ($p) => (int) $p)->unique()->sort()->values()->all();
        self::assertSame([600_000, 1_000_000, 1_500_000], $surguPrices, 'У СурГУ должно быть 3 ценовые зоны');
        self::assertSame(400, DB::table('seats')->whereIn('row_id', DB::table('hall_rows')->whereIn(
            'sector_id',
            DB::table('sectors')->where('schema_version_id', $surgu['schema_version_id'])->pluck('id')
        )->pluck('id'))->count());

        $fil = $this->seedFilarmoniyaEvent($orgId);
        self::assertCount(2, $fil['session_ids']);
        foreach ($fil['session_ids'] as $sessionId) {
            $items = DB::table('inventory_items')->where('session_id', $sessionId)->get();
            self::assertCount(600, $items);
            $prices = $items->pluck('price_amount')->map(fn ($p) => (int) $p)->unique()->sort()->values()->all();
            self::assertCount(5, $prices, 'У Филармонии должно быть 5 ценовых зон');
            self::assertSame(600, (int) $items->sum('capacity'));
        }
        // Геометрия общая на два сеанса, инвентарь — разный.
        self::assertSame(600, DB::table('seats')->whereIn('row_id', DB::table('hall_rows')->whereIn(
            'sector_id',
            DB::table('sectors')->where('schema_version_id', $fil['schema_version_id'])->pluck('id')
        )->pluck('id'))->count());
        self::assertSame(
            1200,
            DB::table('inventory_items')->whereIn('session_id', $fil['session_ids'])->count(),
            'Два сеанса должны иметь по 600 независимых позиций инвентаря'
        );
        self::assertSame(
            5,
            DB::table('sectors')->where('schema_version_id', $fil['schema_version_id'])->count(),
            'Второй сеанс не должен дублировать секторы схемы'
        );
    }

    /* ------------------------------------------------------------------ */
    /* Вместимость standing и выпуск билетов                              */
    /* ------------------------------------------------------------------ */

    public function test_standing_capacity_is_enforced_and_group_purchase_issues_tickets(): void
    {
        $orgId = $this->seedQaOrganization('QA: Вавилон');
        $fixture = $this->seedBabylonEvent($orgId);
        $item = DB::table('inventory_items')->where('session_id', $fixture['session_id'])->first();

        $purchase = $this->purchase($fixture['session_id'], [
            ['inventory_item_id' => (int) $item->id, 'quantity' => 3],
        ]);

        self::assertSame(3 * 3_000_000, $purchase['total']);
        self::assertSame(297, (int) DB::table('inventory_items')->where('id', $item->id)->value('available_quantity'));
        self::assertSame('paid', (string) DB::table('orders')->where('id', $purchase['order_id'])->value('status'));

        $tickets = DB::table('tickets')->where('order_id', $purchase['order_id'])->get();
        self::assertCount(3, $tickets);
        self::assertSame(3, $tickets->where('status', 'issued')->count());
        self::assertSame(3, $tickets->pluck('qr_payload')->filter()->unique()->count());

        // Один билет = одна позиция: сумма позиций равна итогу заказа, а не утроенной цене.
        $items = DB::table('order_items')->where('order_id', $purchase['order_id'])->get();
        self::assertCount(3, $items);
        self::assertSame([3_000_000], $items->pluck('total_amount')->map(fn ($v) => (int) $v)->unique()->values()->all());
        self::assertSame($purchase['total'], (int) $items->sum('total_amount'));

        // Остаток 2 билета: попытка купить 3 обязана быть отвергнута без списания.
        DB::table('inventory_items')->where('id', $item->id)->update(['available_quantity' => 2]);
        $ordersBefore = DB::table('orders')->count();

        $token = 'qa-' . bin2hex(random_bytes(14));
        $headers = [CartToken::HEADER => $token];
        $cart = $this->postJson('/api/v1/carts', ['session_id' => $fixture['session_id']], $headers)->assertCreated();
        $cartId = (string) $cart->json('data.id');

        $over = $this->postJson("/api/v1/carts/{$cartId}/items", [
            'inventory_item_id' => (int) $item->id,
            'quantity' => 3,
        ], $headers);
        self::assertSame(409, $over->status(), 'Переполнение standing-зоны должно давать 409: ' . $over->getContent());
        self::assertSame(2, (int) DB::table('inventory_items')->where('id', $item->id)->value('available_quantity'));
        self::assertSame($ordersBefore, DB::table('orders')->count());
    }

    /* ------------------------------------------------------------------ */
    /* Цены, подмена стоимости, недоплата                                 */
    /* ------------------------------------------------------------------ */

    public function test_client_price_tampering_is_ignored_and_underpayment_issues_no_tickets(): void
    {
        $orgId = $this->seedQaOrganization('QA: СурГУ');
        $fixture = $this->seedSurguEvent($orgId);
        $sessionId = $fixture['session_id'];

        $items = DB::table('inventory_items')->where('session_id', $sessionId)->orderBy('id')->get();
        $onePerZone = $items->groupBy('price_amount')->map(fn ($group) => $group->first())->values();
        self::assertCount(3, $onePerZone);

        $token = 'qa-' . bin2hex(random_bytes(14));
        $headers = [CartToken::HEADER => $token];
        $cart = $this->postJson('/api/v1/carts', ['session_id' => $sessionId], $headers)->assertCreated();
        $cartId = (string) $cart->json('data.id');

        foreach ($onePerZone as $zoneItem) {
            // Клиент пытается подменить цену в теле запроса.
            $res = $this->postJson("/api/v1/carts/{$cartId}/items", [
                'inventory_item_id' => (int) $zoneItem->id,
                'quantity' => 1,
                'price_amount' => 1,
                'price' => 1,
                'unit_price' => 1,
            ], $headers);
            self::assertSame(201, $res->status(), (string) $res->getContent());
        }

        $email = 'tamper-' . Str::lower(Str::random(5)) . '@example.test';
        $checkout = $this->postJson('/api/v1/cart/checkout', [
            'session_id' => $sessionId,
            'customer_email' => $email,
            'customer_email_confirmation' => $email,
            'customer_name' => 'Покупатель Подмена',
        ], $headers);
        self::assertSame(200, $checkout->status(), (string) $checkout->getContent());
        $orderPublicId = (string) $checkout->json('data.order_id');
        $order = DB::table('orders')->where('public_id', $orderPublicId)->first();
        self::assertNotNull($order);

        $expectedTotal = 1_500_000 + 1_000_000 + 600_000;
        self::assertSame($expectedTotal, (int) $order->total_amount, 'Итог должен считаться по ценам сервера');
        self::assertSame(3, DB::table('order_items')->where('order_id', $order->id)->count());

        $payment = $this->postJson('/api/v1/payments', [
            'order_id' => $orderPublicId,
            'idempotency_key' => 'qa-pay-' . $orderPublicId,
        ], $headers)->assertCreated();
        $providerPaymentId = (string) $payment->json('data.payment.provider_payment_id');

        $this->postWebhook($providerPaymentId, $expectedTotal)->assertOk();

        self::assertSame('paid', (string) DB::table('orders')->where('id', $order->id)->value('status'));
        self::assertSame(3, DB::table('tickets')->where('order_id', $order->id)->count());
        $sold = DB::table('inventory_items')->whereIn('id', $onePerZone->pluck('id')->all())->get();
        self::assertSame(3, $sold->where('status', 'sold')->count());
        self::assertSame(3, $sold->where('available_quantity', 0)->count());

        // Недоплата: вебхук с суммой 1 ₽ не должен оплатить заказ и выдать билет.
        $cheap = DB::table('inventory_items')
            ->where('session_id', $sessionId)
            ->where('price_amount', 600_000)
            ->where('status', 'available')
            ->whereNotIn('id', $onePerZone->pluck('id')->all())
            ->first();
        self::assertNotNull($cheap);

        $underpaid = $this->purchase($sessionId, [
            ['inventory_item_id' => (int) $cheap->id, 'quantity' => 1],
        ], webhookAmount: '1.00');

        self::assertNotSame('paid', (string) DB::table('orders')->where('id', $underpaid['order_id'])->value('status'));
        self::assertSame(0, DB::table('tickets')->where('order_id', $underpaid['order_id'])->count());
        self::assertSame(1, DB::table('refunds')->where('payment_id', $underpaid['payment_id'])->count(), 'Недоплата должна уйти в автовозврат');
    }

    /* ------------------------------------------------------------------ */
    /* Независимость сеансов                                              */
    /* ------------------------------------------------------------------ */

    public function test_two_sessions_of_the_same_event_have_independent_inventory(): void
    {
        $orgId = $this->seedQaOrganization('QA: Филармония');
        $fixture = $this->seedFilarmoniyaEvent($orgId);
        [$firstSessionId, $secondSessionId] = $fixture['session_ids'];

        $firstItem = DB::table('inventory_items')->where('session_id', $firstSessionId)->orderBy('id')->first();
        $secondItem = DB::table('inventory_items')
            ->where('session_id', $secondSessionId)
            ->where('seat_id', $firstItem->seat_id)
            ->first();
        self::assertNotNull($secondItem, 'Одно и то же место должно существовать в обоих сеансах');
        self::assertNotSame((int) $firstItem->id, (int) $secondItem->id);

        $purchase = $this->purchase($firstSessionId, [
            ['inventory_item_id' => (int) $firstItem->id, 'quantity' => 1],
        ]);
        self::assertSame((int) $firstItem->price_amount, $purchase['total']);

        self::assertSame('sold', (string) DB::table('inventory_items')->where('id', $firstItem->id)->value('status'));
        $secondAfter = DB::table('inventory_items')->where('id', $secondItem->id)->first();
        self::assertSame('available', (string) $secondAfter->status, 'Продажа в первом сеансе не должна менять второй');
        self::assertSame(1, (int) $secondAfter->available_quantity);

        // То же место во втором сеансе покупается независимо.
        $secondPurchase = $this->purchase($secondSessionId, [
            ['inventory_item_id' => (int) $secondItem->id, 'quantity' => 1],
        ]);
        self::assertSame((int) $secondItem->price_amount, $secondPurchase['total']);
        self::assertSame('sold', (string) DB::table('inventory_items')->where('id', $secondItem->id)->value('status'));
        self::assertSame(2, DB::table('tickets')->whereIn('order_id', [$purchase['order_id'], $secondPurchase['order_id']])->count());
    }

    /* ------------------------------------------------------------------ */
    /* Повторный webhook и оплата после истечения брони                   */
    /* ------------------------------------------------------------------ */

    public function test_replayed_webhook_does_not_pay_twice_or_issue_extra_tickets(): void
    {
        $orgId = $this->seedQaOrganization('QA: вебхук');
        $fixture = $this->seedBabylonEvent($orgId);
        $item = DB::table('inventory_items')->where('session_id', $fixture['session_id'])->first();

        $purchase = $this->purchase($fixture['session_id'], [
            ['inventory_item_id' => (int) $item->id, 'quantity' => 1],
        ]);

        $this->postWebhook($purchase['provider_payment_id'], $purchase['total'])->assertOk();
        $this->postWebhook($purchase['provider_payment_id'], $purchase['total'])->assertOk();

        self::assertSame(1, DB::table('payments')->where('order_id', $purchase['order_id'])->count());
        self::assertSame(1, DB::table('payment_transactions')->where('payment_id', $purchase['payment_id'])->where('type', 'capture')->count());
        self::assertSame(1, DB::table('tickets')->where('order_id', $purchase['order_id'])->count());
        self::assertSame('paid', (string) DB::table('orders')->where('id', $purchase['order_id'])->value('status'));
        self::assertSame(299, (int) DB::table('inventory_items')->where('id', $item->id)->value('available_quantity'));
    }

    /* ------------------------------------------------------------------ */
    /* Возвраты                                                            */
    /* ------------------------------------------------------------------ */

    public function test_repeated_refund_does_not_refund_twice(): void
    {
        $orgId = $this->seedQaOrganization('QA: возврат');
        $fixture = $this->seedSurguEvent($orgId);
        $item = DB::table('inventory_items')->where('session_id', $fixture['session_id'])
            ->where('price_amount', 1_000_000)->first();

        $purchase = $this->purchase($fixture['session_id'], [
            ['inventory_item_id' => (int) $item->id, 'quantity' => 1],
        ]);
        $this->actingAsStaff($orgId);

        $first = $this->postJson("/api/v1/admin/orders/{$purchase['order_public_id']}/refund", [
            'reason' => 'QA: полный возврат',
        ]);
        self::assertSame(200, $first->status(), (string) $first->getContent());

        self::assertSame('refunded', (string) DB::table('orders')->where('id', $purchase['order_id'])->value('status'));
        self::assertSame(1, DB::table('refunds')->where('payment_id', $purchase['payment_id'])->count());
        self::assertSame($purchase['total'], (int) DB::table('refunds')->where('payment_id', $purchase['payment_id'])->sum('amount'));
        self::assertSame('refunded', (string) DB::table('tickets')->where('order_id', $purchase['order_id'])->value('status'));

        $second = $this->postJson("/api/v1/admin/orders/{$purchase['order_public_id']}/refund", [
            'reason' => 'QA: повторный возврат',
        ]);
        self::assertGreaterThanOrEqual(400, $second->status(), 'Повторный возврат должен быть отвергнут');
        self::assertSame(1, DB::table('refunds')->where('payment_id', $purchase['payment_id'])->count());
        self::assertSame($purchase['total'], (int) DB::table('refunds')->where('payment_id', $purchase['payment_id'])->sum('amount'));
    }

    /* ------------------------------------------------------------------ */
    /* QR и контроль входа                                                */
    /* ------------------------------------------------------------------ */

    public function test_second_scan_of_the_same_ticket_is_rejected(): void
    {
        $orgId = $this->seedQaOrganization('QA: вход');
        $fixture = $this->seedBabylonEvent($orgId);
        $item = DB::table('inventory_items')->where('session_id', $fixture['session_id'])->first();

        $purchase = $this->purchase($fixture['session_id'], [
            ['inventory_item_id' => (int) $item->id, 'quantity' => 1],
        ]);
        $ticket = DB::table('tickets')->where('order_id', $purchase['order_id'])->first();
        self::assertNotNull($ticket);
        self::assertNotEmpty($ticket->qr_payload);

        $this->actingAsStaff($orgId);
        $device = $this->postJson('/api/v1/admin/checkin/devices', [
            'organization_id' => $orgId,
            'name' => 'QA-вход',
        ])->assertCreated();
        $deviceToken = (string) $device->json('data.token');

        $first = $this->withToken($deviceToken)->postJson('/api/v1/checkin/use', [
            'qr_payload' => $ticket->qr_payload,
            'session_id' => $fixture['session_id'],
            'client_scan_id' => '11111111-2222-4333-8444-555555555551',
        ]);
        self::assertSame(200, $first->status(), (string) $first->getContent());
        self::assertSame('valid', $first->json('data.result'));

        $second = $this->withToken($deviceToken)->postJson('/api/v1/checkin/use', [
            'qr_payload' => $ticket->qr_payload,
            'session_id' => $fixture['session_id'],
            'client_scan_id' => '11111111-2222-4333-8444-555555555552',
        ]);
        self::assertSame(409, $second->status(), (string) $second->getContent());
        self::assertSame('already_used', $second->json('data.result'));

        self::assertSame('used', (string) DB::table('tickets')->where('id', $ticket->id)->value('status'));
        self::assertSame(1, DB::table('ticket_scans')->where('ticket_id', $ticket->id)->where('result', 'admitted')->count());
        self::assertSame(2, DB::table('ticket_scans')->where('ticket_id', $ticket->id)->count());
    }

    /* ------------------------------------------------------------------ */
    /* Изменение схемы после начала продаж                                */
    /* ------------------------------------------------------------------ */

    public function test_schema_cannot_be_changed_after_sales_begin(): void
    {
        $orgId = $this->seedQaOrganization('QA: схема после продаж');
        $fixture = $this->seedSurguEvent($orgId);
        $item = DB::table('inventory_items')->where('session_id', $fixture['session_id'])->first();

        $this->purchase($fixture['session_id'], [
            ['inventory_item_id' => (int) $item->id, 'quantity' => 1],
        ]);

        // У зала может быть только одна опубликованная версия: чтобы опубликовать
        // новую, прежняя уходит в архив (так же поступает публикация схемы).
        DB::table('hall_schema_versions')
            ->where('id', $fixture['schema_version_id'])
            ->update(['status' => 'archived']);
        $newSchemaId = $this->qaCreatePublishedSchema($orgId, $fixture['venue_id'], $fixture['hall_id'], [
            ['name' => 'Новая зона', 'code' => 'new-zone', 'price' => 900_000, 'from_row' => 1, 'to_row' => 2, 'seats_per_row' => 5],
        ]);
        self::assertNotSame($fixture['schema_version_id'], $newSchemaId);

        $this->actingAsStaff($orgId);
        $inventoryBefore = DB::table('inventory_items')->where('session_id', $fixture['session_id'])->count();

        $response = $this->patchJson("/api/v1/sessions/{$fixture['session_id']}", [
            'schema_version_id' => $newSchemaId,
        ]);
        self::assertSame(409, $response->status(), (string) $response->getContent());
        self::assertSame('SESSION_SCHEMA_HAS_SALES', $response->json('error.code'));

        self::assertSame(
            $fixture['schema_version_id'],
            (int) DB::table('sessions')->where('id', $fixture['session_id'])->value('schema_version_id'),
            'Сеанс не должен переключиться на новую схему после продаж'
        );
        self::assertSame($inventoryBefore, DB::table('inventory_items')->where('session_id', $fixture['session_id'])->count());
    }

    /* ------------------------------------------------------------------ */
    /* IDOR: чужие мероприятия, заказы и сканеры                          */
    /* ------------------------------------------------------------------ */

    public function test_foreign_tenant_and_buyer_cannot_access_foreign_event_or_order(): void
    {
        $orgA = $this->seedQaOrganization('QA: арендатор A');
        $fixture = $this->seedSurguEvent($orgA);
        $item = DB::table('inventory_items')->where('session_id', $fixture['session_id'])->first();

        $purchase = $this->purchase($fixture['session_id'], [
            ['inventory_item_id' => (int) $item->id, 'quantity' => 1],
        ]);

        $orgB = $this->seedQaOrganization('QA: арендатор B');
        $this->actingAsStaff($orgB);

        $this->getJson("/api/v1/orders/{$purchase['order_id']}")
            ->assertNotFound();
        $this->postJson("/api/v1/admin/orders/{$purchase['order_public_id']}/refund", ['reason' => 'чужой возврат'])
            ->assertNotFound();
        $this->patchJson("/api/v1/events/{$fixture['event_id']}", ['title' => 'взлом'])
            ->assertNotFound();
        $this->getJson("/api/v1/events/{$fixture['event_id']}/sales-readiness")
            ->assertNotFound();
        $this->getJson('/api/v1/admin/checkin/devices')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        // Чужой заказ не изменился.
        self::assertSame('paid', (string) DB::table('orders')->where('id', $purchase['order_id'])->value('status'));
        self::assertSame(0, DB::table('refunds')->where('payment_id', $purchase['payment_id'])->count());
        self::assertSame(
            'Театр СурГУ — спектакль',
            (string) DB::table('events')->where('id', $fixture['event_id'])->value('title')
        );

        // Обычный покупатель не видит чужой заказ и не имеет доступа к админке.
        $buyer = $this->seedQaBuyer('idor-buyer@example.test');
        $this->actingAs($buyer, 'api');
        $this->getJson("/api/v1/orders/{$purchase['order_id']}")->assertNotFound();
        $this->postJson("/api/v1/admin/orders/{$purchase['order_public_id']}/refund", ['reason' => 'чужой'])
            ->assertForbidden();
        $this->getJson('/api/v1/admin/checkin/devices')->assertForbidden();
    }

    /* ------------------------------------------------------------------ */
    /* Финансовая согласованность                                         */
    /* ------------------------------------------------------------------ */

    public function test_financial_report_reconciles_with_payments_and_refunds(): void
    {
        $orgId = $this->seedQaOrganization('QA: финансы');
        $babylon = $this->seedBabylonEvent($orgId);
        $surgu = $this->seedSurguEvent($orgId);

        $standing = DB::table('inventory_items')->where('session_id', $babylon['session_id'])->first();
        $paidOne = $this->purchase($babylon['session_id'], [
            ['inventory_item_id' => (int) $standing->id, 'quantity' => 2],
        ]);

        $mid = DB::table('inventory_items')->where('session_id', $surgu['session_id'])
            ->where('price_amount', 1_000_000)->first();
        $paidTwo = $this->purchase($surgu['session_id'], [
            ['inventory_item_id' => (int) $mid->id, 'quantity' => 1],
        ]);

        $cheap = DB::table('inventory_items')->where('session_id', $surgu['session_id'])
            ->where('price_amount', 600_000)->first();
        $refunded = $this->purchase($surgu['session_id'], [
            ['inventory_item_id' => (int) $cheap->id, 'quantity' => 1],
        ]);

        $this->actingAsStaff($orgId);
        $this->postJson("/api/v1/admin/orders/{$refunded['order_public_id']}/refund", ['reason' => 'QA-возврат'])
            ->assertOk();

        $report = $this->app->make(AnalyticsReportService::class);
        $metrics = $report->metrics(now()->subDay());

        $paidInDb = (int) DB::table('orders')->where('status', 'paid')->sum('total_amount');
        self::assertSame(6_000_000 + 1_000_000, $paidInDb);
        self::assertSame($paidInDb, $metrics['totalSales'], 'Выручка отчёта обязана совпадать с оплаченными заказами');
        self::assertSame(3, $metrics['totalOrders']);
        self::assertSame(4, $metrics['totalTicketsSold']);

        $refundSum = (int) DB::table('refunds')->sum('amount');
        self::assertSame(600_000, $refundSum);
        self::assertSame(0, DB::table('orders')->where('id', $refunded['order_id'])->where('status', 'paid')->count());

        // Деньги: получено провайдером минус возвраты = выручке отчёта.
        $received = (int) DB::table('payments')
            ->whereIn('status', ['succeeded', 'partially_refunded', 'refunded'])
            ->sum('amount');
        self::assertSame(7_600_000, $received);
        self::assertSame($metrics['totalSales'], $received - $refundSum);

        $top = $report->topEvents(now()->subDay());
        $topRevenue = (int) $top->sum('revenue');
        self::assertSame($metrics['totalSales'], $topRevenue, 'Сумма выручки по мероприятиям должна сходиться с итогом');

        $byDay = $report->salesByDay(now()->subDay());
        self::assertCount(1, $byDay);
        self::assertSame(3, $byDay[0]['orders']);
        self::assertSame((float) $metrics['totalSales'], $byDay[0]['revenue']);

        // Подтверждаем, что тестовые заказы оплачены разными суммами.
        self::assertSame(6_000_000, $paidOne['total']);
        self::assertSame(1_000_000, $paidTwo['total']);
    }

    /* ------------------------------------------------------------------ */
    /* Готовность к продажам и повторное использование сущностей          */
    /* ------------------------------------------------------------------ */

    public function test_sales_readiness_reports_missing_settings_and_entities_are_reused(): void
    {
        $orgId = $this->seedQaOrganization('QA: переиспользование');
        $this->actingAsStaff($orgId);

        $draft = $this->postJson('/api/v1/events', [
            'title' => 'Черновик без зала',
            'slug' => 'qa-draft-' . Str::lower(Str::random(6)),
        ])->assertCreated();
        $draftId = (int) $draft->json('data.id');

        $readiness = $this->getJson("/api/v1/events/{$draftId}/sales-readiness")->assertOk();
        $data = $readiness->json('data');
        self::assertFalse($data['ready']);
        self::assertFalse($data['checks']['has_venue']);
        self::assertArrayHasKey('has_venue', $data['labels'], 'У проверки должна быть человеческая подпись');
        self::assertArrayHasKey('has_venue', $data['steps'], 'У проверки должен быть номер шага мастера');
        self::assertArrayHasKey('has_venue', $data['messages'], 'Недостающая настройка должна быть названа');

        $fil = $this->seedFilarmoniyaEvent($orgId);
        $templateId = (int) DB::table('events')->where('id', $fil['event_id'])->value('ticket_template_id');
        self::assertGreaterThan(0, $templateId);
        self::assertSame(
            $templateId,
            (int) DB::table('events')->where('id', $draftId)->value('ticket_template_id'),
            'Шаблон билета по умолчанию должен переиспользоваться новыми мероприятиями'
        );
        self::assertSame(
            $templateId,
            (int) $this->app->make(TicketTemplateService::class)->ensureDefaultTemplate($orgId)->id
        );

        $this->postJson("/api/v1/events/{$fil['event_id']}/duplicate")
            ->assertCreated();
        $copyId = (int) DB::table('events')->orderByDesc('id')->value('id');
        self::assertNotSame($fil['event_id'], $copyId);

        $copySessions = DB::table('sessions')->where('event_id', $copyId)->orderBy('id')->get();
        self::assertCount(2, $copySessions);
        foreach ($copySessions as $copySession) {
            self::assertSame((int) $fil['schema_version_id'], (int) $copySession->schema_version_id);
            self::assertSame((int) $fil['venue_id'], (int) $copySession->venue_id);
        }
        self::assertSame(
            1200,
            DB::table('inventory_items')->whereIn('session_id', $copySessions->pluck('id')->all())->count(),
            'Копия должна получить собственный инвентарь на 2 сеанса × 600 мест'
        );
        // Геометрия зала не размножается: та же версия схемы — те же 5 секторов и 600 мест.
        self::assertSame(5, DB::table('sectors')->where('schema_version_id', $fil['schema_version_id'])->count());
        self::assertSame(600, DB::table('seats')->whereIn('row_id', DB::table('hall_rows')->whereIn(
            'sector_id',
            DB::table('sectors')->where('schema_version_id', $fil['schema_version_id'])->pluck('id')
        )->pluck('id'))->count());
        self::assertSame(1, DB::table('ticket_templates')->where('organization_id', $orgId)->count());
    }

    /* ------------------------------------------------------------------ */
    /* Вспомогательные методы                                             */
    /* ------------------------------------------------------------------ */

    /**
     * Полный гостевой путь покупки: корзина → заказ → платёж → вебхук.
     *
     * @param  array<int, array{inventory_item_id: int, quantity: int}>  $items
     * @return array<string, mixed>
     */
    private function purchase(int $sessionId, array $items, ?string $webhookAmount = null): array
    {
        $token = 'qa-' . bin2hex(random_bytes(14));
        $headers = [CartToken::HEADER => $token];

        $cart = $this->postJson('/api/v1/carts', ['session_id' => $sessionId], $headers);
        self::assertSame(201, $cart->status(), (string) $cart->getContent());
        $cartId = (string) $cart->json('data.id');

        foreach ($items as $item) {
            $res = $this->postJson("/api/v1/carts/{$cartId}/items", [
                'inventory_item_id' => (int) $item['inventory_item_id'],
                'quantity' => (int) $item['quantity'],
            ], $headers);
            self::assertSame(201, $res->status(), (string) $res->getContent());
        }

        $email = 'qa-' . Str::lower(Str::random(8)) . '@example.test';
        $checkout = $this->postJson('/api/v1/cart/checkout', [
            'session_id' => $sessionId,
            'customer_email' => $email,
            'customer_email_confirmation' => $email,
            'customer_name' => 'Тестовый Покупатель',
        ], $headers);
        self::assertSame(200, $checkout->status(), (string) $checkout->getContent());

        $orderPublicId = (string) $checkout->json('data.order_id');
        $order = DB::table('orders')->where('public_id', $orderPublicId)->first();
        self::assertNotNull($order);
        $total = (int) $order->total_amount;

        $payment = $this->postJson('/api/v1/payments', [
            'order_id' => $orderPublicId,
            'idempotency_key' => 'qa-pay-' . $orderPublicId,
        ], $headers);
        self::assertSame(201, $payment->status(), (string) $payment->getContent());

        $providerPaymentId = (string) $payment->json('data.payment.provider_payment_id');
        $paymentId = (int) DB::table('payments')->where('provider_payment_id', $providerPaymentId)->value('id');
        self::assertGreaterThan(0, $paymentId);

        $this->postWebhook($providerPaymentId, $webhookAmount ?? $total)->assertOk();

        return [
            'headers' => $headers,
            'order_public_id' => $orderPublicId,
            'order_id' => (int) $order->id,
            'total' => $total,
            'payment_id' => $paymentId,
            'provider_payment_id' => $providerPaymentId,
        ];
    }

    private function postWebhook(string $providerPaymentId, string|int $amountMinorOrDecimal): \Illuminate\Testing\TestResponse
    {
        $value = is_int($amountMinorOrDecimal)
            ? number_format($amountMinorOrDecimal / 100, 2, '.', '')
            : (string) $amountMinorOrDecimal;

        return $this->postJson('/api/v1/webhooks/payment/yookassa', [
            'event' => 'payment.succeeded',
            'object' => [
                'id' => $providerPaymentId,
                'status' => 'succeeded',
                'amount' => ['value' => $value, 'currency' => 'RUB'],
            ],
        ]);
    }
}
