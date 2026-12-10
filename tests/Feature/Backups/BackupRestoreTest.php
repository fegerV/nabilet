<?php

declare(strict_types=1);

namespace Tests\Feature\Backups;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Nabilet\Modules\Backups\Jobs\RestoreBackupJob;
use Nabilet\Modules\Backups\Services\BackupRestoreService;
use Nabilet\Modules\Core\Users\Models\User;
use Nabilet\Tests\Support\StaffAuth;
use Tests\TestCase;

/**
 * Восстановление из локальных бэкапов (`POST /admin/backups/{file}/restore`).
 *
 * Проверяет безопасность и валидацию ДО постановки в очередь: только admin,
 * подтверждающая фраза, пригодность копии по её типу, доступность режима для
 * типа архива. Сам тяжёлый накат выполняется в очереди (mysql/файлы) и здесь
 * не исполняется — проверяется только факт постановки задачи.
 */
final class BackupRestoreTest extends TestCase
{
    use RefreshDatabase;
    use StaffAuth;

    protected function tearDown(): void
    {
        foreach (glob(storage_path('app/backups/*')) ?: [] as $f) {
            @unlink($f);
        }
        parent::tearDown();
    }

    private function seedBackupFile(string $name, string $contents): void
    {
        $dir = storage_path('app/backups');
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        file_put_contents($dir . '/' . $name, $contents);
    }

    /** Валидный сырой дамп: >1024 байт и содержит CREATE TABLE. */
    private function validDump(): string
    {
        return str_repeat('-- dump header line' . "\n", 90)
            . "CREATE TABLE orders (\n  id INT NOT NULL,\n  total_minor INT\n);\n";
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

    public function test_anonymous_and_non_admin_are_rejected(): void
    {
        $this->seedBackupFile('db_test_2026-12-09.sql', $this->validDump());

        $this->postJson('/api/v1/admin/backups/db_test_2026-12-09.sql/restore', [
            'target' => 'database', 'confirm' => 'RESTORE',
        ])->assertStatus(401);

        $userId = (int) DB::table('users')->insertGetId([
            'public_id' => (string) Str::ulid()->toBase32(),
            'status' => 'active', 'locale' => 'ru', 'timezone' => 'UTC',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs(User::query()->findOrFail($userId), 'api')
            ->postJson('/api/v1/admin/backups/db_test_2026-12-09.sql/restore', [
                'target' => 'database', 'confirm' => 'RESTORE',
            ])->assertStatus(403);
    }

    public function test_restore_requires_the_confirmation_phrase(): void
    {
        $this->seedBackupFile('db_test_2026-12-09.sql', $this->validDump());
        $this->actingAsStaff($this->organization());
        Queue::fake();

        $this->postJson('/api/v1/admin/backups/db_test_2026-12-09.sql/restore', [
            'target' => 'database', 'confirm' => 'no',
        ])->assertStatus(422);

        Queue::assertNothingPushed();
    }

    public function test_restore_rejects_an_invalid_copy_before_queueing(): void
    {
        // Маленький файл без структуры — не пройдёт dumpLooksValid.
        $this->seedBackupFile('db_test_2026-12-09.sql', 'CREATE TABLE');
        $this->actingAsStaff($this->organization());
        Queue::fake();

        $this->postJson('/api/v1/admin/backups/db_test_2026-12-09.sql/restore', [
            'target' => 'database', 'confirm' => 'RESTORE',
        ])->assertStatus(422);

        Queue::assertNothingPushed();
    }

    public function test_restore_queues_job_for_a_valid_database_backup(): void
    {
        $this->seedBackupFile('db_test_2026-12-09.sql', $this->validDump());
        $this->actingAsStaff($this->organization());
        Queue::fake();

        $response = $this->postJson('/api/v1/admin/backups/db_test_2026-12-09.sql/restore', [
            'target' => 'database', 'confirm' => 'RESTORE',
        ]);

        $response->assertStatus(202)->assertJsonPath('data.queued', true);
        Queue::assertPushed(RestoreBackupJob::class, static fn (RestoreBackupJob $job): bool => $job->target === 'database' && $job->file === 'db_test_2026-12-09.sql');
    }

    public function test_restore_rejects_a_target_not_available_for_the_archive_type(): void
    {
        $this->seedBackupFile('db_test_2026-12-09.sql', $this->validDump());
        $this->actingAsStaff($this->organization());
        Queue::fake();

        // db_* копия не содержит файлов — режим files/full недоступен.
        $this->postJson('/api/v1/admin/backups/db_test_2026-12-09.sql/restore', [
            'target' => 'files', 'confirm' => 'RESTORE',
        ])->assertStatus(422);

        Queue::assertNothingPushed();
    }

    public function test_restore_status_endpoint_returns_latest_status(): void
    {
        $this->actingAsStaff($this->organization());

        $data = $this->getJson('/api/v1/admin/backups/restore-status')->assertOk()->json('data');
        // Статус может отсутствовать или содержать состояние последней попытки.
        $this->assertTrue($data === null || is_array($data));
    }

    public function test_details_endpoint_shows_checks_without_leaking_env_contents(): void
    {
        $dir = storage_path('app/backups');
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $name = 'full_details_test.zip';
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($dir . '/' . $name, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true);
        $zip->addFromString('database.sql', $this->validDump());
        $zip->addFromString('storage_public/poster.jpg', 'JPEG');
        $zip->addFromString('env.txt', 'APP_KEY=base64:SUPER-SECRET-DO-NOT-EXPOSE');
        $zip->addFromString(\Nabilet\Modules\Backups\Services\BackupManifest::FILE, json_encode([
            'type' => 'full',
            'format_version' => 1,
            'created_at' => gmdate('c'),
            'app_version' => (string) config('nabilet.version', '1.17.6'),
            'schema_version' => 0,
        ]));
        $zip->close();

        $this->actingAsStaff($this->organization());
        $response = $this->getJson('/api/v1/admin/backups/' . $name . '/details')->assertOk();
        $data = $response->json('data');

        $this->assertSame('full', $data['type']);
        $this->assertSame('local', $data['source']);
        $this->assertTrue($data['ok']);
        $this->assertSame(['database', 'files', 'full'], $data['targets']);
        $this->assertNotEmpty($data['checks']);
        $this->assertStringContainsString('заказы', implode(' ', $data['warnings']));
        $this->assertStringNotContainsString('SUPER-SECRET', json_encode($data, JSON_UNESCAPED_UNICODE));
    }

    public function test_service_exposes_targets_by_archive_type(): void
    {
        $service = app(BackupRestoreService::class);
        $dir = storage_path('app/backups');
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        file_put_contents($dir . '/db_x.sql', $this->validDump());
        $this->assertSame(['database'], $service->details('db_x.sql')['targets']);

        file_put_contents($dir . '/full_x.zip', $this->validDump());
        $this->assertSame(['database', 'files', 'full'], $service->details('full_x.zip')['targets']);

        file_put_contents($dir . '/files_x.zip', $this->validDump());
        $this->assertSame(['files'], $service->details('files_x.zip')['targets']);
    }
}
