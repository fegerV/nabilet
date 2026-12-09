<?php

declare(strict_types=1);

namespace Tests\Feature\Backups;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Nabilet\Modules\Backups\Jobs\RestoreBackupJob;
use Nabilet\Modules\Core\Users\Models\User;
use Nabilet\Tests\Support\StaffAuth;
use Tests\TestCase;

/**
 * Импорт загруженного архива (`POST /admin/backups/import`) и восстановление
 * из него (`POST /admin/backups/{file}/restore`).
 *
 * Проверяет сохранение загруженного файла, первичную проверку формата/типа,
 * авторизацию и последующий запуск восстановления из импортированной копии.
 * Реальный накат БД исполняется в очереди и здесь не запускается.
 */
final class BackupImportTest extends TestCase
{
    use RefreshDatabase;
    use StaffAuth;

    protected function tearDown(): void
    {
        foreach (glob(storage_path('app/backups/import_*')) ?: [] as $f) {
            @unlink($f);
        }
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

    /** Валидный SQL-дамп (>1024 байт, содержит CREATE TABLE). */
    private function validDump(): string
    {
        return str_repeat('-- header line' . "\n", 90)
            . "CREATE TABLE orders (\n  id INT NOT NULL,\n  total_minor INT\n);\n";
    }

    private function validZip(): string
    {
        $zip = new \ZipArchive();
        $path = sys_get_temp_dir() . '/nabilet-import-' . bin2hex(random_bytes(6)) . '.zip';
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('database.sql', $this->validDump());
        $zip->addFromString('storage_public/afisha.jpg', 'media-bytes');
        $zip->close();

        return $path;
    }

    public function test_anonymous_and_non_admin_are_rejected(): void
    {
        $this->postJson('/api/v1/admin/backups/import', [
            'file' => UploadedFile::fake()->createWithContent('backup.zip', $this->validZip()),
        ])->assertStatus(401);

        $userId = (int) DB::table('users')->insertGetId([
            'public_id' => (string) Str::ulid()->toBase32(),
            'status' => 'active', 'locale' => 'ru', 'timezone' => 'UTC',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs(User::query()->findOrFail($userId), 'api')
            ->post('/api/v1/admin/backups/import', [
                'file' => UploadedFile::fake()->createWithContent('backup.zip', $this->validZip()),
            ])->assertStatus(403);
    }

    public function test_sql_import_is_verified_and_restorable(): void
    {
        $this->actingAsStaff($this->organization());
        Queue::fake();

        $import = $this->post('/api/v1/admin/backups/import', [
            'file' => UploadedFile::fake()->createWithContent('db.sql', $this->validDump()),
        ])->assertOk()->json('data');

        $this->assertTrue($import['ok']);
        $this->assertSame('database', $import['type']);
        $this->assertContains('database', $import['targets']);

        // Восстановление из импортированной копии.
        $this->postJson('/api/v1/admin/backups/' . $import['file'] . '/restore', [
            'target' => 'database', 'confirm' => 'RESTORE',
        ])->assertStatus(202);

        Queue::assertPushed(RestoreBackupJob::class, static fn (RestoreBackupJob $job): bool => $job->target === 'database');
    }

    public function test_full_zip_import_exposes_database_and_files(): void
    {
        $this->actingAsStaff($this->organization());
        Queue::fake();

        $zipPath = $this->validZip();
        $import = $this->post('/api/v1/admin/backups/import', [
            'file' => new UploadedFile($zipPath, basename($zipPath), 'application/zip', null, true),
        ])->assertOk()->json('data');
        @unlink($zipPath);

        $this->assertTrue($import['ok']);
        $this->assertSame('full', $import['type']);
        $this->assertContains('full', $import['targets']);
        $this->assertContains('database', $import['targets']);
    }

    public function test_invalid_extension_is_rejected(): void
    {
        $this->actingAsStaff($this->organization());

        $this->post('/api/v1/admin/backups/import', [
            'file' => UploadedFile::fake()->createWithContent('notes.txt', 'hello'),
        ])->assertStatus(422);
    }
}
