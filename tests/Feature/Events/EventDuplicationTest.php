<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Nabilet\Core\Tenancy\OrganizationContext;
use Nabilet\Modules\Core\Users\Models\User;
use Nabilet\Modules\Events\Models\EventTranslation;
use Nabilet\Modules\Venues\Models\HallSchemaVersion;
use Tests\TestCase;

/**
 * Дублирование мероприятия: копия — черновик, продажи не переносятся.
 */
final class EventDuplicationTest extends TestCase
{
    use RefreshDatabase;

    private function seedOrganization(): int
    {
        $now = now()->toDateTimeString();

        return (int) DB::table('organizations')->insertGetId([
            'public_id' => (string) Str::ulid()->toBase32(),
            'name' => 'Организация дублей',
            'slug' => 'dup-org-' . Str::random(6),
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function actingAsAdmin(int $organizationId): User
    {
        $now = now();

        $userId = (int) DB::table('users')->insertGetId([
            'public_id' => (string) Str::ulid()->toBase32(),
            'status' => 'active',
            'locale' => 'ru',
            'timezone' => 'UTC',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $roleId = DB::table('roles')->where('slug', 'admin')->value('id');
        if ($roleId === null) {
            $roleId = (int) DB::table('roles')->insertGetId([
                'name' => 'Администратор',
                'slug' => 'admin',
            ]);
        }

        DB::table('user_roles')->insert([
            'user_id' => $userId,
            'organization_id' => $organizationId,
            'role_id' => (int) $roleId,
            'created_at' => $now,
        ]);

        DB::table('user_organization')->insert([
            'user_id' => $userId,
            'organization_id' => $organizationId,
            'role_id' => (int) $roleId,
            'created_at' => $now,
        ]);

        $user = User::query()->findOrFail($userId);
        $this->actingAs($user, 'api');

        return $user;
    }

    private function seedVenueAndSchema(int $organizationId): array
    {
        $now = now()->toDateTimeString();

        $venueId = (int) DB::table('venues')->insertGetId([
            'public_id' => (string) Str::ulid()->toBase32(),
            'organization_id' => $organizationId,
            'name' => 'Зал дублей',
            'slug' => 'venue-dup-' . Str::random(6),
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('venues')->where('id', $venueId)->update(['hall_name' => 'Основной зал']);

        $schema = HallSchemaVersion::query()->create([
            'hall_id' => $venueId,
            'venue_id' => $venueId,
            'version' => 1,
            'revision' => 1,
            'status' => 'published',
            'published_at' => $now,
            'schema_json' => [
                'version' => '1.0',
                'canvas' => ['width' => 900, 'height' => 620],
                'sectors' => [[
                    'id' => 'sec-parter',
                    'name' => 'Партер',
                    'x' => 100,
                    'y' => 100,
                    'priceMinor' => 100000,
                    'type' => 'seated',
                    'shape' => 'grid',
                    'rowPrices' => [],
                    'seats' => [
                        ['id' => 's1', 'row' => 1, 'number' => 1, 'kind' => 'standard', 'x' => 0, 'y' => 0],
                        ['id' => 's2', 'row' => 1, 'number' => 2, 'kind' => 'standard', 'x' => 22, 'y' => 0],
                    ],
                ]],
                'staticObjects' => [[
                    'id' => 'zone-1',
                    'kind' => 'standing',
                    'x' => 300,
                    'y' => 380,
                    'width' => 300,
                    'height' => 100,
                    'text' => 'Танцпол',
                    'capacity' => 150,
                    'priceMinor' => 50000,
                ]],
            ],
        ]);

        return [$venueId, (int) $schema->id];
    }

    private function createSourceEvent(int $organizationId): array
    {
        $eventRes = $this->postJson('/api/v1/events', [
            'organization_id' => $organizationId,
            'title' => 'Новогодний концерт',
            'slug' => 'novogodnij-koncert-' . Str::random(4),
            'short_description' => 'Описание исходника',
            'age_limit' => '12+',
        ])->assertStatus(201);
        $eventId = (int) $eventRes->json('data.id');

        [$venueId, $schemaId] = $this->seedVenueAndSchema($organizationId);

        $startsAt = now()->addDays(10)->setTime(19, 0)->toDateTimeString();

        $sessionRes = $this->postJson('/api/v1/sessions', [
            'event_id' => $eventId,
            'venue_id' => $venueId,
            'hall_id' => $venueId,
            'schema_version_id' => $schemaId,
            'starts_at' => $startsAt,
            'status' => 'draft',
            'sales_start_at' => now()->subDay()->toDateTimeString(),
            'sales_end_at' => now()->addDay()->toDateTimeString(),
        ])->assertStatus(201);
        $sessionId = (int) $sessionRes->json('data.id');

        DB::table('events')->where('id', $eventId)->update([
            'primary_session_id' => $sessionId,
            'venue_id' => $venueId,
            'schema_version_id' => $schemaId,
            'starts_at' => $startsAt,
        ]);

        // Цены исходника отличаются от цен схемы: так видно, что переносятся
        // именно цены мероприятия, а не значения по умолчанию из схемы.
        $items = DB::table('inventory_items')->where('session_id', $sessionId)->get();
        foreach ($items as $item) {
            DB::table('inventory_items')->where('id', $item->id)->update([
                'price_amount' => $item->type === 'standing' ? 250000 : 150000,
            ]);
        }

        // Исходник уже в продаже; одно место продано.
        DB::table('sessions')->where('id', $sessionId)->update(['status' => 'on_sale']);
        $sold = DB::table('inventory_items')->where('session_id', $sessionId)->where('type', 'seat')->first();
        DB::table('inventory_items')->where('id', $sold->id)->update([
            'status' => 'sold',
            'available_quantity' => 0,
        ]);

        EventTranslation::query()->create([
            'event_id' => $eventId,
            'locale' => 'en',
            'title' => 'New Year Concert',
            'short_description' => 'Source description',
        ]);

        return [$eventId, $sessionId];
    }

    public function test_duplicate_creates_a_draft_copy_without_sales(): void
    {
        $organizationId = $this->seedOrganization();
        $this->actingAsAdmin($organizationId);
        [$sourceId, $sourceSessionId] = $this->createSourceEvent($organizationId);
        $sourceEvent = DB::table('events')->where('id', $sourceId)->first();

        $response = $this->postJson("/api/v1/events/{$sourceId}/duplicate");
        $response->assertStatus(201);
        $copyId = (int) $response->json('data.id');

        $this->assertNotSame($sourceId, $copyId);

        $copy = DB::table('events')->where('id', $copyId)->first();
        $this->assertSame('draft', (string) $copy->status);
        $this->assertNull($copy->published_at);
        $this->assertSame('Новогодний концерт (копия)', (string) $copy->title);
        $this->assertNotSame((string) $sourceEvent->slug, (string) $copy->slug);
        $this->assertStringStartsWith((string) $sourceEvent->slug, (string) $copy->slug);
        $this->assertSame($organizationId, (int) $copy->organization_id);
        $this->assertSame('12+', (string) $copy->age_limit);
        $this->assertNotNull($copy->primary_session_id);
        $this->assertNotSame($sourceSessionId, (int) $copy->primary_session_id);

        $copySessions = DB::table('sessions')->where('event_id', $copyId)->get();
        $this->assertCount(1, $copySessions);
        $copySession = $copySessions[0];
        $this->assertSame('draft', (string) $copySession->status);
        $this->assertNull($copySession->sales_start_at);
        $this->assertNull($copySession->sales_end_at);
        $this->assertSame((int) $copy->primary_session_id, (int) $copySession->id);

        // Инвентарь новый: все позиции доступны, проданное место исходника
        // не делает место копии проданным.
        $copyItems = DB::table('inventory_items')->where('session_id', $copySession->id)->get();
        $this->assertCount(3, $copyItems);
        $this->assertSame(3, $copyItems->where('status', 'available')->count());
        $this->assertSame(2, $copyItems->where('type', 'seat')->where('available_quantity', 1)->count());
        $standing = $copyItems->firstWhere('type', 'standing');
        $this->assertNotNull($standing);
        $this->assertSame(150, (int) $standing->available_quantity);

        // Цены перенесены с исходника.
        foreach ($copyItems as $item) {
            $expected = $item->type === 'standing' ? 250000 : 150000;
            $this->assertSame($expected, (int) $item->price_amount);
        }

        // Продаж, заказов, билетов и бронирований у копии нет.
        $this->assertSame(0, DB::table('orders')->where('event_id', $copyId)->count());
        $this->assertSame(0, DB::table('seat_holds')->whereIn(
            'inventory_item_id',
            $copyItems->pluck('id')->all()
        )->count());

        // Переводы скопированы.
        $translation = DB::table('event_translations')->where('event_id', $copyId)->first();
        $this->assertNotNull($translation);
        $this->assertSame('New Year Concert', (string) $translation->title);

        // Исходник не изменился.
        $this->assertSame('draft', (string) DB::table('events')->where('id', $sourceId)->value('status'));
        $this->assertSame('on_sale', (string) DB::table('sessions')->where('id', $sourceSessionId)->value('status'));
        $this->assertSame(1, DB::table('inventory_items')->where('session_id', $sourceSessionId)->where('status', 'sold')->count());
    }

    public function test_second_copy_gets_a_unique_slug(): void
    {
        $organizationId = $this->seedOrganization();
        $this->actingAsAdmin($organizationId);
        [$sourceId] = $this->createSourceEvent($organizationId);

        $first = $this->postJson("/api/v1/events/{$sourceId}/duplicate")->assertStatus(201);
        $second = $this->postJson("/api/v1/events/{$sourceId}/duplicate")->assertStatus(201);

        $this->assertSame(
            (string) $first->json('data.slug') . '-2',
            (string) $second->json('data.slug')
        );
    }

    public function test_options_can_skip_sessions_prices_and_other_data(): void
    {
        $organizationId = $this->seedOrganization();
        $this->actingAsAdmin($organizationId);
        [$sourceId] = $this->createSourceEvent($organizationId);

        $noSessions = $this->postJson("/api/v1/events/{$sourceId}/duplicate", [
            'include_sessions' => false,
            'include_translations' => false,
        ])->assertStatus(201);
        $noSessionsId = (int) $noSessions->json('data.id');

        $this->assertSame(0, DB::table('sessions')->where('event_id', $noSessionsId)->count());
        $this->assertSame(0, DB::table('event_translations')->where('event_id', $noSessionsId)->count());
        $this->assertNull(DB::table('events')->where('id', $noSessionsId)->value('primary_session_id'));

        $noPrices = $this->postJson("/api/v1/events/{$sourceId}/duplicate", [
            'include_prices' => false,
        ])->assertStatus(201);
        $noPricesSession = DB::table('sessions')->where('event_id', (int) $noPrices->json('data.id'))->first();
        $this->assertNotNull($noPricesSession);
        $prices = DB::table('inventory_items')->where('session_id', $noPricesSession->id)->pluck('price_amount')->map(fn ($p) => (int) $p)->all();
        $this->assertNotContains(150000, $prices);
        $this->assertNotContains(250000, $prices);
    }

    public function test_duplicate_with_new_date_shifts_all_sessions_by_the_same_offset(): void
    {
        $organizationId = $this->seedOrganization();
        $this->actingAsAdmin($organizationId);
        [$sourceId, $sourceSessionId] = $this->createSourceEvent($organizationId);

        $sourceSession = DB::table('sessions')->where('id', $sourceSessionId)->first();
        $now = now()->toDateTimeString();

        // Второй сеанс на 3 дня позже в том же зале и с той же геометрией.
        $secondId = (int) DB::table('sessions')->insertGetId([
            'public_id' => (string) Str::ulid()->toBase32(),
            'organization_id' => $organizationId,
            'event_id' => $sourceId,
            'venue_id' => $sourceSession->venue_id,
            'hall_id' => $sourceSession->hall_id,
            'schema_version_id' => $sourceSession->schema_version_id,
            'starts_at' => now()->addDays(13)->setTime(19, 0)->toDateTimeString(),
            'timezone' => 'Asia/Almaty',
            'status' => 'draft',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        foreach (DB::table('inventory_items')->where('session_id', $sourceSessionId)->get() as $item) {
            DB::table('inventory_items')->insert([
                'public_id' => (string) Str::ulid()->toBase32(),
                'organization_id' => $organizationId,
                'session_id' => $secondId,
                'type' => $item->type,
                'seat_id' => $item->seat_id,
                'standing_zone_id' => $item->standing_zone_id,
                'price_amount' => $item->price_amount,
                'currency' => 'RUB',
                'capacity' => $item->capacity,
                'available_quantity' => $item->capacity,
                'status' => 'available',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $newDate = now()->addDays(40)->format('Y-m-d');
        $response = $this->postJson("/api/v1/events/{$sourceId}/duplicate", [
            'starts_at' => $newDate,
        ])->assertStatus(201);
        $copyId = (int) $response->json('data.id');

        $copySessions = DB::table('sessions')->where('event_id', $copyId)->orderBy('starts_at')->get();
        $this->assertCount(2, $copySessions);
        $this->assertSame($newDate, substr((string) $copySessions[0]->starts_at, 0, 10));
        $this->assertSame('19:00:00', substr((string) $copySessions[0]->starts_at, 11, 8));
        // Интервал между сеансами сохранился.
        $this->assertSame(
            $newDate,
            substr((string) \Illuminate\Support\Carbon::parse($copySessions[1]->starts_at)->subDays(3)->toDateTimeString(), 0, 10)
        );
        $copy = DB::table('events')->where('id', $copyId)->first();
        $this->assertSame($newDate, substr((string) $copy->starts_at, 0, 10));
        // Расписание продаж не переносится.
        foreach ($copySessions as $session) {
            $this->assertNull($session->sales_start_at);
            $this->assertNull($session->sales_end_at);
        }
    }

    public function test_anonymous_request_cannot_duplicate(): void
    {
        $organizationId = $this->seedOrganization();
        $this->actingAsAdmin($organizationId);
        [$sourceId] = $this->createSourceEvent($organizationId);
        $this->app['auth']->forgetGuards();

        $this->postJson("/api/v1/events/{$sourceId}/duplicate")->assertStatus(401);

        $this->assertSame(1, DB::table('events')->where('organization_id', $organizationId)->count());
    }
}
