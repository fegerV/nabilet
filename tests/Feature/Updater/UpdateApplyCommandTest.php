<?php

declare(strict_types=1);

namespace Tests\Feature\Updater;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Nabilet\Modules\Updater\Domain\ReleaseManifest;
use Nabilet\Modules\Updater\Services\UpdateStorage;
use Tests\TestCase;

/**
 * `nabilet:update:apply` — постановка обновления из локального архива.
 *
 * Регрессии, которые здесь защищаются:
 *  1. Без совпадения SHA-256 (или подписанного манифеста) архив не попадает в
 *     очередь обновления и не создаёт запись `system_updates`.
 *  2. Версия берётся из release.json внутри архива, а не из аргументов
 *     командной строки: оператор не может выдать один релиз за другой.
 *  3. Команда только ставит задачу в существующий конечный автомат
 *     (`UpdateOrchestrator`), а не подменяет файлы и не запускает миграции сама.
 *  4. `--require-signature` (постоянный staging) не допускает «тихого» отката к
 *     SHA-256: без манифеста или с неподписанным манифестом обновление не
 *     ставится в очередь.
 */
final class UpdateApplyCommandTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $createdFiles = [];

    /** @var list<int> */
    private array $updateIds = [];

    private bool $recoveryScriptExisted = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->recoveryScriptExisted = is_file(app(UpdateStorage::class)->recoveryScript());
    }

    protected function tearDown(): void
    {
        $storage = app(UpdateStorage::class);
        @unlink(storage_path('app/updates/local-backup.json'));
        foreach ($this->createdFiles as $path) {
            @unlink($path);
        }
        foreach ($this->updateIds as $id) {
            $storage->deleteTree($storage->base($id));
        }
        if (! $this->recoveryScriptExisted) {
            $script = $storage->recoveryScript();
            if (is_file($script)) {
                @unlink($script);
            }
            $dir = dirname($script);
            if (is_dir($dir) && count(scandir($dir) ?: []) <= 2) {
                @rmdir($dir);
            }
        }
        parent::tearDown();
    }

    public function test_missing_archive_is_rejected(): void
    {
        $this->artisan('nabilet:update:apply', [
            'archive' => sys_get_temp_dir() . '/missing-' . Str::random(8) . '.zip',
            '--sha256' => str_repeat('a', 64),
        ])->assertExitCode(1);

        $this->assertSame(0, (int) DB::table('system_updates')->count());
    }

    public function test_wrong_checksum_is_rejected_before_queueing(): void
    {
        Queue::fake();
        $zip = $this->makeArchive('99.0.0');

        $this->artisan('nabilet:update:apply', [
            'archive' => $zip,
            '--sha256' => str_repeat('0', 64),
        ])->assertExitCode(1);

        $this->assertSame(0, (int) DB::table('system_updates')->count());
        $this->assertFileDoesNotExist(
            app(UpdateStorage::class)->uploads() . '/' . str_repeat('0', 64) . '.zip',
            'Архив с неверным SHA-256 не должен попадать в uploads'
        );
    }

    public function test_valid_archive_queues_update_with_version_from_release_json(): void
    {
        Queue::fake();
        $storage = app(UpdateStorage::class);
        $storage->touchHeartbeat();
        $this->createdFiles[] = $storage->heartbeatFile();

        $zip = $this->makeArchive('99.0.0');
        $sha = (string) hash_file('sha256', $zip);

        $this->artisan('nabilet:update:apply', [
            'archive' => $zip,
            '--sha256' => $sha,
        ])->assertExitCode(0);

        $row = DB::table('system_updates')->orderByDesc('id')->first();
        $this->assertNotNull($row);
        $this->updateIds[] = (int) $row->id;
        $this->createdFiles[] = $storage->uploads() . '/' . $sha . '.zip';

        $this->assertSame('upload', $row->source);
        $this->assertSame('99.0.0', $row->to_version, 'Версия должна браться из release.json архива');
        $this->assertSame($sha, $row->artifact_sha256);
        $this->assertSame('preparing', $row->status);
        $this->assertFileExists($storage->uploads() . '/' . $sha . '.zip');
    }

    public function test_signed_manifest_is_verified_and_queued(): void
    {
        Queue::fake();
        $storage = app(UpdateStorage::class);
        $storage->touchHeartbeat();
        $this->createdFiles[] = $storage->heartbeatFile();

        [$privateKey, $conf] = $this->generateKey();
        $details = openssl_pkey_get_details($privateKey);
        $this->assertIsArray($details);
        config(['updates.public_key' => (string) $details['key'], 'updates.channel' => 'stable']);

        $zip = $this->makeArchive('99.0.0');
        $sha = (string) hash_file('sha256', $zip);
        $unsigned = new ReleaseManifest(
            '99.0.0', '2026-12-23T00:00:00Z', 'stable', basename($zip), $sha,
            (int) filesize($zip), '8.3', '8.5', ['openssl'], [], 0, '',
            str_repeat('b', 40),
        );
        $signature = '';
        $this->assertTrue(openssl_sign($unsigned->canonical(), $signature, $privateKey, OPENSSL_ALGO_SHA256));
        $manifest = sys_get_temp_dir() . '/nabilet-manifest-' . Str::random(8) . '.json';
        file_put_contents($manifest, (string) json_encode($unsigned->toArray() + ['signature' => base64_encode($signature)]));
        $this->createdFiles[] = $manifest;
        @unlink($conf);

        $this->artisan('nabilet:update:apply', [
            'archive' => $zip,
            '--manifest' => $manifest,
        ])->assertExitCode(0);

        $row = DB::table('system_updates')->orderByDesc('id')->first();
        $this->assertNotNull($row);
        $this->updateIds[] = (int) $row->id;
        $this->createdFiles[] = $storage->uploads() . '/' . $sha . '.zip';
        $this->createdFiles[] = $storage->uploads() . '/' . $sha . '.manifest.json';

        $this->assertSame('99.0.0', $row->to_version);
        $this->assertFileExists($storage->uploads() . '/' . $sha . '.manifest.json');
    }

    public function test_require_signature_rejects_missing_manifest(): void
    {
        Queue::fake();
        $zip = $this->makeArchive('99.0.0');

        $this->artisan('nabilet:update:apply', [
            'archive' => $zip,
            '--require-signature' => true,
        ])->expectsOutput('Режим --require-signature требует --manifest: обновление без подписанного манифеста запрещено.')
            ->assertExitCode(1);

        $this->assertSame(0, (int) DB::table('system_updates')->count());
    }

    public function test_require_signature_rejects_unsigned_manifest(): void
    {
        Queue::fake();
        $zip = $this->makeArchive('99.0.0');
        $sha = (string) hash_file('sha256', $zip);
        $unsigned = new ReleaseManifest(
            '99.0.0', '2026-12-23T00:00:00Z', 'stable', basename($zip), $sha,
            (int) filesize($zip), '8.3', '8.5', ['openssl'], [], 0, '',
            str_repeat('b', 40),
        );
        $manifest = $this->writeManifest($unsigned->toArray());

        $this->artisan('nabilet:update:apply', [
            'archive' => $zip,
            '--manifest' => $manifest,
            '--require-signature' => true,
        ])->expectsOutput('Режим --require-signature: манифест не подписан, обновление отклонено.')
            ->assertExitCode(1);

        $this->assertSame(0, (int) DB::table('system_updates')->count());
    }

    public function test_require_signature_accepts_signed_manifest(): void
    {
        Queue::fake();
        $storage = app(UpdateStorage::class);
        $storage->touchHeartbeat();
        $this->createdFiles[] = $storage->heartbeatFile();

        [$privateKey, $conf] = $this->generateKey();
        $details = openssl_pkey_get_details($privateKey);
        $this->assertIsArray($details);
        config(['updates.public_key' => (string) $details['key'], 'updates.channel' => 'stable']);

        $zip = $this->makeArchive('99.0.0');
        $sha = (string) hash_file('sha256', $zip);
        $unsigned = new ReleaseManifest(
            '99.0.0', '2026-12-23T00:00:00Z', 'stable', basename($zip), $sha,
            (int) filesize($zip), '8.3', '8.5', ['openssl'], [], 0, '',
            str_repeat('b', 40),
        );
        $signature = '';
        $this->assertTrue(openssl_sign($unsigned->canonical(), $signature, $privateKey, OPENSSL_ALGO_SHA256));
        $manifest = $this->writeManifest($unsigned->toArray() + ['signature' => base64_encode($signature)]);
        @unlink($conf);

        $this->artisan('nabilet:update:apply', [
            'archive' => $zip,
            '--manifest' => $manifest,
            '--require-signature' => true,
        ])->assertExitCode(0);

        $row = DB::table('system_updates')->orderByDesc('id')->first();
        $this->assertNotNull($row);
        $this->updateIds[] = (int) $row->id;
        $this->createdFiles[] = $storage->uploads() . '/' . $sha . '.zip';
        $this->createdFiles[] = $storage->uploads() . '/' . $sha . '.manifest.json';
        $this->assertSame('99.0.0', $row->to_version);
        $this->assertFileExists($storage->uploads() . '/' . $sha . '.manifest.json');
    }

    /** @param array<string, mixed> $data */
    private function writeManifest(array $data): string
    {
        $path = sys_get_temp_dir() . '/nabilet-manifest-' . Str::random(8) . '.json';
        file_put_contents($path, (string) json_encode($data));
        $this->createdFiles[] = $path;

        return $path;
    }

    private function makeArchive(string $version): string
    {
        $path = sys_get_temp_dir() . '/nabilet-apply-' . Str::random(10) . '.zip';
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        $zip->addFromString('config/release.json', (string) json_encode([
            'version' => $version,
            'commit_sha' => str_repeat('c', 40),
            'channel' => 'stable',
        ]));
        $zip->close();
        $this->createdFiles[] = $path;

        return $path;
    }

    /** @return array{0: \OpenSSLAsymmetricKey, 1: string} */
    private function generateKey(): array
    {
        $conf = sys_get_temp_dir() . '/nabilet-key-' . bin2hex(random_bytes(6)) . '.cnf';
        file_put_contents($conf, "[req]\ndistinguished_name = dn\n[dn]\n[openssl_init]\n");
        $key = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'config' => $conf,
        ]);
        $this->assertNotFalse($key);

        return [$key, $conf];
    }
}
