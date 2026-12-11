<?php

declare(strict_types=1);

namespace Tests\Feature\Updater;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Nabilet\Modules\System\Services\HostChecks;
use Nabilet\Modules\Updater\Domain\ReleaseManifest;
use Nabilet\Modules\Updater\Services\UpdatePreflight;
use Nabilet\Modules\Updater\Services\UpdateStorage;
use Tests\TestCase;

/**
 * Блокирующие проверки перед обновлением.
 *
 * Требование ТЗ: отказ должен быть виден целиком (место, cron, права,
 * миграции), а не одной строкой. Эти тесты фиксируют, что дефицит места и
 * несвежий планировщик действительно останавливают обновление с понятной
 * причиной, а не превращаются в «актуально» или молчаливый пропуск.
 */
final class UpdatePreflightTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $created = [];

    protected function tearDown(): void
    {
        foreach ($this->created as $path) {
            @unlink($path);
        }
        @unlink(storage_path('install.lock'));
        parent::tearDown();
    }

    public function test_low_disk_and_stale_scheduler_block_the_update_with_reasons(): void
    {
        file_put_contents(storage_path('install.lock'), 'ok');
        $heartbeat = app(UpdateStorage::class)->heartbeatFile();
        @unlink($heartbeat);

        // 85 % занято: статус warning, но свободного места меньше, чем нужно
        // на zip + staging + бэкап.
        $this->app->instance(HostChecks::class, new HostChecks(null, 15.0, 100.0));

        $result = app(UpdatePreflight::class)->check($this->manifest(50_000_000));

        $this->assertFalse($result['ok']);
        $problems = implode("\n", $result['problems']);
        $this->assertStringContainsString('свободного места', $problems);
        $this->assertStringContainsString('Планировщик', $problems);
    }

    public function test_fresh_scheduler_and_enough_space_pass_the_host_checks(): void
    {
        file_put_contents(storage_path('install.lock'), 'ok');
        app(UpdateStorage::class)->touchHeartbeat();

        $this->app->instance(HostChecks::class, new HostChecks(null, 1.0e10, 2.0e10));

        $result = app(UpdatePreflight::class)->check($this->manifest(1_000));

        $this->assertTrue($result['ok'], implode("\n", $result['problems']));
    }

    private function manifest(int $size): ReleaseManifest
    {
        return new ReleaseManifest(
            '1.18.0', '2026-12-08T00:00:00Z', 'stable', 'release.zip', str_repeat('a', 64),
            $size, '8.3.0', '9.0.0', ['openssl'], [], 0, '',
        );
    }
}
