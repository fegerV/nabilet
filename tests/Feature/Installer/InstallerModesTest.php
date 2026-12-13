<?php

declare(strict_types=1);

namespace Tests\Feature\Installer;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Nabilet\Modules\Installer\Http\Controllers\InstallerController;
use Nabilet\Modules\Installer\Support\InstallKey;
use Tests\TestCase;

/**
 * Три режима мастера: новая установка, восстановление из архива и перенос
 * существующей базы. Восстановление НЕ требует пустой установки, перенос не
 * переписывает строки в SQL и обязан честно перечислить внешние интеграции.
 */
final class InstallerModesTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        InstallKey::forget();
        @unlink(storage_path('framework/install-in-progress.lock'));
        @unlink(storage_path('framework/install-state.json'));
        if (is_file(storage_path('install.lock'))) {
            @unlink(storage_path('install.lock'));
        }
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function baseData(): array
    {
        return [
            'app_name' => 'My Tickets',
            'app_url' => 'https://tickets.example.com',
            'timezone' => 'Europe/Moscow',
            'locale' => 'ru',
            'region' => 'Сургут',
            'currency' => 'RUB',
            'db_host' => '127.0.0.1',
            'db_port' => 3306,
            'db_database' => 'nabilet',
            'db_username' => 'nabilet',
            'db_password' => 'secret',
            'admin_email' => 'owner@example.com',
            'admin_password' => 'super-secret-password',
        ];
    }

    private function invoke(string $method, array $args = []): mixed
    {
        return (new \ReflectionMethod(InstallerController::class, $method))
            ->invokeArgs(new InstallerController(), $args);
    }

    /* ── env: ключ шифрования копий пишется в .env, токены не теряются ────── */

    public function test_env_writes_backup_encryption_key_and_keeps_placeholder_resolved(): void
    {
        $data = $this->baseData() + ['backup_key' => 'backup-secret-key-123456'];

        $env = (string) $this->invoke('buildEnvContent', [$data, 'base64:AAAA']);

        $this->assertStringContainsString('NABILET_BACKUP_ENCRYPTION_KEY=backup-secret-key-123456', $env);
        $this->assertStringNotContainsString('{NABILET_BACKUP_ENCRYPTION_KEY}', $env);
        // Пароль БД и ключ шифрования не должны попасть в лог-контекст — здесь
        // проверяем только, что плейсхолдеры не остались неразрешёнными.
        $this->assertStringNotContainsString('{', $env);
    }

    public function test_env_without_backup_key_leaves_the_option_empty(): void
    {
        $env = (string) $this->invoke('buildEnvContent', [$this->baseData(), 'base64:AAAA']);

        $this->assertMatchesRegularExpression('/NABILET_BACKUP_ENCRYPTION_KEY=\r?\n/', $env);
    }

    /* ── отчёт о переезде: что перенастроить и какой период потерян ───────── */

    public function test_migration_report_lists_external_integrations_and_loss_period(): void
    {
        $report = $this->invoke('migrationReport', ['restore', [
            'archive' => 'full_2026-12-01.zip',
            'created_at' => '2026-12-01T03:00:00Z',
            'app_version' => '1.17.5',
        ]]);

        $this->assertSame('restore', $report['mode']);
        $this->assertSame('2026-12-01T03:00:00Z', $report['archive_created_at']);
        $this->assertStringContainsString('после даты архива', (string) $report['possible_data_loss']);

        $joined = implode(' | ', $report['integrations_to_reregister']);
        $this->assertStringContainsString('вебхук', $joined);
        $this->assertStringContainsString('redirect_uri', $joined);
        $this->assertStringContainsString('Cron', $joined);

        // Никаких значений ключей/паролей в отчёте.
        $this->assertStringNotContainsString('backup-secret', json_encode($report, JSON_UNESCAPED_UNICODE) ?: '');
    }

    public function test_migrate_report_does_not_claim_lost_data(): void
    {
        $report = $this->invoke('migrationReport', ['migrate', null]);

        $this->assertStringContainsString('Данные сохранены', (string) $report['possible_data_loss']);
        $this->assertStringContainsString('не переписывались', (string) $report['domain_note']);
    }

    /* ── проверка схемы: перенос возможен только в непустую базу ──────────── */

    public function test_existing_table_count_sees_the_test_database(): void
    {
        $this->assertGreaterThan(0, (int) $this->invoke('existingTableCount'));
    }

    public function test_core_schema_check_passes_on_migrated_database(): void
    {
        // RefreshDatabase уже накатил миграции: ядро схемы обязано быть на месте.
        $this->invoke('assertCoreSchemaPresent', ['restore']);
        $this->assertTrue(true);
    }

    /* ── маршрут /install: режимы валидируются до любых записей на диск ───── */

    public function test_unknown_mode_is_rejected_before_install(): void
    {
        $key = InstallKey::ensure();

        $this->postJson('/install', $this->baseData() + [
            'install_key' => $key,
            'mode' => 'drop-everything',
        ])->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonPath('error.details.fields.mode.0', fn (string $m): bool => str_contains($m, 'mode'));

        $this->assertFileDoesNotExist(storage_path('install.lock'));
    }

    public function test_restore_mode_requires_an_archive_before_touching_the_database(): void
    {
        $key = InstallKey::ensure();

        $this->postJson('/install', $this->baseData() + [
            'install_key' => $key,
            'mode' => 'restore',
        ])->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonPath('error.details.fields.backup_archive.0', fn (string $m): bool => $m !== '');

        $this->assertFileDoesNotExist(storage_path('install.lock'));
    }

    /* ── форма: режимы, импорт архива и multipart-отправка на месте ───────── */

    public function test_wizard_exposes_three_modes_and_backup_upload(): void
    {
        $html = (string) $this->get('/install')->getContent();

        $this->assertStringContainsString('value="fresh"', $html);
        $this->assertStringContainsString('value="restore"', $html);
        $this->assertStringContainsString('value="migrate"', $html);
        $this->assertStringContainsString('name="backup_archive"', $html);
        $this->assertStringContainsString('name="backup_key"', $html);
        $this->assertStringContainsString('name="app_key"', $html);
        $this->assertStringContainsString('function setInstallMode', $html);
        $this->assertStringContainsString('new FormData()', $html);
    }
}
