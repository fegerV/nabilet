<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Сборка настоящего пакета обновления для тестов API.
 *
 * Пакет самодостаточен: `manifest.json` лежит ВНУТРИ архива, рядом с картой
 * SHA-256 всех файлов и `release.json`. Именно такой архив принимает админка,
 * поэтому тесты загрузки проверяют реальный путь, а не подделку из строки.
 */
trait BuildsUpdatePackage
{
    /** @var list<string> */
    private array $packageFiles = [];

    /**
     * @return array{0: string, 1: string} приватный и публичный ключ в PEM
     */
    protected function newSigningKeys(): array
    {
        $conf = sys_get_temp_dir() . '/nabilet-openssl-' . bin2hex(random_bytes(6)) . '.cnf';
        file_put_contents($conf, "[req]\ndistinguished_name = dn\n[dn]\n[openssl_init]\n");

        $key = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'config' => $conf,
        ]);
        $this->assertNotFalse($key);

        $private = '';
        $this->assertTrue(openssl_pkey_export($key, $private, null, ['config' => $conf]));
        $details = openssl_pkey_get_details($key);
        $this->assertIsArray($details);
        @unlink($conf);

        return [$private, (string) $details['key']];
    }

    /** Путь к временному ZIP пакета обновления указанной версии. */
    protected function makeUpdatePackage(string $version, ?string $privateKey = null, string $commit = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'): string
    {
        $files = [
            'release.json' => (string) json_encode(['version' => $version, 'commit_sha' => $commit], JSON_UNESCAPED_SLASHES),
            'app/Modules/Updater/PackageProbe.php' => "<?php // {$version}\n",
            'config/nabilet.php' => "<?php\nreturn ['version' => '{$version}'];\n",
            'public_html/index.php' => "<?php // {$version}\n",
            'vendor/autoload.php' => "<?php // {$version}\n",
        ];

        $hashes = [];
        foreach ($files as $name => $contents) {
            $hashes[$name] = hash('sha256', $contents);
        }

        $payload = [
            'schema' => 2,
            'version' => $version,
            'released_at' => '2026-12-13T10:00:00Z',
            'channel' => 'stable',
            'php' => ['min' => '8.3.0', 'max_exclusive' => '9.0.0', 'extensions' => ['zip', 'openssl']],
            'from_versions' => ['1.17.8'],
            'migrations' => 0,
            'commit_sha' => $commit,
            'description' => 'Тестовый пакет обновления',
            'files' => $hashes,
            'signature' => '',
        ];

        if ($privateKey !== null && $privateKey !== '') {
            $manifest = \Nabilet\Modules\Updater\Domain\ReleaseManifest::fromArray($payload);
            $key = openssl_pkey_get_private($privateKey);
            $this->assertNotFalse($key);
            $signature = '';
            $this->assertTrue(openssl_sign($manifest->canonical(), $signature, $key, OPENSSL_ALGO_SHA256));
            $payload['signature'] = base64_encode($signature);
        }

        $files['manifest.json'] = (string) json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        $path = sys_get_temp_dir() . '/nabilet-update-package-' . bin2hex(random_bytes(6)) . '.zip';
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true);
        foreach ($files as $name => $contents) {
            $this->assertTrue($zip->addFromString($name, $contents), 'Не удалось добавить ' . $name);
        }
        $zip->close();
        $this->packageFiles[] = $path;

        return $path;
    }

    protected function forgetPackages(): void
    {
        foreach ($this->packageFiles as $path) {
            @unlink($path);
        }
        $this->packageFiles = [];
    }
}
