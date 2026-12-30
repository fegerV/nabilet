<?php

declare(strict_types=1);

namespace Nabilet\Modules\Events\Domain;

/**
 * Итог резолвера: статус и сеанс, к которому он относится.
 *
 * `sessionId` не `null` только тогда, когда статус посчитан по конкретному
 * представительному сеансу (например, `on_sale`, `sold_out`, `cancelled`
 * отменённого сеанса). Для статусов уровня мероприятия — отменённого
 * мероприятия, завершённого события, черновика — он `null`: дату карточка
 * берёт из мероприятия, а не из произвольного сеанса.
 */
final class EventSalesStatusResolution
{
    public function __construct(
        public readonly string $status,
        public readonly ?int $sessionId = null,
    ) {
    }
}
