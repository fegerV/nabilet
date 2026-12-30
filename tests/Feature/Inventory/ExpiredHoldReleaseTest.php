<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Nabilet\Modules\Inventory\Services\HoldSweeper;
use Nabilet\Modules\Inventory\StateMachines\InventoryItemStateMachine;
use Nabilet\Tests\Support\SellableSeatFixtures;
use Tests\TestCase;

/**
 * Истёкший холд обязан вернуть место не только по количеству, но и по статусу.
 *
 * Дефект на живом стенде: после 15-минутной брони sweeper увеличивал
 * available_quantity, но оставлял status='sold_out'. В списке инвентаря место
 * выглядело занятым, и витрина не давала его выбрать, хотя фактически оно было
 * свободно. Здесь проверяем оба поля и идемпотентность повторного прохода.
 */
final class ExpiredHoldReleaseTest extends TestCase
{
    use RefreshDatabase;
    use SellableSeatFixtures;

    public function test_an_expired_hold_returns_the_item_to_sale(): void
    {
        [$organizationId, , $sessionId, $inventoryItemId] = $this->seedSellableSeat(available: 1);
        $now = now();

        // Место уже в корзине: свободного остатка нет, статус — sold_out.
        DB::table('inventory_items')->where('id', $inventoryItemId)->update([
            'available_quantity' => 0,
            'status' => InventoryItemStateMachine::SOLD_OUT,
            'updated_at' => $now,
        ]);

        $cartId = (int) DB::table('carts')->insertGetId([
            'public_id' => (string) Str::ulid()->toBase32(),
            'organization_id' => $organizationId,
            'session_id' => $sessionId,
            'status' => 'active',
            'expires_at' => $now->copy()->subMinutes(30),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('seat_holds')->insert([
            'organization_id' => $organizationId,
            'public_id' => (string) Str::ulid()->toBase32(),
            'inventory_item_id' => $inventoryItemId,
            'session_id' => $sessionId,
            'cart_id' => $cartId,
            'quantity' => 1,
            'expires_at' => $now->copy()->subMinutes(30),
            'created_at' => $now,
        ]);

        $result = app(HoldSweeper::class)->sweep();

        self::assertGreaterThanOrEqual(1, (int) ($result['released'] ?? 0));

        $item = DB::table('inventory_items')->where('id', $inventoryItemId)->first();
        self::assertNotNull($item);
        self::assertSame(1, (int) $item->available_quantity, 'холд должен вернуть единицу в остаток');
        self::assertSame(
            InventoryItemStateMachine::AVAILABLE,
            (string) $item->status,
            'место со свободным остатком не должно оставаться sold_out',
        );
        self::assertNotNull(
            DB::table('seat_holds')->where('cart_id', $cartId)->value('released_at'),
            'холд должен быть закрыт',
        );

        // Повторный проход не возвращает единицу второй раз.
        app(HoldSweeper::class)->sweep();
        $again = DB::table('inventory_items')->where('id', $inventoryItemId)->first();
        self::assertSame(1, (int) $again->available_quantity);
        self::assertSame(InventoryItemStateMachine::AVAILABLE, (string) $again->status);
    }

    public function test_a_sold_out_item_with_free_quantity_is_healed_by_the_sweep(): void
    {
        // Состояние, накопленное прежней версией sweeper'а: остаток вернулся,
        // статус остался sold_out. Следующий проход обязан вернуть место в продажу.
        [, , , $inventoryItemId] = $this->seedSellableSeat(available: 1);
        DB::table('inventory_items')->where('id', $inventoryItemId)->update([
            'available_quantity' => 1,
            'status' => InventoryItemStateMachine::SOLD_OUT,
        ]);

        app(HoldSweeper::class)->sweep();

        $item = DB::table('inventory_items')->where('id', $inventoryItemId)->first();
        self::assertSame(InventoryItemStateMachine::AVAILABLE, (string) $item->status);
        self::assertSame(1, (int) $item->available_quantity);
    }
}
