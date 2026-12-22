<?php

declare(strict_types=1);

namespace Nabilet\Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Nabilet\Modules\Core\Users\Models\User;

/**
 * Три тестовых мероприятия QA-набора (этап 2 ТЗ).
 *
 *  1. «Вавилон»      — свободная рассадка (standing), 300 билетов, одна цена.
 *  2. «Театр СурГУ»  — 400 нумерованных мест, 3 ценовые зоны.
 *  3. «Филармония»   — 600 нумерованных мест, 5 ценовых зон, 2 сеанса.
 *
 * Площадка, мероприятие, публикация и запуск продаж проходят через реальные
 * HTTP-ручки; версия схемы зала сохраняется в БД в rows-формате, который
 * понимает `InventoryService::generateFromSchema()`. Инвентарь и геометрия
 * создаются самим приложением, а не вставляются вручную — поэтому фикстура
 * проверяет и цепочку «схема → сеанс → инвентарь».
 */
trait TestEventsFixtures
{
    use StaffAuth;

    protected function seedQaOrganization(string $name = 'QA-организация'): int
    {
        $now = now()->toDateTimeString();

        return (int) DB::table('organizations')->insertGetId([
            'public_id' => (string) Str::ulid()->toBase32(),
            'name' => $name,
            'slug' => 'qa-org-' . Str::lower(Str::random(8)),
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    protected function seedQaBuyer(string $email = 'qa-buyer@example.test', string $password = 'Kv7#mRta2!Qz'): User
    {
        $now = now()->toDateTimeString();

        $id = (int) DB::table('users')->insertGetId([
            'public_id' => (string) Str::ulid()->toBase32(),
            'email' => $email,
            'password' => Hash::make($password),
            'first_name' => 'Тестовый',
            'last_name' => 'Покупатель',
            'status' => 'active',
            'locale' => 'ru',
            'timezone' => 'Asia/Yekaterinburg',
            'email_verified_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return User::query()->findOrFail($id);
    }

    /**
     * Вавилон: standing-зона на 300 билетов, один сеанс.
     *
     * @return array<string, mixed>
     */
    protected function seedBabylonEvent(int $organizationId): array
    {
        $this->actingAsStaff($organizationId);

        [$venueId, $hallId] = $this->qaCreateVenue('Вавилон', 'Сургут');
        $schemaVersionId = $this->qaCreatePublishedSchema($organizationId, $venueId, $hallId, [
            [
                'name' => 'Танцпол',
                'code' => 'dancefloor',
                'price' => 3_000_000,
                'standing_capacity' => 300,
            ],
        ]);

        return $this->qaCreateEvent(
            $organizationId,
            'Вавилон — концерт со свободной рассадкой',
            'vavilon-koncert-' . Str::lower(Str::random(5)),
            now()->addDays(10)->setTime(20, 0),
            $venueId,
            $hallId,
            $schemaVersionId,
        );
    }

    /**
     * Театр СурГУ: 400 мест (20 рядов × 20 мест), 3 ценовые зоны.
     *
     * @return array<string, mixed>
     */
    protected function seedSurguEvent(int $organizationId): array
    {
        $this->actingAsStaff($organizationId);

        [$venueId, $hallId] = $this->qaCreateVenue('Театр СурГУ', 'Сургут');
        $schemaVersionId = $this->qaCreatePublishedSchema($organizationId, $venueId, $hallId, [
            ['name' => 'Партер', 'code' => 'parter', 'price' => 1_500_000, 'from_row' => 1, 'to_row' => 8, 'seats_per_row' => 20],
            ['name' => 'Балкон', 'code' => 'balcony', 'price' => 1_000_000, 'from_row' => 9, 'to_row' => 14, 'seats_per_row' => 20],
            ['name' => 'Галёрка', 'code' => 'gallery', 'price' => 600_000, 'from_row' => 15, 'to_row' => 20, 'seats_per_row' => 20],
        ]);

        return $this->qaCreateEvent(
            $organizationId,
            'Театр СурГУ — спектакль',
            'teatr-surgu-' . Str::lower(Str::random(5)),
            now()->addDays(11)->setTime(19, 0),
            $venueId,
            $hallId,
            $schemaVersionId,
        );
    }

    /**
     * Филармония: 600 мест (20 рядов × 30 мест), 5 ценовых зон, 2 сеанса.
     *
     * @return array<string, mixed>
     */
    protected function seedFilarmoniyaEvent(int $organizationId): array
    {
        $this->actingAsStaff($organizationId);

        [$venueId, $hallId] = $this->qaCreateVenue('Филармония', 'Сургут');
        $schemaVersionId = $this->qaCreatePublishedSchema($organizationId, $venueId, $hallId, [
            ['name' => 'Зона I', 'code' => 'zone-1', 'price' => 2_500_000, 'from_row' => 1, 'to_row' => 4, 'seats_per_row' => 30],
            ['name' => 'Зона II', 'code' => 'zone-2', 'price' => 2_000_000, 'from_row' => 5, 'to_row' => 8, 'seats_per_row' => 30],
            ['name' => 'Зона III', 'code' => 'zone-3', 'price' => 1_500_000, 'from_row' => 9, 'to_row' => 12, 'seats_per_row' => 30],
            ['name' => 'Зона IV', 'code' => 'zone-4', 'price' => 1_000_000, 'from_row' => 13, 'to_row' => 16, 'seats_per_row' => 30],
            ['name' => 'Зона V', 'code' => 'zone-5', 'price' => 500_000, 'from_row' => 17, 'to_row' => 20, 'seats_per_row' => 30],
        ]);

        $fixture = $this->qaCreateEvent(
            $organizationId,
            'Филармония — симфонический концерт',
            'filarmoniya-' . Str::lower(Str::random(5)),
            now()->addDays(12)->setTime(19, 0),
            $venueId,
            $hallId,
            $schemaVersionId,
        );

        // Второй сеанс — тот же зал и та же версия схемы: геометрия должна
        // переиспользоваться, а инвентарь — быть отдельным.
        $second = $this->postJson('/api/v1/sessions', [
            'event_id' => $fixture['event_id'],
            'venue_id' => $venueId,
            'hall_id' => $hallId,
            'schema_version_id' => $schemaVersionId,
            'starts_at' => now()->addDays(13)->setTime(19, 0)->toDateTimeString(),
            'sales_start_at' => now()->subDay()->toDateTimeString(),
            'sales_end_at' => now()->addDays(30)->toDateTimeString(),
        ]);
        self::assertSame(201, $second->status(), 'Не удалось создать второй сеанс Филармонии: ' . $second->getContent());
        $secondSessionId = (int) $second->json('data.id');

        DB::table('sessions')->where('id', $secondSessionId)->update([
            'status' => 'on_sale',
            'sales_start_at' => now()->subDay()->toDateTimeString(),
            'sales_end_at' => now()->addDays(30)->toDateTimeString(),
        ]);

        $secondRow = DB::table('sessions')->where('id', $secondSessionId)->first();
        self::assertNotNull($secondRow, 'Второй сеанс Филармонии не найден');
        $fixture['session_ids'][] = $secondSessionId;
        $fixture['sessions'][] = [
            'id' => $secondSessionId,
            'public_id' => (string) $secondRow->public_id,
            'starts_at' => (string) $secondRow->starts_at,
        ];

        return $fixture;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function qaCreateVenue(string $name, string $city): array
    {
        $created = $this->postJson('/api/v1/venues', [
            'name' => $name,
            'city' => $city,
        ]);
        self::assertSame(201, $created->status(), 'Не удалось создать площадку: ' . $created->getContent());

        $venueId = (int) $created->json('data.id');
        $hallPublicId = (string) $created->json('hall.public_id');
        $hallId = (int) DB::table('halls')->where('public_id', $hallPublicId)->value('id');
        self::assertGreaterThan(0, $hallId, 'Площадка создана без зала');

        return [$venueId, $hallId];
    }

    /**
     * Сохраняет опубликованную версию схемы в rows-формате.
     *
     * @param  array<int, array<string, mixed>>  $zones
     */
    private function qaCreatePublishedSchema(int $organizationId, int $venueId, int $hallId, array $zones): int
    {
        $sectors = [];
        $y = 0;

        foreach ($zones as $zone) {
            if (isset($zone['standing_capacity'])) {
                $sectors[] = [
                    'name' => (string) $zone['name'],
                    'code' => (string) $zone['code'],
                    'type' => 'standing',
                    'standing_capacity' => (int) $zone['standing_capacity'],
                    'x' => 0,
                    'y' => $y,
                    'rows' => [[
                        'number' => '1',
                        'label' => (string) $zone['name'],
                        'price_amount' => (int) $zone['price'],
                        'seats' => [],
                    ]],
                ];
                $y += 100;
                continue;
            }

            $rows = [];
            for ($row = (int) $zone['from_row']; $row <= (int) $zone['to_row']; $row++) {
                $seats = [];
                for ($seat = 1; $seat <= (int) $zone['seats_per_row']; $seat++) {
                    $seats[] = [
                        'number' => (string) $seat,
                        'x' => ($seat - 1) * 24,
                        'y' => $row * 24,
                        'type' => 'standard',
                    ];
                }
                $rows[] = [
                    'number' => (string) $row,
                    'label' => 'Ряд ' . $row,
                    'price_amount' => (int) $zone['price'],
                    'seats' => $seats,
                ];
            }

            $sectors[] = [
                'name' => (string) $zone['name'],
                'code' => (string) $zone['code'],
                'type' => 'seated',
                'x' => 0,
                'y' => $y,
                'width' => 900,
                'height' => max(40, count($rows) * 24),
                'rows' => $rows,
            ];
            $y += max(40, count($rows) * 24) + 40;
        }

        $now = now()->toDateTimeString();
        $nextVersion = ((int) DB::table('hall_schema_versions')->where('hall_id', $hallId)->max('version')) + 1;

        return (int) DB::table('hall_schema_versions')->insertGetId([
            'public_id' => (string) Str::ulid()->toBase32(),
            'organization_id' => $organizationId,
            'hall_id' => $hallId,
            'venue_id' => $venueId,
            'version' => $nextVersion,
            'revision' => 1,
            'status' => 'published',
            'width' => 1200,
            'height' => $y,
            'schema_json' => json_encode([
                'version' => '1.0',
                'canvas' => ['width' => 1200, 'height' => max(600, $y)],
                'sectors' => $sectors,
                'staticObjects' => [],
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'published_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function qaCreateEvent(
        int $organizationId,
        string $title,
        string $slug,
        \DateTimeInterface $startsAt,
        int $venueId,
        int $hallId,
        int $schemaVersionId,
    ): array {
        $created = $this->postJson('/api/v1/events', [
            'title' => $title,
            'slug' => $slug,
            'starts_at' => $startsAt->format('Y-m-d H:i:s'),
            'venue_id' => $venueId,
            'schema_version_id' => $schemaVersionId,
        ]);
        self::assertSame(201, $created->status(), 'Не удалось создать мероприятие: ' . $created->getContent());
        $eventId = (int) $created->json('data.id');
        $eventPublicId = (string) $created->json('data.public_id');

        $session = DB::table('sessions')->where('event_id', $eventId)->orderBy('id')->first();
        self::assertNotNull($session, 'Мероприятие создано без основного сеанса');
        $sessionId = (int) $session->id;

        $this->postJson("/api/v1/events/{$eventId}/publish")->assertOk();

        $launch = $this->postJson("/api/v1/events/{$eventId}/sales/launch", [
            'scheduled_at' => now()->subDay()->toDateTimeString(),
        ]);
        self::assertSame(200, $launch->status(), 'Не удалось запустить продажи: ' . $launch->getContent());

        DB::table('sessions')->where('id', $sessionId)->update([
            'status' => 'on_sale',
            'sales_start_at' => now()->subDay()->toDateTimeString(),
            'sales_end_at' => now()->addDays(30)->toDateTimeString(),
        ]);

        $sessionRow = DB::table('sessions')->where('id', $sessionId)->first();

        return [
            'organization_id' => $organizationId,
            'event_id' => $eventId,
            'event_public_id' => $eventPublicId,
            'venue_id' => $venueId,
            'hall_id' => $hallId,
            'schema_version_id' => $schemaVersionId,
            'session_id' => $sessionId,
            'session_ids' => [$sessionId],
            'sessions' => [[
                'id' => $sessionId,
                'public_id' => (string) $sessionRow->public_id,
                'starts_at' => (string) $sessionRow->starts_at,
            ]],
        ];
    }
}
