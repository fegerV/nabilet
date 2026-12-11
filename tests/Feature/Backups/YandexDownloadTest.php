<?php

declare(strict_types=1);

namespace Tests\Feature\Backups;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Nabilet\Modules\Backups\Services\YandexDiskBackupService;
use Nabilet\Modules\Backups\Services\YandexDiskSettings;
use Nabilet\Modules\Core\Users\Models\User;
use Nabilet\Tests\Support\StaffAuth;
use Tests\TestCase;

/**
 * Скачивание копии с Яндекс.Диска (`POST /admin/backups/yandex/download`).
 *
 * Реальная сеть не используется: подменяется сервис Диска заглушкой.
 * Подключение Диска имитируется записью токена через реальный
 * `YandexDiskSettings::saveToken()` (шифруется APP_KEY, «отдаётся» признаком
 * подключения). Проверяются маршрутизация, авторизация и передача пути.
 */
final class YandexDownloadTest extends TestCase
{
    use RefreshDatabase;
    use StaffAuth;

    protected function setUp(): void
    {
        parent::setUp();

        app(YandexDiskSettings::class)->saveToken('dummy-disk-token');

        $this->app->instance(YandexDiskBackupService::class, new class extends YandexDiskBackupService {
            public function __construct()
            {
                // Не читаем config/сеть: токен здесь не требуется.
            }

            public function downloadFromYandexDisk(string $remotePath): array
            {
                $dir = storage_path('app/backups');
                if (! is_dir($dir)) {
                    mkdir($dir, 0755, true);
                }
                file_put_contents($dir . '/from-disk.zip', 'remote-bytes');

                return [
                    'local' => $dir . '/from-disk.zip',
                    'name' => basename($remotePath),
                    'size' => 12,
                    'sha256' => hash('sha256', 'remote-bytes'),
                ];
            }
        });
    }

    protected function tearDown(): void
    {
        @unlink(storage_path('app/backups/from-disk.zip'));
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
        $this->postJson('/api/v1/admin/backups/yandex/download', ['path' => '/backups/full_x.zip'])
            ->assertStatus(401);
    }

    public function test_admin_can_download_a_remote_backup(): void
    {
        $this->actingAsStaff($this->organization());

        $response = $this->postJson('/api/v1/admin/backups/yandex/download', [
            'path' => '/backups/full_test.zip',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.name', 'full_test.zip')
            ->assertJsonPath('data.size', 12)
            ->assertJsonPath('data.queued', false);
        $this->assertFileExists(storage_path('app/backups/from-disk.zip'));
    }

    public function test_path_is_required(): void
    {
        $this->actingAsStaff($this->organization());

        $this->postJson('/api/v1/admin/backups/yandex/download', [])->assertStatus(422);
    }
}
