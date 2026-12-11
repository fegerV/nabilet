<?php

declare(strict_types=1);

namespace Nabilet\Modules\Backups\Services;

use Illuminate\Support\Str;
use Nabilet\Core\Support\Sha256Hex;

/**
 * Версионируемый манифест резервной копии Nabilet.
 *
 * Пишется в каждый «нативный» архив (`full_*`, `files_*`) как `manifest.json`.
 * Читается при проверке и восстановлении, чтобы отличить полную копию от
 * частичной, оценить совместимость версий и не объявлять легас-архив
 * полноценной копией при отсутствии необходимых компонентов.
 *
 * Формат мягко обратно совместим: сервисы не отказываются от чтения старых
 * архивов без манифеста — они тогда полагаются на соглашение об именах и
 * структуру (`database.sql`, `storage_public/`).
 */
final class BackupManifest
{
    public const FORMAT_VERSION = 1;
    public const FILE = 'manifest.json';

    /** @param array<string, mixed> $extra */
    public function __construct(
        public readonly string $type,
        public readonly string $createdAt,
        public readonly array $extra = [],
    ) {
    }

    /**
     * Собрать манифест для текущей установки.
     */
    public static function build(string $type): self
    {
        return new self(
            $type,
            gmdate('Y-m-d\TH:i:s\Z'),
            [
                'installation_id' => (string) config('nabilet.installation_id', ''),
                'app_version' => (string) config('nabilet.version', '0.0.0'),
                'schema_version' => (int) config('nabilet.schema_version', 0),
                'app_url' => (string) config('app.url', ''),
                'includes' => self::includesFor($type),
                'excludes' => ['bootstrap/cache', 'storage/framework/cache', 'storage/framework/sessions', 'storage/logs', 'node_modules', '.git', 'vendor', 'releases'],
                'php' => PHP_VERSION,
            ],
        );
    }

    /** @return array{type: string, version: int, created_at: string, data: array<string, mixed>}|null */
    public static function fromJson(?string $raw): ?array
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }
        $data = json_decode($raw, true);
        if (! is_array($data) || ! in_array(($data['type'] ?? ''), ['full', 'files', 'database'], true)) {
            return null;
        }

        return [
            'type' => (string) $data['type'],
            'version' => (int) ($data['format_version'] ?? 0),
            'created_at' => (string) ($data['created_at'] ?? ''),
            'data' => $data,
        ];
    }

    public function toJson(): string
    {
        return (string) json_encode(
            ['format_version' => self::FORMAT_VERSION] + $this->extra + [
                'type' => $this->type,
                'created_at' => $this->createdAt,
            ],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }

    /** @return list<string> */
    private static function includesFor(string $type): array
    {
        return match ($type) {
            'database' => ['database.sql'],
            'files' => ['storage_public'],
            default => ['database.sql', 'storage_public'],
        };
    }

    /**
     * Идентификатор установки: стабильный UUID, порождаемый из APP_KEY.
     * Используется, чтобы не трясти базу при каждом создании архива.
     */
    public static function installationId(): string
    {
        $key = (string) config('app.key', '');
        if ($key === '') {
            return Str::slug((string) config('app.url', 'unknown'), '_');
        }

        return substr(Sha256Hex::of($key), 0, 16);
    }
}
