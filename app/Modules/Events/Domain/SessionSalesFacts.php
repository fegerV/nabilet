<?php

declare(strict_types=1);

namespace Nabilet\Modules\Events\Domain;

/**
 * Факты одного сеанса, нужные и для `sales_open`, и для `sales_status`.
 *
 * ПОЧЕМУ ОСТАТОК СЧИТАЕТСЯ ЗДЕСЬ. Витрина получает от репозитория готовый
 * агрегат `available_seats_count` (один COUNT на страницу). Админские пути,
 * где агрегата нет, исторически считали остаток по загруженной коллекции
 * `inventoryItems` — только позиции с остатком и положительной ценой. Правило
 * живёт в одном месте, чтобы `sales_open` и `sales_status` не разошлись.
 *
 * @phpstan-type InventorySalesItem array{available_quantity: int, price_amount: int}
 */
final class SessionSalesFacts
{
    /**
     * @param  list<InventorySalesItem>  $inventoryItems
     */
    public function __construct(
        public readonly int $id,
        public readonly string $status,
        public readonly ?\DateTimeInterface $startsAt = null,
        public readonly ?\DateTimeInterface $salesStartAt = null,
        public readonly ?\DateTimeInterface $salesEndAt = null,
        public readonly ?int $availableSeatsCount = null,
        public readonly array $inventoryItems = [],
    ) {
    }

    /**
     * Сколько билетов реально можно купить.
     *
     * Агрегат репозитория важнее коллекции: он посчитан одним запросом и не
     * требует загрузки всего инвентаря. Фолбэк повторяет прежний расчёт
     * `EventResource::isSessionSalesOpen()`: позиции с остатком и ценой > 0.
     */
    public function availableSeats(): int
    {
        if ($this->availableSeatsCount !== null) {
            return $this->availableSeatsCount;
        }

        $available = 0;
        foreach ($this->inventoryItems as $item) {
            $quantity = $item['available_quantity'];
            if ($quantity > 0 && $item['price_amount'] > 0) {
                $available += $quantity;
            }
        }

        return $available;
    }
}
