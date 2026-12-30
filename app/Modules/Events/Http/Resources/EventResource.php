<?php

declare(strict_types=1);

namespace Nabilet\Modules\Events\Http\Resources;

use Nabilet\Modules\Inventory\StateMachines\InventoryItemStateMachine;
use Nabilet\Modules\Events\Models\Event;
use Nabilet\Modules\Events\Domain\EventSalesFacts;
use Nabilet\Modules\Events\Domain\EventSalesStatusResolver;
use Nabilet\Modules\Events\Domain\SessionSalesFacts;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EventResource extends JsonResource
{
    /**
     * @param Request $request
     * @return array<string, mixed>
     */
    public function toArray($request): array
    {
        /** @var Event $this */
        $venue = $this->sessions
            ?->first(fn ($s) => $s->venue !== null)?->venue;

        $now = now();
        $salesResolver = new EventSalesStatusResolver();
        $eventSalesFacts = new EventSalesFacts(
            status: (string) $this->status,
            minPriceAmount: $this->min_price_amount !== null ? (int) $this->min_price_amount : null,
        );

        // Факты сеансов строим один раз: из них же считается `sales_open`
        // каждого сеанса и итоговый `sales_status`. Так дата и статус на
        // карточке всегда относятся к одному и тому же сеансу.
        $sessionSalesFacts = [];
        $sessionSalesFactsById = [];
        if ($this->resource->relationLoaded('sessions')) {
            foreach ($this->sessions as $session) {
                $facts = self::sessionSalesFacts($session);
                $sessionSalesFacts[] = $facts;
                $sessionSalesFactsById[(int) $session->id] = $facts;
            }
        }

        $salesStatus = $salesResolver->resolve($eventSalesFacts, $sessionSalesFacts, $now);

        return [
            'id' => $this->id,
            'public_id' => $this->public_id,
            'slug' => $this->slug,
            'organization_id' => $this->organization_id,
            'primary_session_id' => $this->primary_session_id,
            'venue_id' => $this->venue_id,
            'schema_version_id' => $this->schema_version_id,
            'starts_at' => $this->starts_at?->toIso8601String(),
            'ends_at' => $this->ends_at?->toIso8601String(),
            'timezone' => $this->timezone,
            // Макет билета. Отдаётся и id (для формы), и имя (для списка):
            // без имени админка показывала бы «Шаблон #4» и заставляла
            // открывать справочник, чтобы понять, что выбрано.
            'ticket_template_id' => $this->ticket_template_id,
            'ticket_template_name' => $this->whenLoaded('ticketTemplate', fn () => $this->ticketTemplate?->name),
            'category' => $this->whenLoaded('category', fn() => new EventCategoryResource($this->category)),
            'title' => $this->title,
            'description' => $this->description,
            'short_description' => $this->short_description,
            'status' => $this->status,
            // Единый эффективный статус продаж для публичной карточки. Считает
            // его доменный резолвер по тем же фактам, что и `sales_open`:
            // фронт показывает только это значение и не выводит второй статус
            // события. `sales_session_id` — сеанс, к которому относится статус
            // (его дату показывает карточка); для статусов уровня мероприятия
            // он `null`.
            'sales_status' => $salesStatus->status,
            'salesStatus' => $salesStatus->status,
            'sales_session_id' => $salesStatus->sessionId,
            'salesSessionId' => $salesStatus->sessionId,
            'published_at' => $this->published_at?->toIso8601String(),
            'age_limit' => $this->age_limit,
            'duration_minutes' => $this->duration_minutes,
            'poster' => $this->poster,
            'cover' => $this->cover,
            'seo_title' => $this->seo_title,
            'seo_description' => $this->seo_description,
            // Директивы индексации (аудит P-23).
            //
            // Поле стало ЗАПИСЫВАЕМЫМ (`StoreEventRequest`/`UpdateEventRequest`
            // принимают его с проверкой директив), поэтому оно обязано быть и
            // ЧИТАЕМЫМ: иначе админка не сможет показать текущее значение и
            // правка стирала бы его на каждом сохранении — «поле есть, но
            // увидеть его негде» ровно так же ломает управление индексацией,
            // как отсутствие валидации.
            'robots' => $this->robots,
            'venue' => $venue ? [
                'name' => $venue->name,
                'city' => $venue->city ?? null,
            ] : null,
            // «от N ₽» на карточке витрины. Значение приходит атрибутом
            // `min_price_amount` от `EventRepository` (список афиши) или
            // `EventRepository::minPriceFor()` (карточка по slug). На путях без
            // расчёта (админка) — `null`: витрина отличает «цена есть» от
            // «цены нет» и показывает прочерк, а не 0 ₽.
            'price_from_minor' => $this->min_price_amount ?? null,
            'priceFromMinor' => $this->min_price_amount ?? null,
            'sessions' => $this->whenLoaded('sessions', fn() => $this->sessions
                ->map(function ($s) use ($salesResolver, $eventSalesFacts, $sessionSalesFactsById, $now) {
                    $facts = $sessionSalesFactsById[(int) $s->id] ?? self::sessionSalesFacts($s);
                    $salesOpen = $salesResolver->isSessionSalesOpen($eventSalesFacts, $facts, $now);

                    return [
                        'id' => $s->id,
                        'starts_at' => $s->starts_at?->toIso8601String(),
                        'startsAt' => $s->starts_at?->toIso8601String(),
                        'hall' => $s->hall?->name,
                        // Аудит 1.2: каталог приносит `available_seats_count`
                        // (один COUNT на страницу), а не весь инвентарь сеанса.
                        // Фолбэк на коллекцию — для путей, где связь загружена,
                        // но агрегат не считался (админские сценарии).
                        'available_seats' => $s->available_seats_count
                            ?? $s->inventoryItems
                                ->filter(fn ($i) => ($i->available_quantity ?? 0) > 0
                                    && ($i->status === InventoryItemStateMachine::AVAILABLE
                                        || ($i->type === 'standing' && ! in_array($i->status, [InventoryItemStateMachine::DISABLED, InventoryItemStateMachine::BLOCKED], true))))
                                ->sum(fn ($i) => (int) ($i->available_quantity ?? 0)),
                        'availableSeats' => $s->available_seats_count
                            ?? $s->inventoryItems
                                ->filter(fn ($i) => ($i->available_quantity ?? 0) > 0
                                    && ($i->status === InventoryItemStateMachine::AVAILABLE
                                        || ($i->type === 'standing' && ! in_array($i->status, [InventoryItemStateMachine::DISABLED, InventoryItemStateMachine::BLOCKED], true))))
                                ->sum(fn ($i) => (int) ($i->available_quantity ?? 0)),
                        'total_seats' => $s->total_seats_count ?? $s->inventoryItems
                            ->whereNotIn('status', [InventoryItemStateMachine::BLOCKED, InventoryItemStateMachine::DISABLED])
                            ->sum(fn ($i) => (int) ($i->capacity ?? 0)),
                        'totalSeats' => $s->total_seats_count ?? $s->inventoryItems
                            ->whereNotIn('status', [InventoryItemStateMachine::BLOCKED, InventoryItemStateMachine::DISABLED])
                            ->sum(fn ($i) => (int) ($i->capacity ?? 0)),
                        'held_seats' => $s->held_seats_count ?? 0,
                        'heldSeats' => $s->held_seats_count ?? 0,
                        'sold_seats' => $s->sold_seats_count ?? 0,
                        'soldSeats' => $s->sold_seats_count ?? 0,
                        'status' => $s->status,
                        // Серверный признак доступности продаж: учитывает статус
                        // мероприятия, статус сеанса, окно продаж, цену и остаток.
                        // Считается тем же резолвером, что и `sales_status`.
                        'sales_open' => $salesOpen,
                        'salesOpen' => $salesOpen,
                    ];
                })
                ->toArray()),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Факты сеанса для доменного резолвера.
     *
     * Ничего не запрашивает сверх того, что ресурс читал и раньше: если
     * агрегата `available_seats_count` нет (админские пути), фолбэк идёт по
     * уже нужной для `available_seats` коллекции `inventoryItems`. На витрине
     * агрегат всегда гидратирован репозиторием, поэтому инвентарь не
     * загружается.
     */
    private static function sessionSalesFacts(\Nabilet\Modules\Sessions\Models\Session $session): SessionSalesFacts
    {
        $inventoryItems = [];
        if ($session->available_seats_count === null) {
            $inventoryItems = $session->inventoryItems
                ->map(static fn ($item): array => [
                    'available_quantity' => (int) ($item->available_quantity ?? 0),
                    'price_amount' => (int) ($item->price_amount ?? 0),
                ])
                ->all();
        }

        return new SessionSalesFacts(
            id: (int) $session->id,
            status: (string) $session->status,
            startsAt: $session->starts_at,
            salesStartAt: $session->sales_start_at,
            salesEndAt: $session->sales_end_at,
            availableSeatsCount: $session->available_seats_count !== null
                ? (int) $session->available_seats_count
                : null,
            inventoryItems: $inventoryItems,
        );
    }
}
