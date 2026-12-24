<?php

declare(strict_types=1);

namespace Nabilet\Modules\Updater\Domain;

/**
 * Подписанное описание релиза. Чистый домен, никаких Illuminate и I/O.
 *
 * Стабильная версия продукта (`version` = SemVer из config/nabilet.php) и
 * идентификатор тестовой/разработческой сборки РАЗДЕЛЕНЫ:
 *   - `channel=stable`: `version` растёт с каждым релизом, `build_number=0`,
 *     канонические байты `NABILET-UPDATE-V1` / `schema=1` (не изменены — все
 *     ранее подписанные стабильные манифесты остаются действительными);
 *   - `channel=staging`: `version` остаётся базовой стабильной версией продукта,
 *     а сборки различаются монотонным `build_number` и `commit_sha`. Канонические
 *     байты `NABILET-UPDATE-V2` / `schema=2` ВКЛЮЧАЮТ `build_number`, `commit_sha`
 *     и `base_version`, поэтому подпись связывает сборку с конкретным коммитом и
 *     номером, а повторное накатывание или откат на более старую сборку
 *     математически невозможны без приватного ключа.
 *
 * Канонические байты собираются здесь и в сборщике `scripts/build-hosting-zip.php`
 * и проверяются в `tools/verify-release-artifact.php` по одному и тому же правилу:
 * префикс, затем `key=value` в этой же последовательности, без завершающего
 * перевода строки, в UTF-8. Любая правка порядка ломает старые подписи — это
 * сделано намеренно: формат меняется только вместе с префиксом/схемой.
 */
final class ReleaseManifest
{
    public const PREFIX = 'NABILET-UPDATE-V1';

    public const PREFIX_DEV = 'NABILET-UPDATE-V2';

    public const CHANNEL_STABLE = 'stable';

    public const CHANNEL_STAGING = 'staging';

    /** @param list<string> $extensions @param list<string> $fromVersions */
    public function __construct(
        public readonly string $version,
        public readonly string $releasedAt,
        public readonly string $channel,
        public readonly string $artifact,
        public readonly string $sha256,
        public readonly int $sizeBytes,
        public readonly string $phpMin,
        public readonly string $phpMax,
        public readonly array $extensions,
        public readonly array $fromVersions,
        public readonly int $migrations,
        public readonly string $signature,
        /**
         * Commit recorded by the builder. For V1 (stable) it is not part of the
         * signed canonical bytes because the archive's own `release.json` carries
         * it and the archive hash is signed; equality is checked after staging.
         * For V2 (staging) it IS part of the signed canonical bytes.
         */
        public readonly string $commit = '',
        /** Монотонный номер тестовой сборки: 0 для stable, >0 для staging. */
        public readonly int $buildNumber = 0,
        /** Базовая стабильная версия продукта, на которой собрана тестовая сборка. */
        public readonly string $baseVersion = '',
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $version = self::stringField($data, 'version');
        if (preg_match('/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$/', $version) !== 1) {
            throw new \InvalidArgumentException('Некорректная версия релиза.');
        }

        $sha = strtolower(self::stringField($data, 'sha256'));
        if (preg_match('/^[a-f0-9]{64}$/', $sha) !== 1) {
            throw new \InvalidArgumentException('Некорректный SHA-256 релиза.');
        }

        $artifact = self::stringField($data, 'artifact');
        if ($artifact !== basename($artifact) || preg_match('/^[A-Za-z0-9._-]+$/', $artifact) !== 1) {
            throw new \InvalidArgumentException('Некорректное имя архива релиза.');
        }

        $php = $data['php'] ?? null;
        if (! is_array($php)) {
            throw new \InvalidArgumentException('В манифесте нет требований к PHP.');
        }

        $channel = self::stringField($data, 'channel');
        if ($channel !== self::CHANNEL_STABLE && $channel !== self::CHANNEL_STAGING) {
            throw new \InvalidArgumentException('Недопустимый канал обновления.');
        }

        $buildNumber = self::intField($data, 'build_number', 0);
        if ($buildNumber < 0) {
            throw new \InvalidArgumentException('Номер сборки не может быть отрицательным.');
        }

        $baseVersion = isset($data['base_version']) && is_string($data['base_version']) && trim($data['base_version']) !== ''
            ? trim($data['base_version'])
            : $version;
        if (preg_match('/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$/', $baseVersion) !== 1) {
            throw new \InvalidArgumentException('Некорректная базовая версия сборки.');
        }

        $commit = self::commitField($data['commit_sha'] ?? null);

        if ($channel === self::CHANNEL_STAGING) {
            if ($buildNumber < 1) {
                throw new \InvalidArgumentException('Сборка staging обязана иметь положительный build_number.');
            }
            // V2 подписывает commit_sha: он обязан быть полным 40-символьным SHA.
            if (preg_match('/^[a-f0-9]{40}$/', $commit) !== 1) {
                throw new \InvalidArgumentException('Сборка staging обязана иметь полный commit_sha (40 hex).');
            }
            if ($version !== $baseVersion) {
                throw new \InvalidArgumentException('Версия тестовой сборки должна совпадать с базовой версией продукта.');
            }
        } elseif ($buildNumber !== 0) {
            throw new \InvalidArgumentException('Стабильный релиз не может иметь номер тестовой сборки.');
        }

        $extensions = self::stringList($php['extensions'] ?? null, 'extensions');
        sort($extensions, SORT_STRING);

        return new self(
            $version,
            self::stringField($data, 'released_at'),
            $channel,
            $artifact,
            $sha,
            self::intField($data, 'size_bytes'),
            self::stringField($php, 'min'),
            self::stringField($php, 'max_exclusive'),
            $extensions,
            self::stringList($data['from_versions'] ?? [], 'from_versions'),
            self::intField($data, 'migrations'),
            isset($data['signature']) && is_string($data['signature']) ? $data['signature'] : '',
            $commit,
            $buildNumber,
            $baseVersion,
        );
    }

    /** Канонические байты, которые подписывает сборщик и проверяет клиент. */
    public function canonical(): string
    {
        if ($this->channel === self::CHANNEL_STAGING) {
            return implode("\n", [
                self::PREFIX_DEV,
                'schema=2',
                'version=' . $this->version,
                'base_version=' . $this->baseVersion,
                'build_number=' . $this->buildNumber,
                'commit_sha=' . $this->commit,
                'released_at=' . $this->releasedAt,
                'channel=' . $this->channel,
                'artifact=' . $this->artifact,
                'sha256=' . $this->sha256,
                'size_bytes=' . $this->sizeBytes,
                'php_min=' . $this->phpMin,
                'php_max=' . $this->phpMax,
                'extensions=' . implode(',', $this->extensions),
                'from_versions=' . implode(',', $this->fromVersions),
                'migrations=' . $this->migrations,
            ]);
        }

        return implode("\n", [
            self::PREFIX,
            'schema=1',
            'version=' . $this->version,
            'released_at=' . $this->releasedAt,
            'channel=' . $this->channel,
            'artifact=' . $this->artifact,
            'sha256=' . $this->sha256,
            'size_bytes=' . $this->sizeBytes,
            'php_min=' . $this->phpMin,
            'php_max=' . $this->phpMax,
            'extensions=' . implode(',', $this->extensions),
            'from_versions=' . implode(',', $this->fromVersions),
            'migrations=' . $this->migrations,
        ]);
    }

    /**
     * Может ли этот релиз быть обновлением с $currentVersion.
     *
     * Пустой `from_versions` означает «любая более старая версия»: сборщик без
     * переменной окружения не знает историю, но даунгрейд всё равно запрещён.
     * Для стабильного канала поведение не изменено; для staging используется
     * `appliesToBuild()` с полной идентичностью сборки.
     */
    public function appliesTo(string $currentVersion): bool
    {
        if ($this->channel === self::CHANNEL_STAGING) {
            return $this->appliesToBuild($currentVersion, 0, self::CHANNEL_STABLE, '');
        }

        if (version_compare($this->version, $currentVersion, '<=')) {
            return false;
        }

        if ($this->fromVersions === []) {
            return true;
        }

        return in_array($currentVersion, $this->fromVersions, true);
    }

    /**
     * Применимость с учётом идентичности установленной сборки.
     *
     * Stable: только на более новую версию продукта (неизменное правило).
     * Staging: только в рамках той же базовой версии продукта и только на
     * строго больший build_number (монотонность = защита от отката и повторной
     * установки той же сборки). Сборка staging не может «перепрыгнуть» на другую
     * версию продукта или быть применена повторно с тем же номером.
     */
    public function appliesToBuild(
        string $currentVersion,
        int $currentBuildNumber,
        string $currentChannel,
        string $currentCommit,
    ): bool {
        if ($this->channel === self::CHANNEL_STABLE) {
            return $this->appliesTo($currentVersion);
        }

        // Базовая версия продукта не меняется при обновлении тестовых сборок.
        if (! hash_equals($this->version, $currentVersion)) {
            return false;
        }
        // Нельзя откатить или повторно установить ту же сборку.
        if ($this->buildNumber <= $currentBuildNumber) {
            return false;
        }
        // Запрещено накатывать сборку поверх другой ветки сборок того же канала
        // с чужим коммитом при равном или большем номере (дополнительный барьер).
        if ($currentChannel === self::CHANNEL_STAGING
            && $currentCommit !== ''
            && hash_equals($this->commit, $currentCommit)) {
            return false;
        }
        if ($this->fromVersions !== [] && ! in_array($currentVersion, $this->fromVersions, true)) {
            return false;
        }

        return true;
    }

    public function isDevelopment(): bool
    {
        return $this->channel === self::CHANNEL_STAGING || $this->buildNumber > 0;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $out = [
            'version' => $this->version,
            'released_at' => $this->releasedAt,
            'channel' => $this->channel,
            'artifact' => $this->artifact,
            'sha256' => $this->sha256,
            'size_bytes' => $this->sizeBytes,
            'php' => [
                'min' => $this->phpMin,
                'max_exclusive' => $this->phpMax,
                'extensions' => $this->extensions,
            ],
            'from_versions' => $this->fromVersions,
            'migrations' => $this->migrations,
            'commit_sha' => $this->commit,
        ];
        if ($this->isDevelopment()) {
            $out['build_number'] = $this->buildNumber;
            $out['base_version'] = $this->baseVersion !== '' ? $this->baseVersion : $this->version;
        }

        return $out;
    }

    /** @param array<string, mixed> $data */
    private static function stringField(array $data, string $key): string
    {
        $value = $data[$key] ?? null;
        if (! is_string($value) || trim($value) === '') {
            throw new \InvalidArgumentException(sprintf('В манифесте отсутствует поле %s.', $key));
        }

        return trim($value);
    }

    /** @param array<string, mixed> $data */
    private static function intField(array $data, string $key, ?int $default = null): int
    {
        $value = $data[$key] ?? null;
        if ($value === null && $default !== null) {
            return $default;
        }
        if (! is_int($value) && ! (is_string($value) && ctype_digit($value))) {
            throw new \InvalidArgumentException(sprintf('Поле %s манифеста должно быть числом.', $key));
        }

        return (int) $value;
    }

    private static function commitField(mixed $value): string
    {
        if (! is_string($value)) {
            return '';
        }
        $commit = strtolower(trim($value));

        return preg_match('/^[a-f0-9]{7,64}$/', $commit) === 1 ? $commit : '';
    }

    /** @return list<string> */
    private static function stringList(mixed $value, string $key): array
    {
        if (! is_array($value)) {
            throw new \InvalidArgumentException(sprintf('Поле %s манифеста должно быть списком.', $key));
        }

        $out = [];
        foreach ($value as $item) {
            if (! is_string($item) || trim($item) === '') {
                throw new \InvalidArgumentException(sprintf('Поле %s содержит пустую запись.', $key));
            }
            $out[] = trim($item);
        }

        return $out;
    }
}
