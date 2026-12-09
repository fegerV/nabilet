<?php

declare(strict_types=1);

namespace Tests\Feature\Backups;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Nabilet\Modules\Backups\Jobs\RunBackupJob;
use Nabilet\Modules\Core\Users\Models\User;
use Nabilet\Tests\Support\StaffAuth;
use Tests\TestCase;

/**
 * Локальное создание резервной копии без Яндекс.Диска
 * (`POST /admin/backups/run` c `location=local`).
 *
 * Проверяет, что локальная копия запускается без подключённого Диска и что
 * задача уходит в очередь с флагом `local`; сам тяжёлый дамп исполняется в
 * очереди и здесь не выполняется.
 */
final class LocalBackupApiTest extends TestCase
{
    use RefreshDatabase;
    use StaffAuth;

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

    public function test_local_backup_does_not_require_disk(): void
    {
        $this->actingAsStaff($this->organization());
        Queue::fake();

        // Диск НЕ подключён.
        $this->assertFalse(app(\Nabilet\Modules\Backups\Services\YandexDiskSettings::class)->isConnected());

        $response = $this->postJson('/api/v1/admin/backups/run', [
            'mode' => 'full',
            'location' => 'local',
        ]);

        $response->assertStatus(202)->assertJsonPath('data.location', 'local');

        Queue::assertPushed(RunBackupJob::class, static fn (RunBackupJob $job): bool => $job->mode === 'full' && $job->local === true);
    }

    public function test_disk_backup_without_connection_is_rejected(): void
    {
        $this->actingAsStaff($this->organization());
        Queue::fake();

        $this->postJson('/api/v1/admin/backups/run', [
            'mode' => 'full',
        ])->assertStatus(422);

        Queue::assertNothingPushed();
    }

    public function test_local_backup_requires_admin(): void
    {
        $userId = (int) DB::table('users')->insertGetId([
            'public_id' => (string) Str::ulid()->toBase32(),
            'status' => 'active', 'locale' => 'ru', 'timezone' => 'UTC',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs(User::query()->findOrFail($userId), 'api')
            ->postJson('/api/v1/admin/backups/run', ['mode' => 'full', 'location' => 'local'])
            ->assertStatus(403);
    }
}
