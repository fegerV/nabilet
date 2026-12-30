<?php

declare(strict_types=1);

namespace Nabilet\Modules\Events\Domain;

/**
 * Факты мероприятия, нужные для решения о статусе продаж.
 *
 * Только данные: резолвер не читает модель и не ходит в БД, поэтому его можно
 * проверить без фреймворка (`tests/run.php`). `minPriceAmount` — атрибут
 * `min_price_amount`, который витрина уже получила от `EventRepository`; на
 * путях без расчёта (админка) он `null`, и это не то же самое, что ноль.
 */
final class EventSalesFacts
{
    public function __construct(
        public readonly string $status,
        public readonly ?int $minPriceAmount = null,
    ) {
    }
}
