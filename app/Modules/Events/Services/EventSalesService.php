<?php

declare(strict_types=1);

namespace Nabilet\Modules\Events\Services;

use Nabilet\Core\Errors\ConflictError;
use Nabilet\Core\Errors\NotFoundError;
use Nabilet\Core\Errors\ValidationError;
use Nabilet\Core\Tenancy\OrganizationContext;
use Nabilet\Modules\Events\Domain\EventStatus;
use Nabilet\Modules\Events\Models\Event;
use Nabilet\Modules\Inventory\Models\InventoryItem;
use Nabilet\Modules\Payments\Services\PaymentSettings;
use Nabilet\Modules\Sessions\Models\Session;
use Nabilet\Modules\Sessions\StateMachines\SessionStateMachine;
use Nabilet\Modules\Tickets\Models\TicketTemplate;
use Illuminate\Support\Facades\DB;

/**
 * Готовность и управление продажами мероприятия.
 *
 * Публикация анонса (`POST /events/{id}/publish`) остаётся отдельной операцией:
 * она делает событие видимым на витрине, но не запускает продажи. Запуск
 * продаж переводит сеансы в `on_sale` и открывает окно продаж.
 */
class EventSalesService
{
    public function __construct(
        private readonly EventPublicationService $publication,
    ) {}

    /**
     * Проверка готовности к запуску продаж.
     *
     * @return array{ready: bool, checks: array<string, bool>, unpriced_items: int}
     */
    public function readiness(Event $event): array
    {
        app(OrganizationContext::class)->withoutScope(fn () => $event->refresh());

        $checks = [];

        // Дата мероприятия
        $checks['has_date'] = $event->starts_at !== null;

        // Площадка
        $checks['has_venue'] = $event->venue_id !== null;

        // Сеансы
        $sessionCount = app(OrganizationContext::class)->withoutScope(
            fn () => Session::query()->where('event_id', $event->id)->count()
        );
        $checks['has_sessions'] = $sessionCount > 0;

        // Опубликованная схема + инвентарь
        $primarySession = app(OrganizationContext::class)->withoutScope(fn () => $event->primarySession);
        $hasSchema = false;
        $hasInventory = false;
        $unpricedItems = 0;
        $allPricesPositive = true;

        if ($primarySession !== null) {
            $hasSchema = $primarySession->schema_version_id !== null;
            $inventoryCount = app(OrganizationContext::class)->withoutScope(
                fn () => InventoryItem::query()->where('session_id', $primarySession->id)->count()
            );
            $hasInventory = $inventoryCount > 0;
            $unpricedItems = (int) app(OrganizationContext::class)->withoutScope(
                fn () => InventoryItem::query()
                    ->where('session_id', $primarySession->id)
                    ->where('price_amount', '<=', 0)
                    ->count()
            );
            $allPricesPositive = $unpricedItems === 0 && $hasInventory;
        }

        $checks['has_published_schema'] = $hasSchema;
        $checks['has_inventory'] = $hasInventory;
        $checks['all_prices_positive'] = $allPricesPositive;

        // Шаблон билета (если назначен) должен быть активен
        $templateOk = true;
        if ($event->ticket_template_id !== null) {
            $template = TicketTemplate::query()->find($event->ticket_template_id);
            $templateOk = $template !== null && (bool) $template->active;
        }
        $checks['ticket_template_active'] = $templateOk;

        // Настройки оплаты
        $demoMode = (bool) config('nabilet.payment.demo_mode', false);
        $shopId = (string) config('nabilet.payment.yookassa.shop_id', '');
        $secretKey = (string) config('nabilet.payment.yookassa.secret_key', '');
        $checks['payment_configured'] = $demoMode || ($shopId !== '' && $secretKey !== '');

        $ready = ! in_array(false, array_values($checks), true);

        return [
            'ready' => $ready,
            'checks' => $checks,
            'unpriced_items' => $unpricedItems,
        ];
    }

    /**
     * Запуск продаж. Если передан scheduled_at в будущем — запланированный старт
     * (sales_start_at), иначе немедленный.
     */
    public function launch(Event $event, ?string $scheduledAt = null): Event
    {
        $readiness = $this->readiness($event);
        if (! $readiness['ready']) {
            throw new ValidationError(
                ['readiness' => array_keys(array_filter($readiness['checks'], fn ($v) => $v === false))],
                'Мероприятие не готово к запуску продаж.'
            );
        }

        // Идемпотентность: если продажи уже запущены и новое расписание не
        // передано, повторный запуск ничего не меняет (защита от двойного
        // клика и повторного вызова). Перезапись sales_start_at при этом не
        // происходит.
        $primarySession = app(OrganizationContext::class)->withoutScope(fn () => $event->primarySession);
        if ($scheduledAt === null && $primarySession !== null
            && $primarySession->status === SessionStateMachine::ON_SALE) {
            return $event->fresh();
        }

        // Валидация расписания: невалидная строка не должна давать 500.
        if ($scheduledAt !== null) {
            try {
                new \DateTimeImmutable($scheduledAt);
            } catch (\Throwable $e) {
                throw new ValidationError(
                    ['scheduled_at' => ['Некорректная дата/время запуска.']],
                    'Некорректное расписание запуска продаж.'
                );
            }
        }

        // Публикация анонса (идемпотентно)
        $this->publication->publish($event);

        return DB::transaction(function () use ($event, $scheduledAt): Event {
            $locked = app(OrganizationContext::class)->withoutScope(
                fn () => Event::query()->lockForUpdate()->findOrFail($event->id)
            );

            $now = now();
            $salesStart = $scheduledAt !== null ? new \DateTimeImmutable($scheduledAt) : $now;
            $isFuture = $salesStart > $now;

            $locked->sales_start_at = $salesStart;
            if ($locked->sales_end_at === null && $locked->ends_at !== null) {
                $locked->sales_end_at = $locked->ends_at;
            }
            $locked->save();

            // Переводим сеансы
            $sessions = app(OrganizationContext::class)->withoutScope(
                fn () => Session::query()->where('event_id', $locked->id)->get()
            );

            foreach ($sessions as $session) {
                $lockedSession = app(OrganizationContext::class)->withoutScope(
                    fn () => Session::query()->lockForUpdate()->find($session->id)
                );
                if ($lockedSession === null) {
                    continue;
                }
                if ($isFuture) {
                    // Запланированный старт: оставляем scheduled, поставим on_sale по расписанию.
                    if ($lockedSession->status === SessionStateMachine::DRAFT
                        || $lockedSession->status === SessionStateMachine::SCHEDULED) {
                        $lockedSession->status = SessionStateMachine::SCHEDULED;
                    }
                } else {
                    if (in_array($lockedSession->status, [SessionStateMachine::DRAFT, SessionStateMachine::SCHEDULED, SessionStateMachine::SOLD_OUT], true)) {
                        $lockedSession->status = SessionStateMachine::ON_SALE;
                    }
                }
                $lockedSession->sales_start_at = $locked->sales_start_at;
                $lockedSession->sales_end_at = $locked->sales_end_at;
                $lockedSession->save();
            }

            return app(OrganizationContext::class)->withoutScope(fn () => $locked->fresh());
        });
    }

    /**
     * Остановка продаж: on_sale/sold_out -> closed.
     */
    public function stop(Event $event): Event
    {
        return DB::transaction(function () use ($event): Event {
            $locked = app(OrganizationContext::class)->withoutScope(
                fn () => Event::query()->lockForUpdate()->findOrFail($event->id)
            );

            $sessions = app(OrganizationContext::class)->withoutScope(
                fn () => Session::query()->where('event_id', $locked->id)->get()
            );

            foreach ($sessions as $session) {
                $lockedSession = app(OrganizationContext::class)->withoutScope(
                    fn () => Session::query()->lockForUpdate()->find($session->id)
                );
                if ($lockedSession === null) {
                    continue;
                }
                if (in_array($lockedSession->status, [SessionStateMachine::ON_SALE, SessionStateMachine::SOLD_OUT], true)) {
                    $lockedSession->status = SessionStateMachine::CLOSED;
                    $lockedSession->save();
                }
            }

            return app(OrganizationContext::class)->withoutScope(fn () => $locked->fresh());
        });
    }

    /**
     * Возобновление продаж: closed -> on_sale.
     */
    public function resume(Event $event): Event
    {
        return DB::transaction(function () use ($event): Event {
            $locked = app(OrganizationContext::class)->withoutScope(
                fn () => Event::query()->lockForUpdate()->findOrFail($event->id)
            );

            $sessions = app(OrganizationContext::class)->withoutScope(
                fn () => Session::query()->where('event_id', $locked->id)->get()
            );

            foreach ($sessions as $session) {
                $lockedSession = app(OrganizationContext::class)->withoutScope(
                    fn () => Session::query()->lockForUpdate()->find($session->id)
                );
                if ($lockedSession === null) {
                    continue;
                }
                if ($lockedSession->status === SessionStateMachine::CLOSED) {
                    $lockedSession->status = SessionStateMachine::ON_SALE;
                    $lockedSession->save();
                }
            }

            return app(OrganizationContext::class)->withoutScope(fn () => $locked->fresh());
        });
    }
}
