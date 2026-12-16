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
 */
class EventSalesService
{
    public function __construct(
        private readonly EventPublicationService $publication,
    ) {}

    /**
     * @return array{ready: bool, checks: array<string, bool>, unpriced_items: int}
     */
    public function readiness(Event $event): array
    {
        app(OrganizationContext::class)->withoutScope(fn () => $event->refresh());

        $checks = [];

        $checks['has_date'] = $event->starts_at !== null;
        $checks['has_venue'] = $event->venue_id !== null;

        $sessions = app(OrganizationContext::class)->withoutScope(
            fn () => Session::query()->where('event_id', $event->id)->get()
        );
        $checks['has_sessions'] = $sessions->isNotEmpty();

        $hasSchema = true;
        $hasInventory = true;
        $allPricesPositive = true;
        $unpricedItems = 0;

        foreach ($sessions as $session) {
            if ($session->schema_version_id === null) {
                $hasSchema = false;
            }
            $inventoryCount = (int) app(OrganizationContext::class)->withoutScope(
                fn () => InventoryItem::query()->where('session_id', $session->id)->count()
            );
            if ($inventoryCount === 0) {
                $hasInventory = false;
            }
            $sessionUnpriced = (int) app(OrganizationContext::class)->withoutScope(
                fn () => InventoryItem::query()
                    ->where('session_id', $session->id)
                    ->where('price_amount', '<=', 0)
                    ->count()
            );
            $unpricedItems += $sessionUnpriced;
            if ($sessionUnpriced > 0 || $inventoryCount === 0) {
                $allPricesPositive = false;
            }
        }

        if ($sessions->isEmpty()) {
            $hasSchema = false;
            $hasInventory = false;
            $allPricesPositive = false;
        }

        $checks['has_published_schema'] = $hasSchema;
        $checks['has_inventory'] = $hasInventory;
        $checks['all_prices_positive'] = $allPricesPositive;

        $templateOk = true;
        if ($event->ticket_template_id !== null) {
            $template = app(OrganizationContext::class)->withoutScope(
                fn () => TicketTemplate::query()->find($event->ticket_template_id)
            );
            $templateOk = $template !== null && (bool) $template->active;
        }
        $checks['ticket_template_active'] = $templateOk;

        $payment = app(PaymentSettings::class)->forAdmin();
        $demoMode = (bool) ($payment['demo_mode'] ?? false);
        $shopId = (string) ($payment['shop_id'] ?? '');
        $secretSet = (bool) ($payment['secret_key_set'] ?? false);
        $checks['payment_configured'] = $demoMode || ($shopId !== '' && $secretSet);

        $checks['event_not_cancelled'] = ! in_array((string) $event->status, ['cancelled', 'completed'], true);

        $ready = ! in_array(false, array_values($checks), true);

        return [
            'ready' => $ready,
            'checks' => $checks,
            'unpriced_items' => $unpricedItems,
        ];
    }

    public function launch(Event $event, ?string $scheduledAt = null): Event
    {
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

        $primarySession = app(OrganizationContext::class)->withoutScope(fn () => $event->primarySession);
        if ($scheduledAt === null && $primarySession !== null
            && $primarySession->status === SessionStateMachine::ON_SALE) {
            return $event->fresh();
        }

        $readiness = $this->readiness($event);
        if (! $readiness['ready']) {
            throw new ValidationError(
                ['readiness' => array_keys(array_filter($readiness['checks'], fn ($v) => $v === false))],
                'Мероприятие не готово к запуску продаж.'
            );
        }

        $this->publication->publish($event);

        return DB::transaction(function () use ($event, $scheduledAt): Event {
            /** @var \Illuminate\Database\Eloquent\Builder<Event> $query */
            $query = Event::query();
            $query->lockForUpdate();
            $locked = app(OrganizationContext::class)->withoutScope(
                fn () => $query->findOrFail($event->id)
            );
            /** @var Event $locked */

            $innerReadiness = $this->readiness($locked);
            if (! $innerReadiness['ready']) {
                throw new ValidationError(
                    ['readiness' => array_keys(array_filter($innerReadiness['checks'], fn ($v) => $v === false))],
                    'Мероприятие не готово к запуску продаж.'
                );
            }

            $now = now();
            $salesStart = $scheduledAt !== null ? new \DateTimeImmutable($scheduledAt) : $now;
            $isFuture = $salesStart > $now;

            $locked->sales_start_at = $salesStart;
            if ($locked->sales_end_at === null && $locked->ends_at !== null) {
                $locked->sales_end_at = $locked->ends_at;
            }
            $locked->save();

            $sessions = app(OrganizationContext::class)->withoutScope(
                fn () => Session::query()->where('event_id', $locked->id)->get()
            );

            foreach ($sessions as $session) {
                /** @var \Illuminate\Database\Eloquent\Builder<Session> $sq */
                $sq = Session::query();
                $sq->lockForUpdate();
                $lockedSession = app(OrganizationContext::class)->withoutScope(
                    fn () => $sq->find($session->id)
                );
                /** @var Session|null $lockedSession */
                if ($lockedSession === null) {
                    continue;
                }
                if ($isFuture) {
                    if (in_array($lockedSession->status, [SessionStateMachine::DRAFT, SessionStateMachine::SCHEDULED], true)) {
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

    public function stop(Event $event): Event
    {
        return DB::transaction(function () use ($event): Event {
            /** @var \Illuminate\Database\Eloquent\Builder<Event> $query */
            $query = Event::query();
            $query->lockForUpdate();
            $locked = app(OrganizationContext::class)->withoutScope(
                fn () => $query->findOrFail($event->id)
            );
            /** @var Event $locked */

            $sessions = app(OrganizationContext::class)->withoutScope(
                fn () => Session::query()->where('event_id', $locked->id)->get()
            );

            foreach ($sessions as $session) {
                /** @var \Illuminate\Database\Eloquent\Builder<Session> $sq */
                $sq = Session::query();
                $sq->lockForUpdate();
                $lockedSession = app(OrganizationContext::class)->withoutScope(
                    fn () => $sq->find($session->id)
                );
                /** @var Session|null $lockedSession */
                if ($lockedSession === null) {
                    continue;
                }
                if (in_array($lockedSession->status, [SessionStateMachine::ON_SALE, SessionStateMachine::SOLD_OUT, SessionStateMachine::SCHEDULED], true)) {
                    $lockedSession->status = SessionStateMachine::CLOSED;
                    $lockedSession->save();
                }
            }

            return app(OrganizationContext::class)->withoutScope(fn () => $locked->fresh());
        });
    }

    public function resume(Event $event): Event
    {
        $readiness = $this->readiness($event);
        if (! $readiness['ready']) {
            throw new ValidationError(
                ['readiness' => array_keys(array_filter($readiness['checks'], fn ($v) => $v === false))],
                'Мероприятие не готово к возобновлению продаж.'
            );
        }

        if ($event->sales_end_at !== null && now() > $event->sales_end_at) {
            throw new ValidationError(
                ['sales_end_at' => ['Период продаж завершён.']],
                'Период продаж завершён.'
            );
        }

        return DB::transaction(function () use ($event): Event {
            /** @var \Illuminate\Database\Eloquent\Builder<Event> $query */
            $query = Event::query();
            $query->lockForUpdate();
            $locked = app(OrganizationContext::class)->withoutScope(
                fn () => $query->findOrFail($event->id)
            );
            /** @var Event $locked */

            $innerReadiness = $this->readiness($locked);
            if (! $innerReadiness['ready']) {
                throw new ValidationError(
                    ['readiness' => array_keys(array_filter($innerReadiness['checks'], fn ($v) => $v === false))],
                    'Мероприятие не готово к возобновлению продаж.'
                );
            }

            $sessions = app(OrganizationContext::class)->withoutScope(
                fn () => Session::query()->where('event_id', $locked->id)->get()
            );

            foreach ($sessions as $session) {
                /** @var \Illuminate\Database\Eloquent\Builder<Session> $sq */
                $sq = Session::query();
                $sq->lockForUpdate();
                $lockedSession = app(OrganizationContext::class)->withoutScope(
                    fn () => $sq->find($session->id)
                );
                /** @var Session|null $lockedSession */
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
