<?php

declare(strict_types=1);

namespace Tests\Feature\Backups;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Nabilet\Modules\Backups\Services\EmergencyAccess;
use Nabilet\Modules\Core\Users\Models\User;
use Nabilet\Tests\Support\StaffAuth;
use Tests\TestCase;

/**
 * Управление аварийным интерфейсом восстановления
 * (`GET/POST /admin/backups/emergency`).
 *
 * Проверяет включение/выключение, одноразовый ключ с TTL, отказ при неверном
 * ключе и автодеактивацию по истечении срока.
 */
final class EmergencyModeTest extends TestCase
{
    use RefreshDatabase;
    use StaffAuth;

    protected function tearDown(): void
    {
        $access = app(EmergencyAccess::class);
        @unlink($access->markerPath());
        @unlink($access->keyPath());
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

        $access = app(EmergencyAccess::class);
        $marker = $access->markerPath();
        $keyFile = $access->keyPath();

        // Изначально выключен.
        $this->getJson('/api/v1/admin/backups/emergency')
            ->assertOk()->assertJsonPath('data.enabled', false);

        // Включить: возвращается одноразовая ссылка с ключом и срок действия.
        $enable = $this->postJson('/api/v1/admin/backups/emergency', ['enabled' => true])
            ->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->json('data');

        $this->assertIsString($enable['url']);
        $this->assertStringContainsString('/emergency-restore.php?key=', $enable['url']);
        $this->assertGreaterThan(time(), (int) $enable['expires_at']);
        $this->assertFileExists($marker);
        $this->assertFileExists($keyFile);

        // Плейнтекст ключа на диск не пишется — только SHA-256.
        $saved = json_decode((string) file_get_contents($keyFile), true);
        $plainKey = substr((string) $enable['url'], strlen('/emergency-restore.php?key='));
        $this->assertIsArray($saved);
        $this->assertSame(hash('sha256', $plainKey), $saved['hash']);
        $this->assertStringNotContainsString($plainKey, (string) file_get_contents($keyFile));

        // Статус: включён, ключ не раскрывается.
        $status = $this->getJson('/api/v1/admin/backups/emergency')
            ->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.url', '/emergency-restore.php')
            ->json('data');
        $this->assertArrayNotHasKey('key', $status);

        // Выключить: удаляются и маркер, и ключ.
        $this->postJson('/api/v1/admin/backups/emergency', ['enabled' => false])
            ->assertOk()->assertJsonPath('data.enabled', false);
        $this->assertFileDoesNotExist($marker);
        $this->assertFileDoesNotExist($keyFile);
    }

    public function test_one_time_key_verification_and_mismatch(): void
    {
        $access = app(EmergencyAccess::class);
        $issued = $access->enable(600);

        $this->assertTrue($access->verify($issued['key']));
        $this->assertFalse($access->verify('wrong-key'));
        $this->assertFalse($access->verify(''));
    }

    public function test_expired_key_deactivates_the_mode_automatically(): void
    {
        $access = app(EmergencyAccess::class);
        $issued = $access->enable(600);

        // Искусственно состариваем ключ.
        $data = json_decode((string) file_get_contents($access->keyPath()), true);
        $data['expires_at'] = time() - 5;
        file_put_contents($access->keyPath(), json_encode($data));

        $this->assertFalse($access->expiresAt() !== null && $access->verify($issued['key']));
        $this->assertFalse($access->enabled());
        $this->assertFileDoesNotExist($access->markerPath());
        $this->assertFileDoesNotExist($access->keyPath());
    }
}
