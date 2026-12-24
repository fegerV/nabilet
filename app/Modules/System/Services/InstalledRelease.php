<?php

declare(strict_types=1);

namespace Nabilet\Modules\System\Services;

/**
 * Build identity of the code that is physically installed.
 *
 * `release.json` travels inside every release archive and is swapped together
 * with the code. Reading it (instead of trusting only `config/nabilet.php`)
 * lets the updater prove that the web runtime actually serves the bytes that
 * were verified against the signed manifest, including the commit SHA.
 *
 * The file is optional for legacy archives: when it is absent the version
 * falls back to config and the commit stays empty, which makes the stricter
 * checks explicitly "unknown" rather than silently passing.
 */
final class InstalledRelease
{
    public const FILE = 'release.json';

    /**
     * Update-safe archives carry the identity under config/ instead of the
     * root: updaters up to 1.17.2 reject unknown root files and would refuse
     * the whole archive. Both locations are valid.
     */
    public const FALLBACK_FILE = 'config/release.json';

    /** @return array{version: string, commit: string, build_date: string, channel: string, build_number: int} */
    public function identity(?string $root = null): array
    {
        $dir = rtrim($root ?? base_path(), '/\\');

        $read = $this->read($dir);
        if ($read !== null) {
            return $read;
        }

        return [
            'version' => (string) config('nabilet.version', '0.0.0'),
            'commit' => '',
            'build_date' => '',
            'channel' => (string) config('updates.channel', 'stable'),
            'build_number' => 0,
        ];
    }

    /**
     * Единственная точка проверки «можно ли применить манифест к установленной
     * сборке». Учитывает не только версию продукта, но и номер тестовой сборки,
     * канал и commit — это защищает staging от отката и повторной установки.
     */
    public function accepts(\Nabilet\Modules\Updater\Domain\ReleaseManifest $manifest): bool
    {
        $current = $this->identity();

        return $manifest->appliesToBuild(
            $current['version'],
            $current['build_number'],
            $current['channel'],
            $current['commit'],
        );
    }

    /** @return array{version: string, commit: string, build_date: string, channel: string, build_number: int}|null */
    public function read(string $dir): ?array
    {
        // После обновления поверх полной установки могут остаться ОБА файла:
        // корневой от старой версии и config/ от новой. Чтобы устаревший
        // корневой release.json не перекрывал свежий, при наличии config/
        // используем именно его. Иначе — корневой (полная установка).
        foreach ([self::FALLBACK_FILE, self::FILE] as $relative) {
            $parsed = $this->parseFile($dir . '/' . $relative);
            if ($parsed !== null) {
                return $parsed;
            }
        }

        return null;
    }

    /** @return array{version: string, commit: string, build_date: string, channel: string, build_number: int}|null */
    private function parseFile(string $path): ?array
    {
        if (! is_file($path)) {
            return null;
        }

        $raw = @file_get_contents($path);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($data)) {
            return null;
        }

        $version = is_string($data['version'] ?? null) ? trim($data['version']) : '';
        if (preg_match('/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$/', $version) !== 1) {
            return null;
        }

        $commit = is_string($data['commit_sha'] ?? null) ? strtolower(trim($data['commit_sha'])) : '';
        if (preg_match('/^[a-f0-9]{7,64}$/', $commit) !== 1) {
            $commit = '';
        }

        $buildNumber = 0;
        if (isset($data['build_number']) && (is_int($data['build_number']) || (is_string($data['build_number']) && ctype_digit($data['build_number'])))) {
            $buildNumber = max(0, (int) $data['build_number']);
        }
        $channel = is_string($data['channel'] ?? null) ? trim($data['channel']) : '';
        if ($channel === '' && $buildNumber > 0) {
            $channel = 'staging';
        }

        return [
            'version' => $version,
            'commit' => $commit,
            'build_date' => is_string($data['build_date'] ?? null) ? trim($data['build_date']) : '',
            'channel' => $channel,
            'build_number' => $buildNumber,
        ];
    }
}
