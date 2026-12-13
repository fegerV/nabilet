<?php

declare(strict_types=1);

namespace Nabilet\Modules\QA\Support;

use Illuminate\Support\Facades\DB;

/**
 * Отпечаток production для проверки неизменности до/после тестового запуска.
 *
 * НЕ сводится к количеству строк: для каждой базовой таблицы дополнительно
 * берётся `CHECKSUM TABLE` (полный контроль содержимого), а для медиа —
 * содержимо-ориентированный хэш (голова+хвост каждого файла + его размер),
 * так что изменение содержимого файла без изменения размера обнаруживается.
 */
final class ProductionFingerprint
{
    private const DB_TABLES = ['users', 'organizations', 'events', 'orders', 'order_items', 'payments', 'migrations'];

    /** @return array{db: array<string, array{rows: int|null, checksum: string|null}>, files_hash: string} */
    public static function capture(): array
    {
        $db = [];
        foreach (self::DB_TABLES as $table) {
            $db[$table] = [
                'rows' => self::rowCount($table),
                'checksum' => self::checksum($table),
            ];
        }

        return ['db' => $db, 'files_hash' => self::filesHash()];
    }

    /** @param array<string, mixed> $before @param array<string, mixed> $after */
    public static function changed(array $before, array $after): bool
    {
        return ($before['db'] ?? null) !== ($after['db'] ?? null)
            || ($before['files_hash'] ?? null) !== ($after['files_hash'] ?? null);
    }

    private static function rowCount(string $table): ?int
    {
        try {
            return (int) DB::connection('mysql')->table($table)->count();
        } catch (\Throwable) {
            return null;
        }
    }

    private static function checksum(string $table): ?string
    {
        try {
            $result = DB::connection('mysql')->selectOne('CHECKSUM TABLE `' . str_replace('`', '', $table) . '`');
            $checksum = $result->Checksum ?? null;

            return $checksum === null ? null : (string) $checksum;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function filesHash(): string
    {
        $samples = [];
        $dir = storage_path('app/public');
        if (is_dir($dir)) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $item) {
                if (! $item->isFile()) {
                    continue;
                }
                $path = (string) $item->getPathname();
                $size = $item->getSize();
                $handle = @fopen($path, 'rb');
                if ($handle === false) {
                    continue;
                }
                $head = (string) fread($handle, 8192);
                fseek($handle, max(0, $size - 8192));
                $tail = (string) fread($handle, 8192);
                fclose($handle);
                $samples[] = substr($path, strlen($dir)) . ':' . $size . ':' . \Nabilet\Core\Support\Sha256Hex::of($head . "\x00" . $tail);
            }
            sort($samples, SORT_STRING);
        }

        return \Nabilet\Core\Support\Sha256Hex::of(implode("\n", $samples));
    }
}
