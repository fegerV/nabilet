<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Nabilet\Core\Errors\DomainRuleViolation;
use Nabilet\Modules\Orders\Models\Order;
use Nabilet\Modules\Orders\Services\OrderService;
use Nabilet\Modules\Orders\StateMachines\OrderStateMachine;
use Nabilet\Modules\Payments\Domain\TransactionType;
use Nabilet\Modules\Payments\Models\Payment;
use Nabilet\Modules\Payments\Providers\PaymentProviderInterface;
use Nabilet\Modules\Payments\Services\PaymentProviderRegistry;
use Nabilet\Modules\Payments\Services\PaymentService;
use Nabilet\Modules\Payments\Services\RefundService;
use Nabilet\Modules\Payments\StateMachines\PaymentStateMachine;
use Nabilet\Modules\Payments\StateMachines\RefundStateMachine;
use Nabilet\Tests\Support\ScriptedPaymentProvider;
use Nabilet\Tests\Support\SellableSeatFixtures;
use RuntimeException;
use Tests\TestCase;

/**
 * Повтор возврата после сбоя или таймаута провайдера.
 *
 * Дефект: компенсационная запись создаётся со статусом failed и тем же
 * public_id (хэш ключа идемпотентности). Повторный вызов с тем же ключом
 * находил её и молча возвращал успех — без перехода failed → processing и без
 * обращения к провайдеру, то есть деньги покупателю не возвращались.
 *
 * Здесь зафиксировано:
 *  - после сбоя провайдера пишется компенсационная запись failed;
 *  - повтор разрешён только через легальный переход failed → processing и
 *    снова вызывает провайдера с тем же Idempotence-Key;
 *  - таймаут не приводит к двойному возврату у провайдера (имитатор
 *    идемпотентности возвращает тот же refund_id);
 *  - повтор уже успешного возврата не обращается к провайдеру;
 *  - отказ валидации компенсацию не создаёт.
 */
class RefundRetryTest extends TestCase
{
    use RefreshDatabase;
    use SellableSeatFixtures;

    private const PRICE = 5_000_000;

    private OrderService $orders;
    private PaymentService $payments;
    private RefundService $refunds;
    private ScriptedPaymentProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        config(['nabilet.payment.demo_mode' => true]);

        $this->orders = $this->app->make(OrderService::class);
        $this->payments = $this->app->make(PaymentService::class);
        $this->refunds = $this->app->make(RefundService::class);
        $this->provider = new ScriptedPaymentProvider();

        $this->app->make(PaymentProviderRegistry::class)
            ->register('yookassa', fn (): PaymentProviderInterface => $this->provider);
    }

    public function test_provider_failure_writes_failed_compensation_and_retry_transitions_failed_to_processing(): void
    {
        $payment = $this->paidPayment();
        $key = 'agent_action_refund_failure_1';

        $this->provider->onRefund = function (array $refundData): array {
            if ($this->provider->refundCalls === 1) {
                throw new RuntimeException('gateway 500');
            }

            return [
                'refund_id' => 'rf-retry-1',
                'status' => 'succeeded',
                'amount' => (int) ($refundData['amount'] ?? 0),
                'provider_data' => [],
            ];
        };

        try {
            $this->refunds->refund($payment->fresh(), self::PRICE, 'возврат', $key);
            $this->fail('сбой провайдера обязан прервать возврат исключением');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Refund processing failed', $e->getMessage());
        }

        $publicId = strtoupper(substr(hash('sha256', $key), 0, 26));
        $failed = DB::table('refunds')->where('payment_id', $payment->id)->first();

        $this->assertNotNull($failed, 'компенсационная запись не создана');
        $this->assertSame($publicId, $failed->public_id);
        $this->assertSame(RefundStateMachine::FAILED, $failed->status);
        $this->assertNotNull($failed->completed_at);

        $this->assertSame(
            1,
            DB::table('payment_transactions')
                ->where('payment_id', $payment->id)
                ->where('provider_event_id', 'refund_failed:' . $publicId)
                ->where('type', TransactionType::FAILURE)
                ->count(),
            'компенсационная транзакция не записана',
        );

        $this->assertSame(1, $this->provider->refundCalls);
        $this->assertSame([], $this->provider->providerRefunds, 'провайдер не должен был провести возврат');

        // Повтор с тем же ключом: не «молчаливый успех», а реальный повтор.
        $this->refunds->refund($payment->fresh(), self::PRICE, 'возврат', $key);

        $retried = DB::table('refunds')->where('payment_id', $payment->id)->first();

        $this->assertSame(1, (int) DB::table('refunds')->where('payment_id', $payment->id)->count());
        $this->assertSame(RefundStateMachine::PROCESSING, $retried->status);
        $this->assertSame('rf-retry-1', $retried->provider_refund_id);
        $this->assertNull($retried->completed_at, 'после перехода failed → processing возврат снова активен');

        $this->assertSame(2, $this->provider->refundCalls, 'повтор обязан снова вызвать провайдера');
        $this->assertSame(
            ['refund_' . $key, 'refund_' . $key],
            array_column($this->provider->refundRequests, 'idempotency_key'),
            'Idempotence-Key обязан быть стабильным между попытками',
        );

        $this->assertSame(
            1,
            DB::table('payment_transactions')
                ->where('payment_id', $payment->id)
                ->where('provider_event_id', 'refund:' . $publicId)
                ->where('type', TransactionType::REFUND)
                ->count(),
        );
        $this->assertSame(
            OrderStateMachine::REFUNDED,
            DB::table('orders')->where('id', $payment->order_id)->value('status'),
        );
    }

    public function test_provider_timeout_retry_does_not_duplicate_refund_at_provider(): void
    {
        $payment = $this->paidPayment();
        $key = 'agent_action_refund_timeout_1';

        $this->provider->onRefund = function (array $refundData): array {
            // Провайдер успел провести возврат, но ответ до нас не дошёл.
            $response = $this->provider->simulateProviderRefund($refundData);

            if ($this->provider->refundCalls === 1) {
                throw new RuntimeException('cURL error 28: Operation timed out');
            }

            return $response;
        };

        try {
            $this->refunds->refund($payment->fresh(), null, 'возврат', $key);
            $this->fail('таймаут обязан прервать возврат исключением');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Operation timed out', $e->getMessage());
        }

        $this->assertSame(RefundStateMachine::FAILED, DB::table('refunds')->where('payment_id', $payment->id)->value('status'));
        $this->assertCount(1, $this->provider->providerRefunds, 'провайдер провёл возврат до обрыва связи');
        $providerRefundId = array_values($this->provider->providerRefunds)[0]['refund_id'];

        // Повтор с тем же ключом должен вернуть ТОТ ЖЕ возврат провайдера,
        // а не создать второй.
        $this->refunds->refund($payment->fresh(), null, 'возврат', $key);

        $this->assertCount(1, $this->provider->providerRefunds, 'повтор создал второй возврат у провайдера');
        $this->assertSame(2, $this->provider->refundCalls);
        $this->assertSame(
            ['refund_' . $key, 'refund_' . $key],
            array_column($this->provider->refundRequests, 'idempotency_key'),
        );

        $refund = DB::table('refunds')->where('payment_id', $payment->id)->first();
        $this->assertSame(1, (int) DB::table('refunds')->where('payment_id', $payment->id)->count());
        $this->assertSame(RefundStateMachine::PROCESSING, $refund->status);
        $this->assertSame($providerRefundId, $refund->provider_refund_id);
        $this->assertSame(
            1,
            DB::table('payment_transactions')
                ->where('payment_id', $payment->id)
                ->where('type', TransactionType::REFUND)
                ->count(),
        );
    }

    public function test_repeated_refund_with_same_key_after_success_does_not_call_provider_or_duplicate(): void
    {
        $payment = $this->paidPayment();
        $key = 'agent_action_refund_success_1';

        $this->refunds->refund($payment->fresh(), self::PRICE, 'возврат', $key);

        $first = DB::table('refunds')->where('payment_id', $payment->id)->first();
        $this->assertSame(RefundStateMachine::PROCESSING, $first->status);
        $this->assertSame(1, $this->provider->refundCalls);
        $this->assertCount(1, $this->provider->providerRefunds);

        // Повтор уже успешного (processing) возврата — идемпотентный no-op.
        $this->refunds->refund($payment->fresh(), self::PRICE, 'возврат', $key);
        $this->refunds->refund($payment->fresh(), self::PRICE, 'возврат', $key);

        $this->assertSame(1, $this->provider->refundCalls, 'повтор успешного возврата снова вызвал провайдера');
        $this->assertCount(1, $this->provider->providerRefunds, 'у провайдера создан дубль возврата');
        $this->assertSame(1, (int) DB::table('refunds')->where('payment_id', $payment->id)->count());
        $this->assertSame(RefundStateMachine::PROCESSING, DB::table('refunds')->where('id', $first->id)->value('status'));
        $this->assertSame(
            1,
            DB::table('payment_transactions')
                ->where('payment_id', $payment->id)
                ->where('type', TransactionType::REFUND)
                ->count(),
        );
    }

    public function test_validation_refusal_does_not_write_compensation_or_call_provider(): void
    {
        $payment = $this->paidPayment();
        $key = 'agent_action_refund_refusal_1';

        try {
            $this->refunds->refund($payment->fresh(), self::PRICE + 1, 'слишком много', $key);
            $this->fail('возврат сверх остатка обязан быть отклонён');
        } catch (DomainRuleViolation $e) {
            $this->assertSame('REFUND_EXCEEDS_BALANCE', $e->errorCode);
        }

        $this->assertSame(0, $this->provider->refundCalls);
        $this->assertSame(0, (int) DB::table('refunds')->where('payment_id', $payment->id)->count());
        $this->assertSame(
            0,
            DB::table('payment_transactions')
                ->where('payment_id', $payment->id)
                ->where('type', TransactionType::FAILURE)
                ->count(),
            'отказ валидации не должен оставлять компенсационную запись',
        );
    }

    public function test_failed_refund_retry_with_a_different_amount_is_rejected_without_retrying(): void
    {
        $payment = $this->paidPayment();
        $key = 'agent_action_refund_amount_mismatch_1';

        $this->provider->onRefund = function (): array {
            throw new RuntimeException('gateway down');
        };

        try {
            $this->refunds->refund($payment->fresh(), self::PRICE, 'возврат', $key);
            $this->fail('сбой провайдера обязан прервать возврат');
        } catch (RuntimeException) {
            // ожидаемо
        }

        try {
            $this->refunds->refund($payment->fresh(), self::PRICE / 2, 'возврат', $key);
            $this->fail('повтор с другой суммой под тем же ключом обязан быть отклонён');
        } catch (DomainRuleViolation $e) {
            $this->assertSame('REFUND_AMOUNT_INVALID', $e->errorCode);
        }

        $this->assertSame(1, $this->provider->refundCalls, 'отклонённый повтор не должен вызывать провайдера');
        $this->assertSame(
            RefundStateMachine::FAILED,
            DB::table('refunds')->where('payment_id', $payment->id)->value('status'),
        );
    }

    private function paidPayment(): Payment
    {
        $order = $this->pendingOrder();
        $providerPaymentId = 'scripted_paid_' . $order->id;

        $payment = $this->payments->createPayment($order->id, [
            'provider' => 'yookassa',
            'provider_payment_id' => $providerPaymentId,
        ]);

        $this->payments->processWebhook('yookassa', [
            'event' => 'payment.succeeded',
            'object' => [
                'id' => $providerPaymentId,
                'status' => 'succeeded',
                'amount' => ['value' => '50000.00', 'currency' => 'RUB'],
            ],
        ]);

        $this->assertSame(
            PaymentStateMachine::SUCCEEDED,
            DB::table('payments')->where('id', $payment->id)->value('status'),
        );

        return $payment->fresh();
    }

    private function pendingOrder(int $quantity = 1): Order
    {
        [$organizationId, , , $inventoryId] = $this->seedSellableSeat(available: 10);

        return $this->orders->createOrder([
            'organization_id' => $organizationId,
            'customer_email' => 'buyer@example.com',
            'items' => [['inventory_item_id' => $inventoryId, 'quantity' => $quantity]],
        ]);
    }
}
