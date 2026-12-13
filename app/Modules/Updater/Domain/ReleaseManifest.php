<?php

declare(strict_types=1);

namespace Nabilet\Modules\Updater\Domain;

use Nabilet\Core\Support\Sha256Hex;

/**
 * Подписанное описание релиза. Чистый домен, никаких Illuminate и I/O.
 *
 * Поддерживаются два формата:
 *
 *  - schema 1 (внешний manifest.json рядом с архивом): подписывается SHA-256
 *    всего ZIP. Используется лентой обновлений; совместим со старыми сайтами.
 *  - schema 2 (manifest.json ВНУТРИ архива): подписывается канонический список
 *    хэшей файлов, сам манифест и подпись из хэширования исключены. Так один
 *    ZIP становится самодостаточным, а SHA-256 внешнего файла не нужно вводить
 *    вручную.
 *
 * Канонические байты собираются здесь и в `scripts/build-hosting-zip.php` по
 * одному и тому же правилу. Любая правка порядка ломает все старые подписи —
 * это сделано намеренно: формат меняется только вместе с префиксом.
 *
 * Зависимость — только `Core\Support\Sha256Hex` (владелец отпечатка). Скрипты,
 * которые подключают этот файл без Composer, обязаны подключить и его.
 */
final class ReleaseManifest
{
    public const PREFIX = 'NABILET-UPDATE-V1';
    public const PREFIX_V2 = 'NABILET-UPDATE-V2';

    /** Служебные записи, которые не входят в карту файлов. */
    private const NON_PAYLOAD = ['manifest.json', 'manifest.json.sig'];

    /**
     * @param  list<string>  $extensions
     * @param  list<string>  $fromVersions
     * @param  array<string, string>  $files  относительный путь => sha256
     */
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
         * Commit recorded by the builder. It is not part of the signed canonical
         * bytes because the archive's own `release.json` carries it and the
         * archive hash is signed; equality is checked after staging instead.
         */
        public readonly string $commit = '',
        public readonly int $schema = 1,
        public readonly array $files = [],
        public readonly string $changes = '',
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $schema = isset($data['schema']) && is_numeric($data['schema']) ? (int) $data['schema'] : 1;
        if (! in_array($schema, [1, 2], true)) {
            throw new \InvalidArgumentException('Неподдерживаемая схема манифеста релиза.');
        }

        $version = self::stringField($data, 'version');
        if (preg_match('/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$/', $version) !== 1) {
            throw new \InvalidArgumentException('Некорректная версия релиза.');
        }

        $php = $data['php'] ?? null;
        if (! is_array($php)) {
            throw new \InvalidArgumentException('В манифесте нет требований к PHP.');
        }
        $extensions = self::stringList($php['extensions'] ?? null, 'extensions');
        sort($extensions, SORT_STRING);

        $channel = self::stringField($data, 'channel');
        $releasedAt = self::stringField($data, 'released_at');
        $phpMin = self::stringField($php, 'min');
        $phpMax = self::stringField($php, 'max_exclusive');
        $fromVersions = self::stringList($data['from_versions'] ?? [], 'from_versions');
        $migrations = self::intField($data, 'migrations');
        $signature = isset($data['signature']) && is_string($data['signature']) ? $data['signature'] : '';
        $commit = self::commitField($data['commit_sha'] ?? null);

        if ($schema === 2) {
            $files = self::filesMap($data['files'] ?? null);
            if ($files === []) {
                throw new \InvalidArgumentException('В манифесте нет карты файлов релиза.');
            }
            $changes = isset($data['description']) && is_string($data['description'])
                ? $data['description']
                : (isset($data['changelog']) && is_string($data['changelog']) ? $data['changelog'] : '');
            $changes = trim($changes);

            $artifact = isset($data['artifact']) && is_string($data['artifact']) && trim($data['artifact']) !== ''
                ? trim($data['artifact'])
                : 'nabilet-update-' . $version . '.zip';
            if ($artifact !== basename($artifact) || preg_match('/^[A-Za-z0-9._-]+$/', $artifact) !== 1) {
                throw new \InvalidArgumentException('Некорректное имя архива релиза.');
            }

            $sha = isset($data['sha256']) && is_string($data['sha256']) ? strtolower(trim($data['sha256'])) : '';
            if ($sha !== '' && preg_match('/^[a-f0-9]{64}$/', $sha) !== 1) {
                throw new \InvalidArgumentException('Некорректный SHA-256 релиза.');
            }
            $size = isset($data['size_bytes']) && is_numeric($data['size_bytes']) ? (int) $data['size_bytes'] : 0;

            return new self(
                $version, $releasedAt, $channel, $artifact, $sha, $size,
                $phpMin, $phpMax, $extensions, $fromVersions, $migrations,
                $signature, $commit, 2, $files, $changes,
            );
        }

        $sha = strtolower(self::stringField($data, 'sha256'));
        if (preg_match('/^[a-f0-9]{64}$/', $sha) !== 1) {
            throw new \InvalidArgumentException('Некорректный SHA-256 релиза.');
        }

        $artifact = self::stringField($data, 'artifact');
        if ($artifact !== basename($artifact) || preg_match('/^[A-Za-z0-9._-]+$/', $artifact) !== 1) {
            throw new \InvalidArgumentException('Некорректное имя архива релиза.');
        }

        return new self(
            $version,
            $releasedAt,
            $channel,
            $artifact,
            $sha,
            self::intField($data, 'size_bytes'),
            $phpMin,
            $phpMax,
            $extensions,
            $fromVersions,
            $migrations,
            $signature,
            $commit,
            1,
            [],
            '',
        );
    }

    /** Канонические байты, которые подписывает сборщик и проверяет клиент. */
    public function canonical(): string
    {
        if ($this->schema === 2) {
            return implode("\n", [
                self::PREFIX_V2,
                'schema=2',
                'version=' . $this->version,
                'released_at=' . $this->releasedAt,
                'channel=' . $this->channel,
                'php_min=' . $this->phpMin,
                'php_max=' . $this->phpMax,
                'extensions=' . implode(',', $this->extensions),
                'from_versions=' . implode(',', $this->fromVersions),
                'migrations=' . $this->migrations,
                'files_digest=' . $this->filesDigest(),
                'changes_sha256=' . Sha256Hex::of($this->changes),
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
     * Дайджест карты файлов: sha256 от отсортированных строк `path\0hash`.
     * Подписывается вместо десятков тысяч отдельных строк — это те же данные,
     * но канонические байты остаются короткими.
     */
    public function filesDigest(): string
    {
        if ($this->files === []) {
            return '';
        }
        $files = $this->files;
        ksort($files, SORT_STRING);
        $context = hash_init('sha256');
        foreach ($files as $path => $hash) {
            hash_update($context, $path . "\0" . $hash . "\n");
        }

        return hash_final($context);
    }

    public function hasFiles(): bool
    {
        return $this->schema === 2 && $this->files !== [];
    }

    public function fileHash(string $path): ?string
    {
        return $this->files[$path] ?? null;
    }

    /**
     * Может ли этот релиз быть обновлением с $currentVersion.
     *
     * Пустой `from_versions` означает «любая более старая версия»: сборщик без
     * переменной окружения не знает историю, но даунгрейд всё равно запрещён.
     */
    public function appliesTo(string $currentVersion): bool
    {
        if (version_compare($this->version, $currentVersion, '<=')) {
            return false;
        }

        if ($this->fromVersions === []) {
            return true;
        }

        return in_array($currentVersion, $this->fromVersions, true);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $base = [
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

        if ($this->schema === 2) {
            $base['schema'] = 2;
            $base['files'] = $this->files;
            $base['description'] = $this->changes;
        }

        return $base;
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
    private static function intField(array $data, string $key): int
    {
        $value = $data[$key] ?? null;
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

    /**
     * @return array<string, string>
     */
    private static function filesMap(mixed $value): array
    {
        if (! is_array($value)) {
            throw new \InvalidArgumentException('Поле files манифеста должно быть объектом.');
        }

        $out = [];
        foreach ($value as $path => $hash) {
            if (! is_string($path) || ! is_string($hash)) {
                throw new \InvalidArgumentException('Поле files содержит некорректную запись.');
            }
            $path = str_replace('\\', '/', trim($path));
            if ($path === '' || str_starts_with($path, '/') || preg_match('~^[A-Za-z]:~', $path) === 1
                || preg_match('~(^|/)\.\.(/|$)~', $path) === 1 || str_contains($path, "\0")
                || in_array($path, self::NON_PAYLOAD, true)) {
                throw new \InvalidArgumentException('Карта файлов содержит небезопасный путь.');
            }
            $hash = strtolower(trim($hash));
            if (preg_match('/^[a-f0-9]{64}$/', $hash) !== 1) {
                throw new \InvalidArgumentException('Карта файлов содержит некорректный SHA-256.');
            }
            $out[$path] = $hash;
        }
        // Стабильный порядок: JSON-представление и подпись не должны зависеть
        // от порядка ключей во входном документе.
        ksort($out, SORT_STRING);

        return $out;
    }
}
