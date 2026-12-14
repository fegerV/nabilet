<?php

declare(strict_types=1);

namespace Tests\Feature\Backups;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Nabilet\Modules\Backups\Services\BackupManifest;
use Tests\TestCase;

/**
 * Манифест резервной копии: формат, секции, стабильность идентификатора.
 */
final class BackupManifestTest extends TestCase
{
    use RefreshDatabase;

    public function test_manifest_round_trips_with_all_sections(): void
    {
        $manifest = BackupManifest::build('full');
        $decoded = BackupManifest::fromJson($manifest->toJson());

        $this->assertNotNull($decoded);
        $this->assertSame('full', $decoded['type']);
        $this->assertSame(BackupManifest::FORMAT_VERSION, $decoded['version']);
        $this->assertStringContainsString('database.sql', implode(',', $decoded['data']['includes'] ?? []));
        $this->assertStringContainsString('storage_public', implode(',', $decoded['data']['includes'] ?? []));
        $this->assertSame((string) config('nabilet.version', '0.0.0'), $decoded['data']['app_version'] ?? null);
    }

    public function test_invalid_manifest_is_rejected(): void
    {
        $this->assertNull(BackupManifest::fromJson('not-json'));
        $this->assertNull(BackupManifest::fromJson('{"type":"weird"}'));
        $this->assertNull(BackupManifest::fromJson(null));
    }

    public function test_db_manifest_lists_only_database(): void
    {
        $decoded = BackupManifest::fromJson(BackupManifest::build('database')->toJson());
        $this->assertSame(['database.sql'], $decoded['data']['includes'] ?? []);
    }

    public function test_installation_id_is_stable(): void
    {
        $this->assertSame(BackupManifest::installationId(), BackupManifest::installationId());
        $this->assertMatchesRegularExpression('/^[a-f0-9]{16}$/', BackupManifest::installationId());
    }

    public function test_full_archive_manifest_marks_both_components(): void
    {
        // Интеграционная претензия: полный архив включает БД и медиа.
        $decoded = BackupManifest::fromJson(BackupManifest::build('full')->toJson());
        $this->assertContains('database.sql', $decoded['data']['includes'] ?? []);
        $this->assertContains('storage_public', $decoded['data']['includes'] ?? []);
    }
}
