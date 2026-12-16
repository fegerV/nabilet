<?php

declare(strict_types=1);

namespace Nabilet\Modules\Events\Services;

use Illuminate\Support\Facades\DB;
use Nabilet\Core\Tenancy\OrganizationContext;
use Nabilet\Modules\Events\Domain\EventStatus;
use Nabilet\Modules\Events\Models\Event;
use Nabilet\Modules\Events\Models\EventTranslation;
use Nabilet\Modules\Inventory\Models\InventoryItem;
use Nabilet\Modules\Inventory\Services\InventoryService;
use Nabilet\Modules\Media\Domain\MediaEntityType;
use Nabilet\Modules\Media\Models\MediaAsset;
use Nabilet\Modules\Media\Models\MediaLink;
use Nabilet\Modules\Media\Services\MediaService;
use Nabilet\Modules\Sessions\Models\Session;
use Nabilet\Modules\Sessions\StateMachines\SessionStateMachine;
use Nabilet\Modules\Venues\Models\HallSchemaVersion;

/**
 * Дублирование мероприятия.
 *
 * Копия всегда создаётся черновиком. Сеансы копируются без продаж: новый
 * сеанс получает статус `draft` и пустые окна продаж, а инвентарь строится
 * заново из схемы зала. Заказы, билеты, бронирования, корзины и промокоды
 * исходного мероприятия не переносятся никогда — это история продаж, а не
 * часть карточки.
 */
final class EventDuplicationService
{
    public function __construct(
        private readonly EventService $events,
        private readonly InventoryService $inventory,
        private readonly MediaService $media,
    ) {}

    /**
     * @param  array<string, mixed>  $options
     */
    public function duplicate(Event $source, array $options = []): Event
    {
        $includeSessions = (bool) ($options['include_sessions'] ?? true);
        $includePrices = $includeSessions && (bool) ($options['include_prices'] ?? true);
        $includeTranslations = (bool) ($options['include_translations'] ?? true);
        $includeGallery = (bool) ($options['include_gallery'] ?? true);
        $includeArtists = (bool) ($options['include_artists'] ?? true);
        $includeTemplate = (bool) ($options['include_ticket_template'] ?? true);
        $newPrimaryDate = isset($options['starts_at']) && is_string($options['starts_at']) && trim($options['starts_at']) !== ''
            ? trim($options['starts_at'])
            : null;

        return DB::transaction(function () use (
            $source,
            $includeSessions,
            $includePrices,
            $includeTranslations,
            $includeGallery,
            $includeArtists,
            $includeTemplate,
            $newPrimaryDate,
        ): Event {
            $copy = $this->events->create([
                'organization_id' => $source->organization_id,
                'category_id' => $source->category_id,
                'ticket_template_id' => $includeTemplate ? $source->ticket_template_id : null,
                'title' => $this->copyTitle((string) $source->title),
                'slug' => $this->uniqueCopySlug((string) $source->slug),
                'short_description' => $source->short_description,
                'description' => $source->description,
                'poster' => $source->poster,
                'cover' => $source->cover,
                'age_limit' => $source->age_limit,
                'duration_minutes' => $source->duration_minutes,
                'seo_title' => $source->seo_title,
                'seo_description' => $source->seo_description,
                'robots' => $source->robots,
                'timezone' => $source->timezone,
                'status' => EventStatus::DRAFT,
            ]);

            if ($includeSessions) {
                $this->copySessions($source, $copy, $includePrices, $newPrimaryDate);
            }

            if ($includeTranslations) {
                $this->copyTranslations($source, $copy);
            }

            if ($includeGallery) {
                $this->copyGallery($source, $copy);
            }

            if ($includeArtists) {
                $this->copyArtists($source, $copy);
            }

            return $copy->fresh() ?? $copy;
        });
    }

    private function copySessions(Event $source, Event $copy, bool $includePrices, ?string $newPrimaryDate = null): void
    {
        $sourceSessions = app(OrganizationContext::class)->withoutScope(
            fn () => Session::query()
                ->where('event_id', $source->id)
                ->orderBy('id')
                ->get()
        );

        // Сдвиг всех дат относительно новой основной даты: сохраняем
        // интервалы между сеансами (тур, несколько дней).
        $shift = null;
        if ($newPrimaryDate !== null) {
            $sourcePrimary = $sourceSessions->firstWhere('id', $source->primary_session_id)
                ?? $sourceSessions->first();
            if ($sourcePrimary !== null && $sourcePrimary->starts_at !== null) {
                $candidate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $newPrimaryDate) === 1
                    ? $newPrimaryDate . ' ' . $sourcePrimary->starts_at->format('H:i:s')
                    : $newPrimaryDate;
                try {
                    $target = new \DateTimeImmutable($candidate);
                    $shift = $target->getTimestamp() - $sourcePrimary->starts_at->getTimestamp();
                } catch (\Throwable $e) {
                    $shift = null;
                }
            }
        }

        /** @var array<int, array{id: int, source: Session}> $copied */
        $copied = [];
        foreach ($sourceSessions as $sourceSession) {
            $newSession = Session::query()->create([
                'event_id' => $copy->id,
                'venue_id' => $sourceSession->venue_id,
                'hall_id' => $sourceSession->hall_id,
                'schema_version_id' => $sourceSession->schema_version_id,
                'starts_at' => $this->shiftDate($sourceSession->starts_at, $shift),
                'ends_at' => $this->shiftDate($sourceSession->ends_at, $shift),
                'timezone' => $sourceSession->timezone,
                'status' => SessionStateMachine::DRAFT,
                // Окна продаж не переносим: расписание продаж копии
                // планирует организатор, а не история прошлого запуска.
                'sales_start_at' => null,
                'sales_end_at' => null,
            ]);

            $schema = app(OrganizationContext::class)->withoutScope(
                fn () => HallSchemaVersion::query()->find($sourceSession->schema_version_id)
            );
            if ($schema !== null) {
                $this->inventory->generateFromSchema($schema, $newSession);
            }

            if ($includePrices) {
                $this->copyPrices((int) $sourceSession->id, (int) $newSession->id);
            }

            $copied[(int) $sourceSession->id] = ['id' => (int) $newSession->id, 'source' => $sourceSession];
        }

        if ($copied === []) {
            return;
        }

        $primary = $copied[(int) $source->primary_session_id] ?? reset($copied);
        $sourcePrimary = $primary['source'];

        $copy->forceFill([
            'primary_session_id' => $primary['id'],
            'venue_id' => $sourcePrimary->venue_id,
            'schema_version_id' => $sourcePrimary->schema_version_id,
            'starts_at' => $this->shiftDate($sourcePrimary->starts_at, $shift),
            'ends_at' => $this->shiftDate($sourcePrimary->ends_at, $shift),
        ])->save();
    }

    private function shiftDate(?\DateTimeInterface $date, ?int $shift): ?\DateTimeInterface
    {
        if ($date === null || $shift === null || $shift === 0) {
            return $date;
        }

        return (new \DateTimeImmutable($date->format('Y-m-d H:i:s')))->modify(sprintf('%+d seconds', $shift));
    }

    private function copyPrices(int $sourceSessionId, int $newSessionId): void
    {
        $sourceItems = app(OrganizationContext::class)->withoutScope(
            fn () => InventoryItem::query()->where('session_id', $sourceSessionId)->get()
        );
        $newItems = app(OrganizationContext::class)->withoutScope(
            fn () => InventoryItem::query()->where('session_id', $newSessionId)->get()
        );

        $prices = [];
        foreach ($sourceItems as $item) {
            $key = $item->seat_id !== null
                ? 'seat:' . $item->seat_id
                : 'zone:' . $item->standing_zone_id;
            $prices[$key] = [
                'price_amount' => (int) $item->price_amount,
                'currency' => (string) ($item->currency ?? 'RUB'),
            ];
        }

        foreach ($newItems as $item) {
            $key = $item->seat_id !== null
                ? 'seat:' . $item->seat_id
                : 'zone:' . $item->standing_zone_id;
            // Цена переносится только на позицию, которой есть соответствие в
            // новой геометрии (то же место или та же стоячая зона). Цены
            // позиций, которых в новой схеме нет, не применяются.
            if (! isset($prices[$key])) {
                continue;
            }
            $item->forceFill([
                'price_amount' => $prices[$key]['price_amount'],
                'currency' => $prices[$key]['currency'],
            ])->save();
        }
    }

    private function copyTranslations(Event $source, Event $copy): void
    {
        $translations = app(OrganizationContext::class)->withoutScope(
            fn () => EventTranslation::query()->where('event_id', $source->id)->get()
        );

        foreach ($translations as $translation) {
            EventTranslation::query()->create([
                'event_id' => $copy->id,
                'locale' => $translation->locale,
                'title' => $translation->title,
                'short_description' => $translation->short_description,
                'description' => $translation->description,
                'seo_title' => $translation->seo_title,
                'seo_description' => $translation->seo_description,
            ]);
        }
    }

    private function copyGallery(Event $source, Event $copy): void
    {
        $links = MediaLink::query()
            ->where('entity_type', MediaEntityType::EVENT)
            ->where('entity_id', $source->id)
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        foreach ($links as $link) {
            $asset = app(OrganizationContext::class)->withoutScope(
                fn () => MediaAsset::query()->find($link->media_asset_id)
            );
            if ($asset === null) {
                continue;
            }
            $this->media->attach(
                $asset,
                MediaEntityType::EVENT,
                (int) $copy->id,
                (string) $link->role,
                (int) $link->position,
            );
        }
    }

    private function copyArtists(Event $source, Event $copy): void
    {
        $rows = DB::table('artist_event')
            ->where('event_id', $source->id)
            ->get();

        foreach ($rows as $row) {
            $copy->artists()->attach((int) $row->artist_id, [
                'is_headliner' => (bool) $row->is_headliner,
                'sort_order' => (int) $row->sort_order,
            ]);
        }
    }

    private function copyTitle(string $title): string
    {
        $trimmed = trim($title);
        $suffix = ' (копия)';
        $limit = 255 - mb_strlen($suffix);

        return ($trimmed === '' ? 'Мероприятие' : mb_substr($trimmed, 0, $limit)) . $suffix;
    }

    private function uniqueCopySlug(string $sourceSlug): string
    {
        $base = trim($sourceSlug);
        if ($base === '') {
            $base = 'event';
        }
        $suffix = '-kopiya';
        $base = rtrim(mb_substr($base, 0, 255 - mb_strlen($suffix) - 6), '-');
        $candidate = $base . $suffix;
        $counter = 2;

        while (app(OrganizationContext::class)->withoutScope(
            fn () => Event::withTrashed()->where('slug', $candidate)->exists()
        )) {
            $candidate = $base . $suffix . '-' . $counter;
            $counter++;
        }

        return $candidate;
    }
}
