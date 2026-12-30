<?php

declare(strict_types=1);

namespace Nabilet\Modules\Events\Domain;

use Nabilet\Modules\Sessions\Domain\SalesWindow;
use Nabilet\Modules\Sessions\StateMachines\SessionStateMachine;

/**
 * Единое правило эффективного статуса продаж мероприятия.
 *
 * ЗАЧЕМ ОТДЕЛЬНЫЙ КЛАСС. Раньше карточка показывала одновременно статус
 * события (`published` → «В продаже») и собственный вывод по сеансу, из-за
 * чего рядом могли стоять «В продаже» и «Скоро в продаже». Теперь и
 * `sales_status` мероприятия, и `sales_open` каждого сеанса считает один и тот
 * же код: `sales_status === on_sale` тогда и только тогда, когда у
 * представительного сеанса `sales_open === true`.
 *
 * КЛАСС ФРЕЙМВОРК-ФРИ. Он не читает модель и не ходит в БД: факты приходят в
 * `EventSalesFacts`/`SessionSalesFacts`, поэтому правило проверяется без
 * vendor и MySQL (`tests/Unit/EventSalesStatusResolverTest.php`).
 *
 * ВЫБОР ПРЕДСТАВИТЕЛЬНОГО СЕАНСА.
 *   1. Прошедшие (`starts_at <= now`) не считаются: статус и дата на карточке
 *      должны говорить о том, что ещё можно купить, а не о вчерашнем сеансе.
 *   2. Отменённые и завершённые сеансы не выбираются, пока есть другой будущий:
 *      ближайший живой сеанс важнее аномального. Если других будущих нет,
 *      выбирается ближайший из оставшихся — отменённый сеанс даёт `cancelled`
 *      с собственным id, чтобы фронт подписал «Сеанс отменён».
 *   3. Среди будущих берётся ближайший по `starts_at` (при равенстве — меньший
 *      id), поэтому порядок, в котором сеансы пришли из БД, не влияет на ответ.
 *   4. Если будущих нет: при наличии прошедших — `ended`; без сеансов —
 *      `coming_soon`; если остались только отменённые/завершённые без даты —
 *      `sales_closed`.
 *
 * СТАТУС УРОВНЯ МЕРОПРИЯТИЯ СИЛЬНЕЕ СЕАНСОВ: `cancelled` → `cancelled`,
 * `completed`/`archived` → `ended`, `draft`/`scheduled` и неизвестный статус →
 * `sales_closed`. Для этих значений `sessionId` пуст.
 */
final class EventSalesStatusResolver
{
    /**
     * @param  list<SessionSalesFacts>  $sessions
     */
    public function resolve(
        EventSalesFacts $event,
        array $sessions,
        \DateTimeInterface $now,
    ): EventSalesStatusResolution {
        if ($event->status === EventStatus::CANCELLED) {
            return new EventSalesStatusResolution(EventSalesStatus::CANCELLED);
        }

        if (in_array($event->status, [EventStatus::COMPLETED, EventStatus::ARCHIVED], true)) {
            return new EventSalesStatusResolution(EventSalesStatus::ENDED);
        }

        if (! in_array($event->status, EventStatus::SALES_ALLOWED, true)) {
            return new EventSalesStatusResolution(EventSalesStatus::SALES_CLOSED);
        }

        // Черновик и запланированное к публикации событие не продают: для
        // карточки это «продажи закрыты», а не «скоро в продаже».
        if ($event->status !== EventStatus::PUBLISHED) {
            return new EventSalesStatusResolution(EventSalesStatus::SALES_CLOSED);
        }

        $ordered = $this->orderedByStartsAt($sessions);
        $future = [];
        $past = [];

        foreach ($ordered as $session) {
            if ($session->startsAt === null) {
                continue;
            }

            if ($session->startsAt > $now) {
                $future[] = $session;
            } else {
                $past[] = $session;
            }
        }

        $representative = $this->pickRepresentative($future);

        if ($representative === null) {
            if ($past !== []) {
                return new EventSalesStatusResolution(EventSalesStatus::ENDED);
            }

            if ($sessions === []) {
                return new EventSalesStatusResolution(EventSalesStatus::COMING_SOON);
            }

            // Сеансы есть, но ни у одного нет будущей даты. Если остались
            // только отменённые/завершённые — продавать нечего.
            return new EventSalesStatusResolution(
                $this->allTerminal($sessions)
                    ? EventSalesStatus::SALES_CLOSED
                    : EventSalesStatus::COMING_SOON
            );
        }

        return $this->resolveRepresentative($event, $representative, $now);
    }

    /**
     * Признак `sales_open` для одного сеанса.
     *
     * Ровно прежняя семантика `EventResource::isSessionSalesOpen()`: статус
     * мероприятия допускает продажи (список — `EventStatus::SALES_ALLOWED`,
     * тот же, что у `EventSalesService::ALLOWED_EVENT_STATUSES`), сеанс
     * `on_sale` и окно открыто (`SalesWindow`), остаток > 0 и цена не
     * неположительна. Этот же метод решает, можно ли вернуть `on_sale` в
     * `sales_status`, поэтому два поля не могут разойтись.
     */
    public function isSessionSalesOpen(
        EventSalesFacts $event,
        SessionSalesFacts $session,
        \DateTimeInterface $now,
    ): bool {
        if (! in_array($event->status, EventStatus::SALES_ALLOWED, true)) {
            return false;
        }

        if (! $this->salesWindowIsOpen($session, $now)) {
            return false;
        }

        if ($session->availableSeats() <= 0) {
            return false;
        }

        if ($event->minPriceAmount !== null && $event->minPriceAmount <= 0) {
            return false;
        }

        return true;
    }

    private function salesWindowIsOpen(SessionSalesFacts $session, \DateTimeInterface $now): bool
    {
        return (new SalesWindow(
            $session->status,
            $session->salesStartAt,
            $session->salesEndAt,
        ))->isSellableAt($now);
    }

    private function resolveRepresentative(
        EventSalesFacts $event,
        SessionSalesFacts $session,
        \DateTimeInterface $now,
    ): EventSalesStatusResolution {
        // Терминальные статусы сеанса важнее окна и остатка: отменённый сеанс
        // не должен выглядеть как «скоро в продаже» или «продажи закрыты».
        if ($session->status === SessionStateMachine::CANCELLED) {
            return new EventSalesStatusResolution(EventSalesStatus::CANCELLED, $session->id);
        }

        if ($session->status === SessionStateMachine::COMPLETED) {
            return new EventSalesStatusResolution(EventSalesStatus::SALES_CLOSED, $session->id);
        }

        if ($session->status === SessionStateMachine::SOLD_OUT) {
            return new EventSalesStatusResolution(EventSalesStatus::SOLD_OUT, $session->id);
        }

        if ($session->status === SessionStateMachine::CLOSED) {
            return new EventSalesStatusResolution(EventSalesStatus::SALES_CLOSED, $session->id);
        }

        // Тот же гейт, что отдаётся в `sales_open` сеанса. `on_sale` без
        // доступности недопустим: иначе карточка предложила бы купить билет,
        // который не продаётся.
        if ($this->isSessionSalesOpen($event, $session, $now)) {
            return new EventSalesStatusResolution(EventSalesStatus::ON_SALE, $session->id);
        }

        $beforeOpen = $session->salesStartAt !== null && $now < $session->salesStartAt;
        $afterClose = $session->salesEndAt !== null && $now > $session->salesEndAt;

        // Окно ещё не открылось: у on_sale/scheduled/draft это «скоро в
        // продаже», даже если мест уже нет. Покупка при этом невозможна.
        if ($beforeOpen && in_array($session->status, [
            SessionStateMachine::ON_SALE,
            SessionStateMachine::SCHEDULED,
            SessionStateMachine::DRAFT,
        ], true)) {
            return new EventSalesStatusResolution(EventSalesStatus::COMING_SOON, $session->id);
        }

        // Окно закрылось раньше, чем кончились места: продажи закрыты.
        if ($afterClose) {
            return new EventSalesStatusResolution(EventSalesStatus::SALES_CLOSED, $session->id);
        }

        // scheduled/draft не продают, пока продажи не запущены. Без закрытого
        // окна это ожидание, а не закрытые продажи.
        if (in_array($session->status, [
            SessionStateMachine::SCHEDULED,
            SessionStateMachine::DRAFT,
        ], true)) {
            return new EventSalesStatusResolution(EventSalesStatus::COMING_SOON, $session->id);
        }

        // Сюда доходит только on_sale: окно открыто, но гейт выше вернул false.
        // Причины две — нет остатка или неположительная минимальная цена.
        if ($session->status === SessionStateMachine::ON_SALE && $session->availableSeats() <= 0) {
            return new EventSalesStatusResolution(EventSalesStatus::SOLD_OUT, $session->id);
        }

        return new EventSalesStatusResolution(EventSalesStatus::SALES_CLOSED, $session->id);
    }

    /**
     * @param  list<SessionSalesFacts>  $future  будущие сеансы по возрастанию даты
     */
    private function pickRepresentative(array $future): ?SessionSalesFacts
    {
        foreach ($future as $session) {
            if (! in_array($session->status, [
                SessionStateMachine::CANCELLED,
                SessionStateMachine::COMPLETED,
            ], true)) {
                return $session;
            }
        }

        return $future[0] ?? null;
    }

    /**
     * @param  list<SessionSalesFacts>  $sessions
     * @return list<SessionSalesFacts>
     */
    private function orderedByStartsAt(array $sessions): array
    {
        $ordered = array_values($sessions);

        usort($ordered, static function (SessionSalesFacts $a, SessionSalesFacts $b): int {
            if ($a->startsAt === null || $b->startsAt === null) {
                return ($a->startsAt === null ? 1 : 0) <=> ($b->startsAt === null ? 1 : 0);
            }

            $byStart = $a->startsAt <=> $b->startsAt;

            return $byStart !== 0 ? $byStart : $a->id <=> $b->id;
        });

        return $ordered;
    }

    /**
     * @param  list<SessionSalesFacts>  $sessions
     */
    private function allTerminal(array $sessions): bool
    {
        foreach ($sessions as $session) {
            if (! in_array($session->status, [
                SessionStateMachine::CANCELLED,
                SessionStateMachine::COMPLETED,
            ], true)) {
                return false;
            }
        }

        return true;
    }
}
