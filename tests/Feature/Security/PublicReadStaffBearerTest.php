<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Nabilet\Modules\Auth\Services\SessionIssuer;
use Nabilet\Modules\Core\Users\Models\User;
use Nabilet\Tests\Support\SellableSeatFixtures;
use Tests\TestCase;

/**
 * Сотрудник с Bearer-токеном на публичных GET-маршрутах.
 *
 * Эти маршруты не закрыты `auth:api`, поэтому `$request->user()` смотрит
 * в guard по умолчанию (`web`) и возвращает null даже при валидном
 * Bearer-токене. Из-за этого администратор на публичных маршрутах читался
 * как гость: не видел черновики, а в списке площадок получал каталог без
 * фильтра по своей организации. Теперь проверки идут через `auth('api')`.
 *
 * Тесты используют настоящий токен из `SessionIssuer`, а не `actingAs`:
 * только заголовок `Authorization: Bearer …` воспроизводит продовый путь.
 */
final class PublicReadStaffBearerTest extends TestCase
{
    use RefreshDatabase;
    use SellableSeatFixtures;

    private int $orgA;
    private int $orgB;

    private User $adminA;
    private User $adminB;

    private int $eventAId;
    private int $eventBId;
    private string $eventASlug;
    private string $eventBSlug;

    private int $sessionAId;
    private int $sessionBId;
    private int $inventoryAId;

    private string $venueAPublicId;
    private string $venueBPublicId;
    private int $draftVersionAId;
    private int $draftVersionBId;
    private int $publishedVersionBId;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->orgA, $this->eventAId, $this->sessionAId, $this->inventoryAId] = $this->seedSellableSeat(5, 5_000_000, 'Черновик A');
        [$this->orgB, $this->eventBId, $this->sessionBId] = $this->seedSellableSeat(5, 5_000_000, 'Черновик B');

        $this->adminA = $this->seedAdmin($this->orgA);
        $this->adminB = $this->seedAdmin($this->orgB);

        $this->eventASlug = (string) DB::table('events')->where('id', $this->eventAId)->value('slug');
        $this->eventBSlug = (string) DB::table('events')->where('id', $this->eventBId)->value('slug');

        // Оба мероприятия — черновики: гость их не видит, сотрудник своей
        // организации должен видеть.
        $now = now()->toDateTimeString();
        DB::table('events')->whereIn('id', [$this->eventAId, $this->eventBId])->update([
            'status' => 'draft',
            'published_at' => null,
            'updated_at' => $now,
        ]);
        DB::table('sessions')->whereIn('id', [$this->sessionAId, $this->sessionBId])->update([
            'status' => 'scheduled',
            'updated_at' => $now,
        ]);

        $this->venueAPublicId = (string) DB::table('venues')->where('organization_id', $this->orgA)->value('public_id');
        $this->venueBPublicId = (string) DB::table('venues')->where('organization_id', $this->orgB)->value('public_id');

        $venueAId = (int) DB::table('venues')->where('public_id', $this->venueAPublicId)->value('id');
        $venueBId = (int) DB::table('venues')->where('public_id', $this->venueBPublicId)->value('id');

        $this->publishedVersionBId = (int) DB::table('hall_schema_versions')
            ->where('venue_id', $venueBId)
            ->where('status', 'published')
            ->value('id');
        $this->draftVersionAId = $this->seedDraftSchema($this->orgA, $venueAId);
        $this->draftVersionBId = $this->seedDraftSchema($this->orgB, $venueBId);
    }

    public function test_bearer_staff_sees_own_draft_sessions_and_guest_does_not(): void
    {
        $list = $this->getJson('/api/v1/sessions', $this->bearer($this->adminA))->assertOk();
        $ids = collect($list->json('data.data'))->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $this->assertContains($this->sessionAId, $ids);
        $this->assertNotContains($this->sessionBId, $ids, 'сотрудник A видит сеанс организации B');

        // Карточка чернового сеанса своей организации открывается по Bearer.
        $this->getJson("/api/v1/sessions/{$this->sessionAId}", $this->bearer($this->adminA))->assertOk();

        // Чужой сеанс для сотрудника и черновой для гостя неотличимы от несуществующего.
        $this->getJson("/api/v1/sessions/{$this->sessionAId}", $this->bearer($this->adminB))->assertNotFound();
        $this->getJson("/api/v1/sessions/{$this->sessionAId}")->assertNotFound();

        $guestList = $this->getJson('/api/v1/sessions')->assertOk();
        $guestIds = collect($guestList->json('data.data'))->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $this->assertNotContains($this->sessionAId, $guestIds);
        $this->assertNotContains($this->sessionBId, $guestIds);
    }

    public function test_bearer_staff_reads_inventory_of_own_draft_session_only(): void
    {
        $headers = $this->bearer($this->adminA);

        $list = $this->getJson("/api/v1/inventory?session_id={$this->sessionAId}", $headers)
            ->assertOk()
            ->assertJsonPath('meta.total', 1);
        $this->assertSame($this->inventoryAId, (int) $list->json('data.data.0.id'));

        $this->getJson("/api/v1/inventory/{$this->inventoryAId}", $headers)->assertOk();
        $this->getJson("/api/v1/inventory/sessions/{$this->sessionAId}/availability", $headers)->assertOk();

        // Гость черновик не видит; сотрудник B — чужой инвентарь.
        $this->getJson("/api/v1/inventory?session_id={$this->sessionAId}")->assertNotFound();
        $this->getJson("/api/v1/inventory/{$this->inventoryAId}")->assertNotFound();
        $this->getJson("/api/v1/inventory?session_id={$this->sessionAId}", $this->bearer($this->adminB))->assertNotFound();
        $this->getJson("/api/v1/inventory/{$this->inventoryAId}", $this->bearer($this->adminB))->assertNotFound();
    }

    public function test_bearer_staff_sees_own_draft_events_in_list_and_detail(): void
    {
        $headers = $this->bearer($this->adminA);

        $list = $this->getJson('/api/v1/events?status=draft', $headers)->assertOk();
        $ids = collect($list->json('data'))->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $this->assertContains($this->eventAId, $ids);
        $this->assertNotContains($this->eventBId, $ids, 'сотрудник A видит черновик организации B');

        $this->getJson("/api/v1/events/{$this->eventAId}", $headers)->assertOk();
        $this->getJson("/api/v1/events/by-slug/{$this->eventASlug}", $headers)->assertOk();

        // Чужой черновик не виден сотруднику A даже с Bearer-токеном.
        $this->getJson("/api/v1/events/{$this->eventBId}", $headers)->assertNotFound();
        $this->getJson("/api/v1/events/by-slug/{$this->eventBSlug}", $headers)->assertNotFound();

        // Гость не видит черновик ни в списке, ни в карточке, ни по slug.
        $guestList = $this->getJson('/api/v1/events?status=draft')->assertOk();
        $guestIds = collect($guestList->json('data'))->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $this->assertNotContains($this->eventAId, $guestIds);
        $this->assertNotContains($this->eventBId, $guestIds);
        $this->getJson("/api/v1/events/{$this->eventAId}")->assertNotFound();
        $this->getJson("/api/v1/events/by-slug/{$this->eventASlug}")->assertNotFound();
    }

    public function test_bearer_staff_venue_list_is_scoped_to_own_organization(): void
    {
        $list = $this->getJson('/api/v1/venues?per_page=100', $this->bearer($this->adminA))->assertOk();
        $names = collect($list->json('data.data'))->pluck('name')->all();

        $this->assertStringContainsString('Театр', implode(',', $names));
        $this->assertCount(1, $names, 'сотрудник A должен видеть только площадки своей организации');

        $ownedPublicId = (string) DB::table('venues')->where('organization_id', $this->orgA)->value('public_id');
        $this->assertSame($ownedPublicId, (string) $list->json('data.data.0.public_id'));
    }

    public function test_bearer_staff_sees_own_venue_schema_draft_and_guest_does_not(): void
    {
        $ownHeaders = $this->bearer($this->adminA);

        $versions = $this->getJson("/api/v1/venues/{$this->venueAPublicId}/schema-versions", $ownHeaders)->assertOk();
        $ids = collect($versions->json('data'))->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $this->assertContains($this->draftVersionAId, $ids, 'сотрудник A не видит черновик схемы своей площадки');

        $this->getJson("/api/v1/venues/{$this->venueAPublicId}/schema-versions/{$this->draftVersionAId}", $ownHeaders)
            ->assertOk();

        // Гость и сотрудник чужой организации видят только опубликованные версии.
        $guestVersions = $this->getJson("/api/v1/venues/{$this->venueAPublicId}/schema-versions")->assertOk();
        $guestIds = collect($guestVersions->json('data'))->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $this->assertNotContains($this->draftVersionAId, $guestIds);

        $foreignVersions = $this->getJson("/api/v1/venues/{$this->venueBPublicId}/schema-versions", $ownHeaders)->assertOk();
        $foreignIds = collect($foreignVersions->json('data'))->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $this->assertNotContains($this->draftVersionBId, $foreignIds);
        $this->assertContains($this->publishedVersionBId, $foreignIds);

        $this->getJson("/api/v1/venues/{$this->venueAPublicId}/schema-versions/{$this->draftVersionAId}")
            ->assertNotFound();
        $this->getJson("/api/v1/venues/{$this->venueBPublicId}/schema-versions/{$this->draftVersionBId}", $ownHeaders)
            ->assertNotFound();
    }

    /** @return array<string, string> */
    private function bearer(User $user): array
    {
        $token = app(SessionIssuer::class)->issue($user->id);

        return ['Authorization' => 'Bearer ' . $token];
    }

    private function seedAdmin(int $organizationId): User
    {
        $now = now()->toDateTimeString();

        $userId = (int) DB::table('users')->insertGetId([
            'public_id' => (string) Str::ulid()->toBase32(),
            'email' => 'staff-' . Str::random(8) . '@example.test',
            'password' => bcrypt('Kv7#mRta2!Qz'),
            'status' => 'active',
            'locale' => 'ru',
            'timezone' => 'UTC',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $roleId = (int) (DB::table('roles')->where('slug', 'admin')->value('id')
            ?? DB::table('roles')->insertGetId(['name' => 'Администратор', 'slug' => 'admin']));

        DB::table('user_roles')->insert([
            'user_id' => $userId,
            'organization_id' => $organizationId,
            'role_id' => $roleId,
            'created_at' => $now,
        ]);
        DB::table('user_organization')->insert([
            'user_id' => $userId,
            'organization_id' => $organizationId,
            'role_id' => $roleId,
            'created_at' => $now,
        ]);

        return User::query()->findOrFail($userId);
    }

    private function seedDraftSchema(int $organizationId, int $venueId): int
    {
        $now = now()->toDateTimeString();

        return (int) DB::table('hall_schema_versions')->insertGetId([
            'public_id' => (string) Str::ulid()->toBase32(),
            'organization_id' => $organizationId,
            'hall_id' => $venueId,
            'venue_id' => $venueId,
            'version' => ((int) DB::table('hall_schema_versions')->where('hall_id', $venueId)->max('version')) + 1,
            'revision' => 1,
            'status' => 'draft',
            'published_at' => null,
            'schema_json' => json_encode(['sectors' => [], 'staticObjects' => []]),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
