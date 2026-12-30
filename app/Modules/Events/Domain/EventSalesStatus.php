<?php

declare(strict_types=1);

namespace Nabilet\Modules\Events\Domain;

/**
 * Единый эффективный статус продаж мероприятия для публичной карточки.
 *
 * Словарь — часть контракта `EventResource::sales_status` (и его
 * camelCase-алиаса `salesStatus`). Фронтенд не выводит статус события отдельно:
 * он показывает ровно одно значение из этого списка.
 *
 * `sold_out` — мест нет, `sales_closed` — продажи закрыты (в том числе
 * черновик/запланированное мероприятие, закрытое окно или сеанс), `ended` —
 * мероприятие завершилось, `cancelled` — отменено мероприятие или выбранный
 * сеанс (фронт различает их по `event.status`).
 */
final class EventSalesStatus
{
    public const ON_SALE = 'on_sale';
    public const COMING_SOON = 'coming_soon';
    public const SOLD_OUT = 'sold_out';
    public const SALES_CLOSED = 'sales_closed';
    public const CANCELLED = 'cancelled';
    public const ENDED = 'ended';

    /**
     * Все значения, которые вправе вернуть резолвер.
     *
     * @return list<string>
     */
    public static function all(): array
    {
        return [
            self::ON_SALE,
            self::COMING_SOON,
            self::SOLD_OUT,
            self::SALES_CLOSED,
            self::CANCELLED,
            self::ENDED,
        ];
    }

    private function __construct()
    {
    }
}
