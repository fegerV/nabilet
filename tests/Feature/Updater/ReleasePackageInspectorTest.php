<?php

declare(strict_types=1);

namespace Tests\Feature\Updater;

use Nabilet\Core\Errors\AppError;
use Nabilet\Modules\Updater\Domain\ReleaseManifest;
use Nabilet\Modules\Updater\Services\ManifestVerifier;
use Nabilet\Modules\Updater\Services\ReleasePackageInspector;
use Tests\TestCase;

/**
 * Разбор загруженного ZIP (`ReleasePackageInspector`).
 *
 * Пакет обновления самодостаточен: manifest.json лежит внутри архива и
 * подписан. Инспектор обязан:
 *   - отличить пакет обновления от установочного архива;
 *   - сверить карту файлов с фактическим содержимым (нет лишних/пропавших);
 *   - сверить SHA-256 каждого файла;
 *   - отсечь path traversal, zip bomb и мусор вместо ZIP;
 *   - не доверять версии из release.json, если она расходится с манифестом.
 *
 * Тест не использует RefreshDatabase: разбор архива не требует БД, поэтому
 * проверка выполняется и на машине без MySQL.
 */
final class ReleasePackageInspectorTest extends TestCase
{
    private string $opensslConfig;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->opensslConfig = sys_get_temp_dir() . '/nabilet-inspector-' . bin2hex(random_bytes(6)) . '.cnf';
        file_put_contents($this->opensslConfig, "[req]\ndistinguished_name = dn\n[dn]\n[openssl_init]\n");
        config([
            'updates.channel' => 'stable',
            'updates.allow_unsigned' => false,
            'updates.max_unpacked_bytes' => 512 * 1024 * 1024,
            'updates.max_entries' => 20000,
            'updates.max_compression_ratio' => 250,
        ]);
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $path) {
            @unlink($path);
        }
        @unlink($this->opensslConfig);
        parent::tearDown();
    }

    public function test_update_package_is_detected_and_signature_and_hashes_are_verified(): void
    {
        [$private, $public] = $this->keys();
        config(['updates.public_key' => $public]);

        $payload = $this->payloadFiles();
        $path = $this->package($payload, $private, '1.18.0', 'abcdef0123456789');

        $package = app(ReleasePackageInspector::class)->inspect($path, true);

        $this->assertSame('update', $package['type']);
        $this->assertSame('1.18.0', $package['version']);
        $this->assertSame('abcdef0123456789', $package['commit']);
        $this->assertTrue($package['files_verified']);
        $this->assertInstanceOf(ReleaseManifest::class, $package['manifest']);
        $this->assertSame(2, $package['manifest']->schema);
        $this->assertSame(hash_file('sha256', $path), $package['sha256']);

        // Подпись проверяется отдельным сервисом (как в контроллере загрузки).
        app(ManifestVerifier::class)->verify($package['manifest']);
    }

    public function test_install_archive_without_manifest_is_detected(): void
    {
        $path = $this->writeZip([
            'release.json' => '{"version":"1.18.0","commit_sha":"abcdef0"}',
            'vendor/autoload.php' => '<?php // autoload',
            'public_html/index.php' => '<?php // entry',
            'app/Modules/Demo/Code.php' => '<?php // code',
        ]);

        $package = app(ReleasePackageInspector::class)->inspect($path, false);

        $this->assertSame('install', $package['type']);
        $this->assertNull($package['manifest']);
        $this->assertSame('1.18.0', $package['version']);
    }

    public function test_archive_that_is_not_a_nabilet_package_is_unknown(): void
    {
        $path = $this->writeZip(['readme.txt' => 'hello']);

        $package = app(ReleasePackageInspector::class)->inspect($path, false);

        $this->assertSame('unknown', $package['type']);
        $this->assertNotNull($package['reason']);
    }

    public function test_extra_file_outside_the_signed_manifest_is_rejected(): void
    {
        [$private, $public] = $this->keys();
        config(['updates.public_key' => $public]);

        $payload = $this->payloadFiles();
        $path = $this->package($payload, $private, '1.18.0', 'abcdef0123456789');
        $this->addToZip($path, 'app/Modules/Demo/Backdoor.php', '<?php evil();');

        $error = $this->inspectExpecting('UPDATE_ARCHIVE_UNSIGNED_FILE', $path);
        $this->assertStringContainsString('Backdoor.php', $error->getMessage());
    }

    public function test_tampered_file_no_longer_matches_its_hash(): void
    {
        [$private, $public] = $this->keys();
        config(['updates.public_key' => $public]);

        $payload = $this->payloadFiles();
        $original = $payload['app/Modules/Demo/Code.php'];
        // В ZIP кладём изменённое содержимое, а подписанная карта описывает
        // оригинал: так выглядит подмена файла между сборкой и установкой.
        $path = $this->package(
            $payload,
            $private,
            '1.18.0',
            'abcdef0123456789',
            null,
            ['app/Modules/Demo/Code.php' => $original . ' changed();'],
        );

        $error = $this->inspectExpecting('UPDATE_ARCHIVE_CHECKSUM_MISMATCH', $path);
        $this->assertStringContainsString('app/Modules/Demo/Code.php', $error->getMessage());
    }

    public function test_manifest_file_missing_from_archive_is_rejected(): void
    {
        [$private, $public] = $this->keys();
        config(['updates.public_key' => $public]);

        $payload = $this->payloadFiles();
        // Манифест описывает файл, которого в архиве нет.
        $path = $this->package(
            $payload,
            $private,
            '1.18.0',
            'abcdef0123456789',
            null,
            [],
            ['app/Modules/Demo/Ghost.php' => str_repeat('a', 64)],
        );

        $this->inspectExpecting('UPDATE_ARCHIVE_INCOMPLETE', $path);
    }

    public function test_parent_directory_traversal_is_rejected(): void
    {
        $path = $this->writeZip([
            'release.json' => '{"version":"1.18.0"}',
            'vendor/autoload.php' => 'x',
            'public_html/index.php' => 'x',
            '../evil.php' => '<?php evil();',
        ]);

        $error = $this->inspectExpecting('UPDATE_ARCHIVE_UNSAFE', $path);
        $this->assertStringContainsString('небезопасный путь', $error->getMessage());
    }

    public function test_version_mismatch_between_release_json_and_manifest_is_rejected(): void
    {
        [$private, $public] = $this->keys();
        config(['updates.public_key' => $public]);

        $payload = $this->payloadFiles();
        $path = $this->package($payload, $private, '1.18.0', 'abcdef0123456789', '1.17.9');

        $this->inspectExpecting('UPDATE_ARCHIVE_VERSION_MISMATCH', $path);
    }

    public function test_zip_bomb_ratio_is_rejected(): void
    {
        config(['updates.max_compression_ratio' => 1]);

        $zeros = str_repeat("\0", 9 * 1024 * 1024);
        $path = $this->writeZip([
            'release.json' => '{"version":"1.18.0"}',
            'vendor/autoload.php' => 'x',
            'public_html/index.php' => 'x',
            'app/Modules/Demo/Huge.bin' => $zeros,
        ]);

        $this->inspectExpecting('UPDATE_ARCHIVE_UNSAFE', $path);
    }

    public function test_non_zip_upload_is_rejected(): void
    {
        $path = sys_get_temp_dir() . '/nabilet-not-zip-' . bin2hex(random_bytes(6)) . '.zip';
        file_put_contents($path, 'this is not a zip archive');
        $this->files[] = $path;

        $this->inspectExpecting('UPDATE_ARCHIVE_INVALID', $path);
    }

    /** @return array<string, string> */
    private function payloadFiles(): array
    {
        return [
            'app/Modules/Demo/Code.php' => '<?php // new code',
            'vendor/autoload.php' => '<?php // autoload',
        ];
    }

    /**
     * @param array<string, string> $payload
     * @param array<string, string> $zipOverrides содержимое в ZIP, отличное от подписанной карты (подмена)
     * @param array<string, string> $manifestExtras файлы, описанные манифестом, но отсутствующие в ZIP
     */
    private function package(
        array $payload,
        string $private,
        string $version,
        string $commit,
        ?string $releaseVersion = null,
        array $zipOverrides = [],
        array $manifestExtras = [],
    ): string {
        // Обязательные для распознавания файлы не входят в карту, если их нет
        // в payload; добавляем их в архив и карту отдельно.
        $files = $payload + [
            'bootstrap/app.php' => '<?php // bootstrap',
            'config/app.php' => '<?php // config',
            'public/index.php' => '<?php // front',
            'public_html/index.php' => '<?php // docroot',
        ];

        // release.json — идентичность сборки; он входит в подписанную карту,
        // как и в реальном пакете, иначе инспектор отверг бы его как лишний.
        $files['release.json'] = json_encode([
            'version' => $releaseVersion ?? $version,
            'commit_sha' => $commit,
        ], JSON_UNESCAPED_SLASHES);

        $hashes = [];
        foreach ($files as $name => $contents) {
            $hashes[$name] = hash('sha256', $contents);
        }
        $hashes += $manifestExtras;

        $manifest = $this->sign([
            'schema' => 2,
            'version' => $version,
            'released_at' => '2026-12-11T10:00:00Z',
            'channel' => 'stable',
            'php' => ['min' => '8.3.0', 'max_exclusive' => '9.0.0', 'extensions' => ['zip', 'openssl']],
            'from_versions' => [],
            'migrations' => 1,
            'commit_sha' => $commit,
            'description' => 'Тестовый пакет',
            'files' => $hashes,
        ], $private);

        $files = array_merge($files, $zipOverrides);
        $files['manifest.json'] = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        return $this->writeZip($files);
    }

    /** @param array<string, mixed> $payload */
    private function sign(array $payload, string $private): array
    {
        $manifest = ReleaseManifest::fromArray($payload);
        $key = openssl_pkey_get_private($private);
        self::assertNotFalse($key);
        $signature = '';
        self::assertTrue(openssl_sign($manifest->canonical(), $signature, $key, OPENSSL_ALGO_SHA256));
        $payload['signature'] = base64_encode($signature);

        return $payload;
    }

    /** @param array<string, string> $files */
    private function writeZip(array $files): string
    {
        $path = sys_get_temp_dir() . '/nabilet-inspect-' . bin2hex(random_bytes(6)) . '.zip';
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true);
        foreach ($files as $name => $contents) {
            self::assertTrue($zip->addFromString($name, $contents), 'Не удалось добавить ' . $name);
        }
        $zip->close();
        $this->files[] = $path;

        return $path;
    }

    private function addToZip(string $path, string $name, string $contents): void
    {
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path) === true);
        self::assertTrue($zip->addFromString($name, $contents));
        $zip->close();
    }

    private function inspectExpecting(string $code, string $path): AppError
    {
        try {
            app(ReleasePackageInspector::class)->inspect($path, true);
        } catch (AppError $e) {
            $this->assertSame($code, $e->errorCode, 'Код ошибки разбора должен быть стабильным');

            return $e;
        }

        $this->fail("Ожидалась ошибка {$code}, но архив был принят");
    }

    /** @return array{0: string, 1: string} */
    private function keys(): array
    {
        $options = [
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'config' => $this->opensslConfig,
        ];
        $key = openssl_pkey_new($options);
        self::assertNotFalse($key);
        $private = '';
        self::assertTrue(openssl_pkey_export($key, $private, null, ['config' => $this->opensslConfig]));
        $details = openssl_pkey_get_details($key);
        self::assertIsArray($details);

        return [$private, (string) $details['key']];
    }
}
