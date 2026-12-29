<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Nabilet\Core\Errors\ValidationError;
use Nabilet\Core\Tenancy\OrganizationContext;
use Nabilet\Modules\Venues\Halls\Domain\HallGeometryValidator;
use Nabilet\Modules\Venues\Halls\Services\HallService;
use Nabilet\Modules\Venues\Models\Hall;
use Tests\TestCase;

/**
 * Универсальный геометрический валидатор схемы зала.
 *
 * Проверяет реальные габариты объектов: место — квадрат 16×16 px, объект —
 * x/y + width/height (с учётом поворота). Ошибки блокируют сохранение,
 * узкий проход — только предупреждение.
 */
final class HallGeometryValidatorTest extends TestCase
{
    use DatabaseTransactions;

    private Hall $hall;

    private HallService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $now = now();
        $organizationId = (int) DB::table('organizations')->insertGetId([
            'public_id' => (string) Str::ulid()->toBase32(),
            'name' => 'Geometry ' . Str::random(10),
            'slug' => 'geometry-' . Str::lower(Str::random(12)),
            'status' => 'active',
            'settings_json' => json_encode([]),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $venueId = (int) DB::table('venues')->insertGetId([
            'public_id' => (string) Str::ulid()->toBase32(),
            'organization_id' => $organizationId,
            'name' => 'Geometry venue',
            'slug' => 'geometry-' . Str::lower(Str::random(12)),
            'status' => 'active',
            'hall_name' => 'Geometry hall',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->hall = $this->scoped(fn () => Hall::query()->findOrFail($venueId));
        $this->service = app(HallService::class);
    }

    public function test_seat_on_dancefloor_is_rejected_before_save(): void
    {
        $payload = $this->schemaWithDancefloor([
            ['id' => 's-1', 'row' => 1, 'number' => 1, 'x' => 310, 'y' => 250],
        ]);

        try {
            $this->scoped(fn () => $this->service->createSchemaDraft($this->hall, $payload, 1));
            self::fail('Место на танцполе должно быть отклонено до сохранения.');
        } catch (ValidationError $e) {
            self::assertArrayHasKey('sectors.0.seats.0.position', $e->errors);
            self::assertStringContainsString('танцпол', $e->errors['sectors.0.seats.0.position'][0]);
        }
    }

    public function test_seat_bbox_overlap_is_detected_when_the_center_is_outside(): void
    {
        // Танцпол: x 300..600. Место: x 290..306 — центр (298) левее танцпола,
        // но правый край места заходит на него на 6 px.
        $result = (new HallGeometryValidator())->validate($this->schemaWithDancefloor([
            ['id' => 's-1', 'row' => 1, 'number' => 1, 'x' => 290, 'y' => 250],
        ]));

        self::assertArrayHasKey('sectors.0.seats.0.position', $result['errors']);
    }

    public function test_static_object_outside_canvas_is_rejected(): void
    {
        $payload = [
            'version' => '1.0',
            'canvas' => ['width' => 900, 'height' => 600],
            'sectors' => [[
                'name' => 'Партер',
                'priceMinor' => 100000,
                'seats' => [['id' => 's-1', 'row' => 1, 'number' => 1, 'x' => 20, 'y' => 20]],
            ]],
            'staticObjects' => [
                ['id' => 'stage-1', 'kind' => 'stage', 'x' => 850, 'y' => 10, 'width' => 100, 'height' => 50],
            ],
        ];

        try {
            $this->scoped(fn () => $this->service->createSchemaDraft($this->hall, $payload, 1));
            self::fail('Объект за границей холста должен быть отклонён.');
        } catch (ValidationError $e) {
            self::assertArrayHasKey('staticObjects.0.bounds', $e->errors);
        }
    }

    public function test_seat_outside_canvas_is_rejected(): void
    {
        $payload = [
            'version' => '1.0',
            'canvas' => ['width' => 900, 'height' => 600],
            'sectors' => [[
                'name' => 'Партер',
                'priceMinor' => 100000,
                'seats' => [['id' => 's-1', 'row' => 1, 'number' => 1, 'x' => 890, 'y' => 20]],
            ]],
        ];

        try {
            $this->scoped(fn () => $this->service->createSchemaDraft($this->hall, $payload, 1));
            self::fail('Место за границей холста должно быть отклонено.');
        } catch (ValidationError $e) {
            self::assertArrayHasKey('sectors.0.seats.0.position', $e->errors);
        }
    }

    public function test_narrow_passage_is_reported_as_a_warning_not_an_error(): void
    {
        // Танцпол начинается с x=300; место заканчивается на 296 → зазор 4 px.
        $payload = $this->schemaWithDancefloor([
            ['id' => 's-1', 'row' => 1, 'number' => 1, 'x' => 280, 'y' => 250],
        ]);

        $result = (new HallGeometryValidator())->validate($payload, 24.0);

        self::assertSame([], $result['errors']);
        self::assertArrayHasKey('sectors.0.seats.0.position', $result['warnings']);

        // Предупреждение не блокирует сохранение черновика.
        $draft = $this->scoped(fn () => $this->service->createSchemaDraft($this->hall, $payload, 1));
        self::assertNotNull($draft);

        // MCP-валидатор возвращает предупреждения отдельно от ошибок.
        $agent = $this->service->validateForAgent($payload);
        self::assertTrue($agent['valid']);
        self::assertArrayHasKey('sectors.0.seats.0.position', $agent['warnings']);
    }

    public function test_dancefloor_overlapping_stage_is_rejected(): void
    {
        $payload = $this->schemaWithDancefloor([]);
        $payload['staticObjects'][] = [
            'id' => 'stage-1', 'kind' => 'stage', 'x' => 500, 'y' => 250, 'width' => 250, 'height' => 60,
        ];

        $result = (new HallGeometryValidator())->validate($payload);

        self::assertArrayHasKey('staticObjects.1.overlap', $result['errors']);
    }

    public function test_babylon_seeded_schema_is_centered_and_has_no_overlaps(): void
    {
        $schema = json_decode(
            (string) file_get_contents(base_path('database/seeders/data/vavilon-hall-schema.json')),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        $result = (new HallGeometryValidator())->validate($schema, 24.0);
        self::assertSame([], $result['errors'], 'Схема «Вавилона» не должна иметь геометрических ошибок.');
        self::assertSame([], $result['warnings'], 'Схема «Вавилона» не должна иметь узких проходов.');

        $canvasCenter = $schema['canvas']['width'] / 2;
        $dancefloors = array_values(array_filter(
            $schema['staticObjects'],
            static fn (array $o): bool => ($o['kind'] ?? '') === 'standing',
        ));
        self::assertCount(1, $dancefloors);
        $dance = $dancefloors[0];
        self::assertEqualsWithDelta(
            $canvasCenter,
            $dance['x'] + $dance['width'] / 2,
            0.5,
            'Танцпол должен стоять по центральной оси зала.',
        );
    }

    /**
     * @param  list<array{id: string, row: int, number: int, x: int, y: int}>  $seats
     * @return array<string, mixed>
     */
    private function schemaWithDancefloor(array $seats): array
    {
        return [
            'version' => '1.0',
            'canvas' => ['width' => 900, 'height' => 600],
            'sectors' => [[
                'id' => 'sec-1',
                'name' => 'Партер',
                'x' => 0,
                'y' => 0,
                'priceMinor' => 100000,
                'type' => 'seated',
                'shape' => 'grid',
                'seats' => $seats,
            ]],
            'staticObjects' => [[
                'id' => 'dance-1',
                'kind' => 'standing',
                'text' => 'Танцпол',
                'x' => 300,
                'y' => 200,
                'width' => 300,
                'height' => 200,
                'capacity' => 100,
                'priceMinor' => 50000,
                'confirmed_by_organizer' => true,
            ]],
        ];
    }

    private function scoped(callable $callback): mixed
    {
        return app(OrganizationContext::class)->withoutScope($callback);
    }
}
