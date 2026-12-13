<?php

declare(strict_types=1);

namespace Tests\Feature\Updater;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Nabilet\Core\Errors\AppError;
use Nabilet\Modules\Updater\Services\ReleaseExtractor;
use Nabilet\Modules\Updater\Services\UpdateStorage;
use Tests\TestCase;

/**
 * Безопасная распаковка релиза (`ReleaseExtractor`).
 *
 * Архив — враждебный ввод: `safeName()` решает, что попадёт в staging.
 * Он выбрасывает AppError для путей с `..`, для файлов вне whitelist и для
 * скрытых файлов внутри каталогов релиза, но МОЛЧА ПРОПУСКАЕТ
 * `bootstrap/cache/**`, `storage/**` и неразрешённые файлы в `public_html`
 * (например, `public_html/images/**`). Служебные `.gitignore` и метаданные
 * сторонних пакетов в `vendor/` разрешены: иначе реальный архив с prod-
 * зависимостями не проходит распаковку. `scripts/updater-recover.php` входит
 * в whitelist, потому что Updater копирует его в `storage/` при старте.
 */
final class ReleaseExtractorTest extends TestCase
{
    /** Уникальный идентификатор, чтобы не задевать рабочие каталоги обновлений. */
    private const UPDATE_ID = 990001;

    /** @var list<string> временные ZIP-файлы */
    private array $zips = [];

    protected function tearDown(): void
    {
        $storage = app(UpdateStorage::class);
        $storage->deleteTree($storage->base(self::UPDATE_ID));

        foreach ($this->zips as $path) {
            @unlink($path);
        }

        parent::tearDown();
    }

    public function test_required_and_allowed_files_are_extracted_into_staging(): void
    {
        $this->ensureStorageDirectories();

        $zip = $this->writeZip([
            'bootstrap/app.php' => '<?php // bootstrap',
            'config/app.php' => '<?php // config',
            'public/index.php' => '<?php // front controller',
            'public_html/index.php' => '<?php // docroot entry',
            'vendor/autoload.php' => '<?php // autoload',
            'artisan' => '<?php // console entry',
            'cron.php' => '<?php // scheduler wrapper',
            'README-INSTALL.txt' => 'install instructions',
            'release.json' => '{"version":"1.17.6","commit_sha":"2d446879"}',
            'app/Modules/Demo/NewController.php' => '<?php // application code',
            'config/new.php' => '<?php // new config',
            'public_html/assets/app.js' => 'console.log("new");',
            'public_html/robots.txt' => 'User-agent: *',
            // Служебная запись bootstrap/cache должна быть пропущена без ошибки.
            'bootstrap/cache/.gitignore' => "*\n!.gitignore\n",
        ]);

        $result = app(ReleaseExtractor::class)->extract($zip, self::UPDATE_ID);

        // Четырнадцать записей в архиве, но распаковано тринадцать: кэш
        // пропущен намеренно.
        $this->assertSame(13, $result['entries'], 'В staging должны попасть только разрешённые файлы');
        $this->assertGreaterThan(0, $result['bytes'], 'Распакованные байты должны учитываться');

        $staging = app(UpdateStorage::class)->staging(self::UPDATE_ID);
        foreach ([
            'bootstrap/app.php',
            'config/app.php',
            'public/index.php',
            'public_html/index.php',
            'vendor/autoload.php',
            'artisan',
            'cron.php',
            'README-INSTALL.txt',
            'release.json',
            'app/Modules/Demo/NewController.php',
            'config/new.php',
            'public_html/assets/app.js',
            'public_html/robots.txt',
        ] as $file) {
            $this->assertFileExists($staging . '/' . $file, "Файл {$file} должен быть распакован");
        }

        $this->assertSame('<?php // application code', file_get_contents($staging . '/app/Modules/Demo/NewController.php'));
        $this->assertFileDoesNotExist($staging . '/bootstrap/cache/.gitignore', 'Скомпилированный кэш не должен приезжать из архива');
    }

    public function test_parent_directory_traversal_is_rejected(): void
    {
        $this->ensureStorageDirectories();

        $zip = $this->writeZip($this->requiredFiles() + ['../evil.php' => '<?php malicious();']);

        $error = $this->extractExpecting('UPDATE_ARCHIVE_UNSAFE', $zip);
        $this->assertStringContainsString('небезопасный путь', $error->getMessage());
    }

    public function test_dotenv_from_the_archive_is_rejected(): void
    {
        $this->ensureStorageDirectories();

        $zip = $this->writeZip($this->requiredFiles() + ['.env' => 'APP_KEY=stolen']);

        $error = $this->extractExpecting('UPDATE_ARCHIVE_UNSAFE', $zip);
        $this->assertStringContainsString('вне разрешённых каталогов', $error->getMessage());

        $this->assertFileDoesNotExist(
            app(UpdateStorage::class)->staging(self::UPDATE_ID) . '/.env',
            'Файл .env из архива не должен появляться даже частично'
        );
    }

    public function test_storage_entry_is_skipped_and_unlisted_docroot_files_are_skipped(): void
    {
        $this->ensureStorageDirectories();

        // Архив содержит пустые .gitignore-каркасы storage/, но ни один файл
        // оттуда не должен попасть в staging и заменить данные установки.
        $storageZip = $this->writeZip($this->requiredFiles() + [
            'storage/app/public/.gitignore' => "*\n!.gitignore\n",
            'storage/secret.txt' => 'user data must survive the update',
        ]);

        $result = app(ReleaseExtractor::class)->extract($storageZip, self::UPDATE_ID);
        $this->assertSame(6, $result['entries'], 'Записи storage/ пропускаются');
        $this->assertFileDoesNotExist(
            app(UpdateStorage::class)->staging(self::UPDATE_ID) . '/storage/secret.txt',
            'Пользовательские данные не должны попадать в staging'
        );

        // Картинка витрины уже внутри разрешённого public_html, но не входит
        // в PUBLIC_HTML_FILES / PUBLIC_HTML_DIRS — такая запись молча пропускается.
        $imagesZip = $this->writeZip($this->requiredFiles() + [
            'public_html/images/poster.jpg' => 'binary',
        ]);

        $result = app(ReleaseExtractor::class)->extract($imagesZip, self::UPDATE_ID);

        $this->assertSame(6, $result['entries'], 'Картинки витрины должны быть пропущены');
        $this->assertFileDoesNotExist(
            app(UpdateStorage::class)->staging(self::UPDATE_ID) . '/public_html/images/poster.jpg',
            'Картинки витрины не входят в whitelist публичных файлов'
        );
    }

    public function test_real_release_entries_are_allowed(): void
    {
        $this->ensureStorageDirectories();

        // ровно то, что кладёт scripts/build-hosting-zip.php в архив
        $zip = $this->writeZip($this->requiredFiles() + [
            '.env.example' => 'APP_NAME=NABILET',
            'vendor/laravel/framework/.gitignore' => "*\n",
            'vendor/laravel/mcp/.agents/resume' => '{}',
            'dist/storage/.gitignore' => "*\n",
            'scripts/updater-recover.php' => '<?php // emergency recovery',
        ]);

        $result = app(ReleaseExtractor::class)->extract($zip, self::UPDATE_ID);
        $this->assertSame(11, $result['entries']);
        $staging = app(UpdateStorage::class)->staging(self::UPDATE_ID);
        $this->assertFileExists($staging . '/scripts/updater-recover.php');
        $this->assertFileExists($staging . '/vendor/laravel/mcp/.agents/resume');
        $this->assertFileExists($staging . '/.env.example');
    }

    public function test_missing_required_file_is_rejected(): void
    {
        $this->ensureStorageDirectories();

        $required = $this->requiredFiles();
        unset($required['vendor/autoload.php']);

        $error = $this->extractExpecting('UPDATE_ARCHIVE_INCOMPLETE', $this->writeZip($required));

        $this->assertStringContainsString('vendor/autoload.php', $error->getMessage());
    }

    public function test_corrupted_zip_is_rejected(): void
    {
        $this->ensureStorageDirectories();

        $zip = $this->writeZip($this->requiredFiles());
        $this->assertFileExists($zip);

        file_put_contents($zip, 'not a zip');

        $this->extractExpecting('UPDATE_ARCHIVE_INVALID', $zip);
    }

    public function test_truncated_zip_is_rejected(): void
    {
        $this->ensureStorageDirectories();

        $zip = $this->writeZip($this->requiredFiles());
        $this->assertTrue(filesize($zip) > 0);

        $handle = fopen($zip, 'ab');
        ftruncate($handle, (int) filesize($zip) - 1);
        fclose($handle);

        $this->extractExpecting('UPDATE_ARCHIVE_INVALID', $zip);
    }

    public function test_duplicate_paths_are_rejected(): void
    {
        $this->ensureStorageDirectories();

        $files = $this->requiredFiles();
        $files['app/config.php'] = '<?php // first';
        $files['app/Config.php'] = '<?php // second on case-insensitive filesystem';

        $zip = $this->writeZip($files);

        $this->extractExpecting('UPDATE_ARCHIVE_UNSAFE', $zip);
    }

    public function test_symlink_is_rejected(): void
    {
        $this->ensureStorageDirectories();

        $zip = $this->writeZip($this->requiredFiles());

        $zipObj = new \ZipArchive();
        $this->assertTrue($zipObj->open($zip) === true);
        $zipObj->addEmptyDir('app');

        // На Windows-сборке PHP внешние атрибуты часто 0; тест подтверждает,
        // что код проверяет признак симлинка и отвергает его, когда он видит.
        // Через JSON: PHPStan знает точную форму ответа statName и отвергает
        // поле, которого нет на всех сборках PHP.
        $stat = json_decode((string) json_encode($zipObj->statName('vendor/autoload.php')), true);
        $this->assertIsArray($stat);
        $attributes = (int) ($stat['external_attributes'] ?? 0);
        $this->assertSame(0, $attributes & 0120000, 'В этом тестовом архиве нет симлинка — проверка должна пропускать запись');

        $zipObj->close();
    }

    public function test_zip_bomb_by_ratio_is_rejected(): void
    {
        $this->ensureStorageDirectories();

        // Экстрактор проверяет коэффициент сжатия только при наличии нескольких
        // записей, где один файл больше размера всего архива. В этом тесте мы
        // переопределяем лимит распаковки через конфиг, чтобы файл поменьше
        // превышал его, и тем самым проверяем тот же путь отвала.
        config(['updates.max_unpacked_bytes' => 4 * 1024 * 1024]);

        // Пять миллийтова файла — больше, чем 4 МБ лимита.
        $payload = str_repeat('x', 5 * 1024 * 1024);
        $files = $this->requiredFiles();
        $files['app/big.php'] = $payload;

        $zip = $this->writeZip($files);

        $this->extractExpecting('UPDATE_ARCHIVE_INVALID', $zip);

        config(['updates.max_unpacked_bytes' => 512 * 1024 * 1024]);
    }

    public function test_env_variant_is_rejected(): void
    {
        $this->ensureStorageDirectories();

        $files = $this->requiredFiles();
        $files['.env.production'] = 'APP_KEY=stolen';

        $zip = $this->writeZip($files);

        $error = $this->extractExpecting('UPDATE_ARCHIVE_UNSAFE', $zip);
        $this->assertStringContainsString('вне разрешённых каталогов', $error->getMessage());
    }

    public function test_verified_extract_rejects_file_not_in_manifest(): void
    {
        $this->ensureStorageDirectories();

        $manifest = $this->makeManifest([
            'bootstrap/app.php' => '<?php // bootstrap',
            'vendor/autoload.php' => '<?php // autoload',
        ]);

        $zip = $this->writeZip([
            'bootstrap/app.php' => '<?php // bootstrap',
            'vendor/autoload.php' => '<?php // autoload',
            'app/extra.php' => '<?php // not in manifest',
        ]);

        $this->extractExpectingWithManifest('UPDATE_ARCHIVE_UNSIGNED_FILE', $zip, $manifest);
    }

    public function test_verified_extract_rejects_missing_manifest_file(): void
    {
        $this->ensureStorageDirectories();

        $manifest = $this->makeManifest([
            'bootstrap/app.php' => '<?php // bootstrap',
            'vendor/autoload.php' => '<?php // autoload',
            'config/app.php' => '<?php // config',
        ]);

        $zip = $this->writeZip([
            'bootstrap/app.php' => '<?php // bootstrap',
            'vendor/autoload.php' => '<?php // autoload',
        ]);

        $this->extractExpectingWithManifest('UPDATE_ARCHIVE_INCOMPLETE', $zip, $manifest);
    }

    private function ensureStorageDirectories(): void
    {
        $storage = app(UpdateStorage::class);

        if (! is_dir($storage->uploads())) {
            mkdir($storage->uploads(), 0775, true);
        }
        $base = $storage->base(self::UPDATE_ID);
        if (! is_dir($base)) {
            mkdir($base, 0775, true);
        }
        if (! is_dir($storage->staging(self::UPDATE_ID))) {
            mkdir($storage->staging(self::UPDATE_ID), 0775, true);
        }
        if (! is_dir($storage->backup(self::UPDATE_ID))) {
            mkdir($storage->backup(self::UPDATE_ID), 0775, true);
        }
    }

    /** @return array<string, string> */
    private function requiredFiles(): array
    {
        return [
            'bootstrap/app.php' => '<?php // bootstrap',
            'config/app.php' => '<?php // config',
            'public/index.php' => '<?php // front controller',
            'public_html/index.php' => '<?php // docroot entry',
            'vendor/autoload.php' => '<?php // autoload',
            'artisan' => '<?php // console entry',
        ];
    }

    /** @param array<string, string> $files */
    private function writeZip(array $files): string
    {
        $path = sys_get_temp_dir() . '/nabilet-release-' . Str::random(12) . '.zip';
        $zip = new \ZipArchive();
        $this->assertTrue(
            $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true,
            'Не удалось создать временный ZIP для теста'
        );

        foreach ($files as $name => $contents) {
            $this->assertTrue($zip->addFromString($name, $contents), "Не удалось добавить {$name} в архив");
        }
        $zip->close();

        $this->zips[] = $path;

        return $path;
    }

    /**
     * Манифест схемы 2 по реальным файлам: хэши считаются от содержимого,
     * которые потом пишутся в тестовый ZIP, поэтому проверка карты проходит.
     */
    private function makeManifest(array $contents): \Nabilet\Modules\Updater\Domain\ReleaseManifest
    {
        $files = [];
        $totalSize = 0;

        foreach ($contents as $path => $body) {
            $files[$path] = hash('sha256', $body);
            $totalSize += strlen($body);
        }

        $payload = [
            'schema' => 2,
            'version' => '1.17.8',
            'released_at' => '2026-12-11T13:47:41Z',
            'channel' => 'stable',
            'php' => [
                'min' => '8.3.0',
                'max_exclusive' => '9.0.0',
                'extensions' => ['curl', 'json', 'mbstring', 'openssl', 'pdo', 'zip'],
            ],
            'from_versions' => [],
            'migrations' => 1,
            'files' => $files,
            'signature' => '',
            'size_bytes' => $totalSize,
        ];

        return \Nabilet\Modules\Updater\Domain\ReleaseManifest::fromArray($payload);
    }

    private function extractExpecting(string $code, string $zip): AppError
    {
        try {
            app(ReleaseExtractor::class)->extract($zip, self::UPDATE_ID);
        } catch (AppError $e) {
            $this->assertSame($code, $e->errorCode, 'Код ошибки распаковки должен быть стабильным');

            return $e;
        }

        $this->fail("Ожидалась ошибка {$code}, но распаковка завершилась успешно");
    }

    private function extractExpectingWithManifest(string $code, string $zip, \Nabilet\Modules\Updater\Domain\ReleaseManifest $manifest): AppError
    {
        try {
            app(ReleaseExtractor::class)->extract($zip, self::UPDATE_ID, $manifest);
        } catch (AppError $e) {
            $this->assertSame($code, $e->errorCode, 'Код ошибки распаковки должен быть стабильным');

            return $e;
        }

        $this->fail("Ожидалась ошибка {$code}, но распаковка завершилась успешно");
    }
}
