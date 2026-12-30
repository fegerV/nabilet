<?php

declare(strict_types=1);

namespace Nabilet\Modules\Events\Services;

use Illuminate\Support\Facades\DB;
use Nabilet\Core\Errors\ValidationError;
use Nabilet\Core\Tenancy\OrganizationContext;
use Nabilet\Modules\Events\Domain\EventStatus;
use Nabilet\Modules\Events\Models\Event;
use Nabilet\Modules\Inventory\Models\InventoryItem;
use Nabilet\Modules\Inventory\StateMachines\InventoryItemStateMachine;
use Nabilet\Modules\Payments\Services\PaymentSettings;
use Nabilet\Modules\Sessions\Models\Session;
use Nabilet\Modules\Sessions\StateMachines\SessionStateMachine;
use Nabilet\Modules\Tickets\Models\TicketTemplate;
use Nabilet\Modules\Venues\Models\HallSchemaVersion;

/**
 * Готовность и управление продажами мероприятия.
 *
 * ЕДИНЫЙ ПОРЯДОК БЛОКИРОВОК: Event → Session → Inventory.
 * Все операции (launch/stop/resume) и переоценка инвентаря в транзакциях
 * блокируют строки именно в этом порядке, чтобы встречные транзакции не
 * взаимоблокировались.
 *
 * НЕМЕДЛЕННЫЙ ЗАПУСК = ПУБЛИКАЦИЯ + ОТКРЫТИЕ ПРОДАЖ В ОДНОЙ ТРАНЗАКЦИИ.
 * Если любой шаг не проходит, не остаётся ни опубликованного анонса без
 * продаж, ни открытых сеансов без объявления.
 */
class EventSalesService
{
    /**
     * Статусы мероприятия, при которых продажи допустимы.
     *
     * Список живёт в домене (`EventStatus::SALES_ALLOWED`): тот же массив
     * использует `EventSalesStatusResolver`, и две копии разошлись бы при
     * первой правке. Имя и форма константы сохранены для существующих
     * потребителей.
     */
    public const ALLOWED_EVENT_STATUSES = EventStatus::SALES_ALLOWED;

    /** Статусы сеанса, которые запуск продаж может перевести в работу. */
    private const OPENABLE_IMMEDIATE = [
        SessionStateMachine::DRAFT,
        SessionStateMachine::SCHEDULED,
        SessionStateMachine::SOLD_OUT,
    ];

    private const OPENABLE_SCHEDULED = [
        SessionStateMachine::DRAFT,
        SessionStateMachine::SCHEDULED,
    ];

    /** Сеансы, которые никогда не открываются автоматически. */
    private const TERMINAL_SESSION_STATUSES = [
        SessionStateMachine::CANCELLED,
        SessionStateMachine::COMPLETED,
    ];

    /** Понятные русские подписи проверок готовности. */
    public const CHECK_LABELS = [
        'has_date' => 'Указана дата проведения',
        'event_date_future' => 'Дата мероприятия в будущем',
        'event_status_valid' => 'Статус мероприятия допускает продажи',
        'has_venue' => 'Указана площадка',
        'has_sessions' => 'Есть сеансы',
        'has_sellable_sessions' => 'Есть будущие активные сеансы',
        'has_published_schema' => 'Опубликована схема зала',
        'has_inventory' => 'Есть продаваемый инвентарь',
        'all_prices_positive' => 'Назначены цены на все места',
        'ticket_template_active' => 'Назначен активный макет билета',
        'payment_configured' => 'Настроена оплата',
        'sales_window_valid' => 'Окно продаж не истекло',
    ];

    /** Шаг мастера, на котором можно исправить проверку. */
    public const CHECK_STEPS = [
        'has_date' => 2,
        'event_date_future' => 2,
        'event_status_valid' => 5,
        'has_venue' => 2,
        'has_sessions' => 2,
        'has_sellable_sessions' => 2,
        'has_published_schema' => 2,
        'has_inventory' => 2,
        'all_prices_positive' => 3,
        'ticket_template_active' => 4,
        'payment_configured' => 5,
        'sales_window_valid' => 5,
    ];

    public function __construct(
        private readonly EventPublicationService $publication,
    ) {}

    /**
     * @return array{ready: bool, checks: array<string, bool>, labels: array<string, string>, steps: array<string, int>, messages: array<string, string>, unpriced_items: int}
     */
    public function readiness(Event $event): array
    {
        app(OrganizationContext::class)->withoutScope(fn () => $event->refresh());

        return $this->computeReadiness($event);
    }

    /**
     * @return array{ready: bool, checks: array<string, bool>, labels: array<string, string>, steps: array<string, int>, messages: array<string, string>, unpriced_items: int}
     */
    private function computeReadiness(Event $event): array
    {
        $checks = [];

        $checks['has_date'] = $event->starts_at !== null;
        $checks['event_date_future'] = $event->starts_at !== null && $event->starts_at->isFuture();
        $checks['event_status_valid'] = in_array((string) $event->status, self::ALLOWED_EVENT_STATUSES, true);
        $checks['has_venue'] = $event->venue_id !== null;

        $sessions = app(OrganizationContext::class)->withoutScope(
            fn () => Session::query()->where('event_id', $event->id)->orderBy('id')->get()
        );
        $checks['has_sessions'] = $sessions->isNotEmpty();

        $sessionIds = $sessions->pluck('id')->all();
        $itemsBySession = [];
        if ($sessionIds !== []) {
            $items = app(OrganizationContext::class)->withoutScope(
                fn () => InventoryItem::query()
                    ->whereIn('session_id', $sessionIds)
                    ->orderBy('id')
                    ->get()
            );
            foreach ($items as $item) {
                $itemsBySession[(int) $item->session_id][] = $item;
            }
        }

        $hasSellableSession = false;
        $hasSchema = true;
        $hasInventory = true;
        $allPricesPositive = true;
        $salesWindowValid = true;
        $unpricedItems = 0;
        $now = now();

        foreach ($sessions as $session) {
            // Отменённые и завершённые сеансы не проверяем на готовность к
            // запуску и не считаем продаваемыми.
            if (in_array((string) $session->status, self::TERMINAL_SESSION_STATUSES, true)) {
                continue;
            }

            $startsAt = $session->starts_at;
            if ($startsAt === null || $startsAt->lessThanOrEqualTo($now)) {
                // Просроченный сеанс открывать нельзя.
                continue;
            }

            $hasSellableSession = true;

            $schemaOk = false;
            if ($session->schema_version_id !== null) {
                $version = app(OrganizationContext::class)->withoutScope(
                    fn () => HallSchemaVersion::query()->find($session->schema_version_id)
                );
                $schemaOk = $version !== null && (string) $version->status === 'published';
            }
            if (! $schemaOk) {
                $hasSchema = false;
            }

            if ($session->sales_end_at !== null && $session->sales_end_at->lessThan($now)) {
                $salesWindowValid = false;
            }

            $items = $itemsBySession[(int) $session->id] ?? [];
            $sessionInventoryOk = false;
            $sessionPricesOk = true;

            foreach ($items as $item) {
                if ((string) $item->status === InventoryItemStateMachine::DISABLED) {
                    continue;
                }
                $capacity = (int) $item->capacity;
                $available = (int) $item->available_quantity;
                if ($capacity > 0 && $available > 0) {
                    $sessionInventoryOk = true;
                }
                if ((int) $item->price_amount <= 0) {
                    $unpricedItems++;
                    $sessionPricesOk = false;
                }
            }

            if (! $sessionInventoryOk) {
                $hasInventory = false;
            }
            if (! $sessionPricesOk) {
                $allPricesPositive = false;
            }
        }

        if (! $hasSellableSession) {
            $hasSchema = false;
            $hasInventory = false;
            $allPricesPositive = false;
            $salesWindowValid = false;
        }

        $checks['has_sellable_sessions'] = $hasSellableSession;
        $checks['has_published_schema'] = $hasSchema;
        $checks['has_inventory'] = $hasInventory;
        $checks['all_prices_positive'] = $allPricesPositive;
        $checks['sales_window_valid'] = $salesWindowValid;

        // Макет обязателен: без активного макета билет не оформляется.
        $templateOk = false;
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

        $ready = ! in_array(false, array_values($checks), true);

        return [
            'ready' => $ready,
            'checks' => $checks,
            'labels' => self::CHECK_LABELS,
            'steps' => self::CHECK_STEPS,
            'messages' => $this->failureMessages($checks),
            'unpriced_items' => $unpricedItems,
        ];
    }

    /**
     * @param  array<string, bool>  $checks
     * @return array<string, string>
     */
    private function failureMessages(array $checks): array
    {
        $messages = [];
        foreach ($checks as $key => $ok) {
            if ($ok) {
                continue;
            }
            $messages[$key] = self::CHECK_LABELS[$key] ?? $key;
        }

        return $messages;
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

        return DB::transaction(function () use ($event, $scheduledAt): Event {
            $locked = $this->lockEvent($event);
            $sessions = $this->lockSessions((int) $locked->id);
            $this->lockInventory($sessions->pluck('id')->all());

            $readiness = $this->computeReadiness($locked);
            if (! $readiness['ready']) {
                throw new ValidationError(
                    ['readiness' => array_keys(array_filter($readiness['checks'], fn ($v) => $v === false))],
                    'Мероприятие не готово к запуску продаж.'
                );
            }

            $now = now();
            $salesStart = $scheduledAt !== null ? new \DateTimeImmutable($scheduledAt) : $now;
            $isFuture = $salesStart > $now;
            $openable = $isFuture ? self::OPENABLE_SCHEDULED : self::OPENABLE_IMMEDIATE;

            $targets = $sessions->filter(
                fn (Session $s): bool => in_array((string) $s->status, $openable, true)
            );

            // Идемпотентность: всё уже открыто и опубликовано — не трогаем
            // расписание продаж (в том числе индивидуальное у сеансов).
            $alreadyPublished = (string) $locked->status === EventStatus::PUBLISHED;
            if ($targets->isEmpty() && $alreadyPublished && ! $isFuture) {
                return $locked->fresh();
            }

            // Немедленный запуск публикует анонс в той же транзакции.
            if (! $alreadyPublished) {
                $this->publication->publish($locked);
            }

            $locked->sales_start_at = $locked->sales_start_at !== null && ! $isFuture
                ? $locked->sales_start_at
                : $salesStart;
            if ($locked->sales_end_at === null && $locked->ends_at !== null) {
                $locked->sales_end_at = $locked->ends_at;
            }
            $locked->save();

            foreach ($sessions as $session) {
                /** @var Session $session */
                if (in_array((string) $session->status, self::TERMINAL_SESSION_STATUSES, true)) {
                    continue;
                }
                if ($session->starts_at === null || $session->starts_at->lessThanOrEqualTo($now)) {
                    continue;
                }

                if ($isFuture) {
                    if (in_array((string) $session->status, self::OPENABLE_SCHEDULED, true)) {
                        $session->status = SessionStateMachine::SCHEDULED;
                    }
                } elseif (in_array((string) $session->status, self::OPENABLE_IMMEDIATE, true)) {
                    $session->status = SessionStateMachine::ON_SALE;
                }

                // Индивидуальные окна продаж сеанса не перезаписываем: ставим
                // общее расписание только туда, где своё ещё не задано.
                if ($session->sales_start_at === null && in_array((string) $session->status, [SessionStateMachine::ON_SALE, SessionStateMachine::SCHEDULED], true)) {
                    $session->sales_start_at = $salesStart;
                }
                if ($session->sales_end_at === null && $locked->sales_end_at !== null) {
                    $session->sales_end_at = $locked->sales_end_at;
                }
                $session->save();
            }

            return app(OrganizationContext::class)->withoutScope(fn () => $locked->fresh());
        });
    }

    public function stop(Event $event): Event
    {
        return DB::transaction(function () use ($event): Event {
            $locked = $this->lockEvent($event);
            $sessions = $this->lockSessions((int) $locked->id);
            $this->lockInventory($sessions->pluck('id')->all());

            foreach ($sessions as $session) {
                /** @var Session $session */
                if (in_array((string) $session->status, [
                    SessionStateMachine::ON_SALE,
                    SessionStateMachine::SOLD_OUT,
                    SessionStateMachine::SCHEDULED,
                ], true)) {
                    $session->status = SessionStateMachine::CLOSED;
                    $session->save();
                }
            }

            return app(OrganizationContext::class)->withoutScope(fn () => $locked->fresh());
        });
    }

    public function resume(Event $event): Event
    {
        return DB::transaction(function () use ($event): Event {
            $locked = $this->lockEvent($event);
            $sessions = $this->lockSessions((int) $locked->id);
            $this->lockInventory($sessions->pluck('id')->all());

            // Возобновлять нечего — операция ничего не меняет.
            $closed = $sessions->filter(
                fn (Session $s): bool => (string) $s->status === SessionStateMachine::CLOSED
            );
            if ($closed->isEmpty()) {
                return app(OrganizationContext::class)->withoutScope(fn () => $locked->fresh());
            }

            $readiness = $this->computeReadiness($locked);
            if (! $readiness['ready']) {
                throw new ValidationError(
                    ['readiness' => array_keys(array_filter($readiness['checks'], fn ($v) => $v === false))],
                    'Мероприятие не готово к возобновлению продаж.'
                );
            }

            $now = now();
            if ($locked->sales_end_at !== null && $now->greaterThan($locked->sales_end_at)) {
                throw new ValidationError(
                    ['sales_end_at' => ['Период продаж завершён.']],
                    'Период продаж завершён.'
                );
            }

            foreach ($sessions as $session) {
                /** @var Session $session */
                if ((string) $session->status !== SessionStateMachine::CLOSED) {
                    continue;
                }
                if ($session->starts_at === null || $session->starts_at->lessThanOrEqualTo($now)) {
                    continue;
                }
                if ($session->sales_end_at !== null && $now->greaterThan($session->sales_end_at)) {
                    continue;
                }
                $session->status = SessionStateMachine::ON_SALE;
                $session->save();
            }

            return app(OrganizationContext::class)->withoutScope(fn () => $locked->fresh());
        });
    }

    /** Заблокировать мероприятие (первый уровень порядка блокировок). */
    private function lockEvent(Event $event): Event
    {
        /** @var \Illuminate\Database\Eloquent\Builder<Event> $query */
        $query = Event::query();
        $query->lockForUpdate();

        /** @var Event $locked */
        $locked = app(OrganizationContext::class)->withoutScope(
            fn () => $query->findOrFail($event->id)
        );

        return $locked;
    }

    /**
     * Заблокировать сеансы мероприятия по возрастанию id (второй уровень).
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, Session>
     */
    private function lockSessions(int $eventId)
    {
        /** @var \Illuminate\Database\Eloquent\Builder<Session> $query */
        $query = Session::query();
        $query->where('event_id', $eventId)->orderBy('id')->lockForUpdate();

        return app(OrganizationContext::class)->withoutScope(fn () => $query->get());
    }

    /**
     * Заблокировать инвентарь сеансов (третий уровень).
     *
     * @param  array<int, int|string>  $sessionIds
     */
    private function lockInventory(array $sessionIds): void
    {
        if ($sessionIds === []) {
            return;
        }

        app(OrganizationContext::class)->withoutScope(function () use ($sessionIds): void {
            InventoryItem::query()
                ->whereIn('session_id', $sessionIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id']);
        });
    }
}
