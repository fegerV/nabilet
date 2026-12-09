<?php

declare(strict_types=1);

namespace Tests\Feature\Backups;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Nabilet\Modules\Core\Users\Models\User;
use Nabilet\Tests\Support\StaffAuth;
use Tests\TestCase;

/**
 * Управление аварийным интерфейсом восстановления
 * (`GET/POST /admin/backups/emergency`).
 *
 * Проверяет включение/выключение по маркеру `storage/framework/backups/
 * emergency.enable` и защиту маршрута (только admin).
 */
final class EmergencyModeTest extends TestCase
{
    use RefreshDatabase;
    use StaffAuth;

    protected function tearDown(): void
    {
        @unlink(storage_path('framework/backups/emergency.enable'));
        parent::tearDown();
    }

    private function organization(): int
    {
        return (int) DB::table('organizations')->insertGetId([
            'public_id' => (string) Str::ulid()->toBase32(),
            'name' => 'Org',
            'slug' => 'org-' . Str::random(6),
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_anonymous_is_rejected(): void
    {
        $this->getJson('/api/v1/admin/backups/emergency')->assertStatus(401);
        $this->postJson('/api/v1/admin/backups/emergency', ['enabled' => true])->assertStatus(401);
    }

    public function test_non_admin_is_rejected(): void
    {
        $userId = (int) DB::table('users')->insertGetId([
            'public_id' => (string) Str::ulid()->toBase32(),
            'status' => 'active', 'locale' => 'ru', 'timezone' => 'UTC',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs(User::query()->findOrFail($userId), 'api')
            ->postJson('/api/v1/admin/backups/emergency', ['enabled' => true])
            ->assertStatus(403);
    }

    public function test_admin_can_enable_and_disable_emergency_mode(): void
    {
        $this->actingAsStaff($this->organization());

        $marker = storage_path('framework/backups/emergency.enable');

        // Изначально выключен.
        $this->getJson('/api/v1/admin/backups/emergency')
            ->assertOk()->assertJsonPath('data.enabled', false);

        // Включить.
        $this->postJson('/api/v1/admin/backups/emergency', ['enabled' => true])
            ->assertOk()->assertJsonPath('data.enabled', true);
        $this->assertFileExists($marker);

        // Статус отражает включение.
        $this->getJson('/api/v1/admin/backups/emergency')
            ->assertOk()->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.url', '/emergency-restore.php');

        // Выключить.
        $this->postJson('/api/v1/admin/backups/emergency', ['enabled' => false])
            ->assertOk()->assertJsonPath('data.enabled', false);
        $this->assertFileDoesNotExist($marker);
    }
}
