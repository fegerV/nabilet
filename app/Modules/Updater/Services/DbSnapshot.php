<?php

declare(strict_types=1);

namespace Nabilet\Modules\Updater\Services;

use Illuminate\Support\Facades\DB;

/**
 * Страховой снимок БД, привязанный к операции обновления.
 *
 * Делается ПОСЛЕ остановки коммерческих операций записи, поэтому все таблицы
 * читаются в одной консистентной транзакции REPEATABLE READ. Дамп пишется
 * потоком в gzip: большая база не должна попадать в память PHP.
 *
 * Снимок — это «последний шанс» для ручного разбора. Автоматически возвращать
 * его обратно нельзя: после снятия блокировки в базе уже появляются новые
 * заказы, и откат базы потерял бы их.
 */
final class DbSnapshot
{
    private const CHUNK = 1000;

    /**
     * @return array{ok: bool, file: string, relative: string, sha256: string, bytes: int, tables: int, error_message: string}
     */
    public function capture(int $updateId): array
    {
        $relative = 'app/updates/' . max(1, $updateId) . '/db-snapshot.sql.gz';
        $file = storage_path($relative);
        $result = [
            'ok' => false,
            'file' => $file,
            'relative' => $relative,
            'sha256' => '',
            'bytes' => 0,
            'tables' => 0,
            'error_message' => '',
        ];

        $dir = dirname($file);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            $result['error_message'] = 'не удалось создать каталог снимка';

            return $result;
        }

        $handle = @gzopen($file, 'wb9');
        if ($handle === false) {
            $result['error_message'] = 'не удалось открыть файл снимка';

            return $result;
        }

        try {
            DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            DB::beginTransaction();

            $tables = array_map(
                static fn (object $row): string => (string) array_values((array) $row)[0],
                DB::select('SHOW TABLES'),
            );

            gzwrite($handle, "-- Nabilet DB snapshot\n-- update_id: " . $updateId . "\n-- at: " . now()->toIso8601String() . "\n\n");

            foreach ($tables as $table) {
                $created = DB::select('SHOW CREATE TABLE `' . str_replace('`', '', $table) . '`');
                $ddl = array_values((array) $created[0])[1] ?? '';
                gzwrite($handle, "DROP TABLE IF EXISTS `{$table}`;\n" . (string) $ddl . ";\n\n");

                $columns = array_map(
                    static fn (object $row): string => (string) ((array) $row)['Field'],
                    DB::select('SHOW COLUMNS FROM `' . str_replace('`', '', $table) . '`'),
                );
                if ($columns === []) {
                    continue;
                }

                $quoted = implode(', ', array_map(static fn (string $c): string => '`' . $c . '`', $columns));
                $offset = 0;
                while (true) {
                    $rows = DB::select(
                        'SELECT ' . $quoted . ' FROM `' . str_replace('`', '', $table) . '` LIMIT ' . self::CHUNK . ' OFFSET ' . $offset,
                    );
                    if ($rows === []) {
                        break;
                    }
                    foreach ($rows as $row) {
                        $values = [];
                        foreach ((array) $row as $value) {
                            if ($value === null) {
                                $values[] = 'NULL';
                            } elseif (is_int($value) || is_float($value)) {
                                $values[] = (string) $value;
                            } else {
                                $values[] = "'" . str_replace(["\\", "'"], ["\\\\", "\\'"], (string) $value) . "'";
                            }
                        }
                        gzwrite($handle, "INSERT INTO `{$table}` ({$quoted}) VALUES (" . implode(', ', $values) . ");\n");
                    }
                    $offset += self::CHUNK;
                    if (count($rows) < self::CHUNK) {
                        break;
                    }
                }
                gzwrite($handle, "\n");
                $result['tables']++;
            }

            DB::commit();
        } catch (\Throwable $e) {
            try {
                DB::rollBack();
            } catch (\Throwable) {
                // Транзакции уже нет — снимок всё равно непригоден.
            }
            $result['error_message'] = mb_substr($e->getMessage(), 0, 300);

            return $result;
        } finally {
            gzclose($handle);
        }

        clearstatcache(true, $file);
        $sha = @hash_file('sha256', $file);
        $result['bytes'] = (int) @filesize($file);
        $result['sha256'] = is_string($sha) ? strtolower($sha) : '';
        $result['ok'] = $result['tables'] > 0 && $result['bytes'] > 0 && $result['sha256'] !== '';

        if (! $result['ok'] && $result['error_message'] === '') {
            $result['error_message'] = 'снимок пуст';
        }

        return $result;
    }
}
