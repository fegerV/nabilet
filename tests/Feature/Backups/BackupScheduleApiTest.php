<?php

declare(strict_types=1);

namespace Tests\Feature\Backups;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Nabilet\Modules\Backups\Services\BackupScheduleSettings;
use Nabilet\Modules\Core\Users\Models\User;
use Tests\TestCase;

/**
 * Расписание резервного копирования из админки.
 *
 * Планировщик читает `storage/app/backups/schedule.json` при каждом запуске
 * cron, поэтому сохранение настроек обязано быть атомарным, проходить белый
 * список значений и не давать включить Яндекс.Диск без подключённого токена.
 */
class BackupScheduleApiTest extends TestCase
{
    use RefreshDatabase;

    private int $organizationId;

    protected function setUp(): void
    {
        parent::setUp();
        @unlink(BackupScheduleSettings::path());
        $this->organizationId = $this->seedOrganization();
        $this->actingAsAdmin();
    }

    protected function tearDown(): void
    {
        @unlink(BackupScheduleSettings::path());
        parent::tearDown();
    }

    public function test_defaults_are_sane_without_a_saved_file(): void
    {
        $response = $this->getJson('/api/v1/admin/backups/schedule')->assertOk();

        $data = $response->json('data');
        $this->assertSame(true, $data['enabled']);
        $this->assertSame('daily', $data['frequency']);
        $this->assertSame('full', $data['mode']);
        $this->assertSame('local', $data['location']);
        $this->assertSame('03:00', $data['time']);
        $this->assertIsArray($data['frequency_labels']);
        $this->assertSame(false, $data['token_configured']);
    }

    public function test_valid_schedule_is_persisted_and_returned(): void
    {
        $payload = $this->validPayload([
            'frequency' => 'weekly',
            'weekday' => 5,
            'time' => '04:30',
            'mode' => 'db',
            'location' => 'local',
            'keep' => 14,
            'verify' => true,
            'notify_email' => 'ops@example.com',
        ]);

        $response = $this->putJson('/api/v1/admin/backups/schedule', $payload)->assertOk();

        $this->assertSame('weekly', $response->json('data.frequency'));
        $this->assertSame(5, $response->json('data.weekday'));
        $this->assertSame(14, $response->json('data.keep'));
        $this->assertSame(true, $response->json('data.verify'));
        $this->assertNotNull($response->json('data.updated_at'));

        // Планировщик увидит ровно то, что сохранено, а не дефолты.
        $loaded = BackupScheduleSettings::load();
        $this->assertSame('weekly', $loaded['frequency']);
        $this->assertSame(5, $loaded['weekday']);
        $this->assertSame('db', $loaded['mode']);
        $this->assertSame(14, $loaded['keep']);
        $this->assertSame('ops@example.com', $loaded['notify_email']);
    }

    public function test_unknown_frequency_and_mode_are_rejected(): void
    {
        $this->putJson('/api/v1/admin/backups/schedule', $this->validPayload(['frequency' => 'every_second']))
            ->assertStatus(422);
        $this->putJson('/api/v1/admin/backups/schedule', $this->validPayload(['mode' => 'everything']))
            ->assertStatus(422);

        // Ничего не записалось — планировщик остался на дефолтах.
        $this->assertFileDoesNotExist(BackupScheduleSettings::path());
    }

    public function test_weekday_must_be_between_one_and_seven(): void
    {
        $this->putJson('/api/v1/admin/backups/schedule', $this->validPayload(['weekday' => 9]))
            ->assertStatus(422);
    }

    public function test_notification_email_must_be_valid_when_present(): void
    {
        $this->putJson('/api/v1/admin/backups/schedule', $this->validPayload(['notify_email' => 'not-an-email']))
            ->assertStatus(422);
    }

    public function test_yandex_location_requires_a_connected_disk(): void
    {
        config(['services.yandex_disk.oauth_token' => '']);

        $this->putJson('/api/v1/admin/backups/schedule', $this->validPayload(['location' => 'yandex']))
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'YANDEX_NOT_CONNECTED');

        config(['services.yandex_disk.oauth_token' => 'token-abc']);

        $this->putJson('/api/v1/admin/backups/schedule', $this->validPayload(['location' => 'yandex']))
            ->assertOk()
            ->assertJsonPath('data.location', 'yandex');
    }

    public function test_corrupt_file_falls_back_to_defaults_instead_of_crashing(): void
    {
        $path = BackupScheduleSettings::path();
        @mkdir(dirname($path), 0755, true);
        file_put_contents($path, '{ this is not json');

        $loaded = BackupScheduleSettings::load();
        $this->assertSame('daily', $loaded['frequency']);
        $this->assertSame('full', $loaded['mode']);
    }

    public function test_utf8_bom_is_stripped_before_decode(): void
    {
        $path = BackupScheduleSettings::path();
        @mkdir(dirname($path), 0755, true);
        // PowerShell/блокнот пишут BOM при сохранении в UTF-8.
        file_put_contents($path, "\xEF\xBB\xBF" . json_encode($this->validPayload([
            'frequency' => 'weekly',
            'weekday' => 3,
            'keep' => 21,
        ]), JSON_UNESCAPED_UNICODE));

        $loaded = BackupScheduleSettings::load();
        $this->assertSame('weekly', $loaded['frequency']);
        $this->assertSame(3, $loaded['weekday']);
        $this->assertSame(21, $loaded['keep']);
    }

    /** @param array<string, mixed> $overrides */
    private function validPayload(array $overrides = []): array
    {
        return $overrides + [
            'enabled' => true,
            'frequency' => 'daily',
            'time' => '03:00',
            'weekday' => 1,
            'mode' => 'full',
            'location' => 'local',
            'keep' => 7,
            'encrypt' => true,
            'verify' => false,
            'notify_email' => '',
        ];
    }

    private function actingAsAdmin(): void
    {
        $now = now();
        $roleId = (int) (DB::table('roles')->where('slug', 'admin')->value('id')
            ?? DB::table('roles')->insertGetId(['name' => 'Администратор', 'slug' => 'admin']));
        $userId = (int) DB::table('users')->insertGetId([
            'public_id' => (string) Str::ulid()->toBase32(),
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('user_roles')->insert([
            'user_id' => $userId, 'organization_id' => $this->organizationId, 'role_id' => $roleId, 'created_at' => $now,
        ]);
        DB::table('user_organization')->insert([
            'user_id' => $userId, 'organization_id' => $this->organizationId, 'role_id' => $roleId, 'created_at' => $now,
        ]);
        $this->actingAs(User::query()->findOrFail($userId), 'api');
    }

    private function seedOrganization(): int
    {
        $now = now();

        return (int) DB::table('organizations')->insertGetId([
            'public_id' => (string) Str::ulid()->toBase32(),
            'name' => 'Тест',
            'slug' => 'org-'.Str::random(6),
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
