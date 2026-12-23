<?php

declare(strict_types=1);

namespace Nabilet\Modules\QA\Support;

/**
 * Журнал ошибок фронтенда (JSON Lines) в `storage/app/qa/frontend-errors.jsonl`.
 *
 * Хранилище намеренно файловое и вне БД: ошибка JS может случиться, когда БД
 * недоступна или идёт обновление, а журнал должен это пережить. Файл ограничен
 * последними MAX_ENTRIES записями, чтобы браузерные штормы ошибок не съели диск.
 * Записи уже обезличены `FrontendErrorSanitizer` до вызова `append()`.
 */
final class FrontendErrorStore
{
    public const MAX_ENTRIES = 2000;

    public static function path(): string
    {
        return storage_path('app/qa/frontend-errors.jsonl');
    }

    /**
     * @param  list<array<string, mixed>>  $entries  уже обезличенные записи
     * @return bool записано ли (false — каталог/файл недоступен для записи)
     */
    public static function append(array $entries): bool
    {
        if ($entries === []) {
            return true;
        }
        $path = self::path();
        $dir = dirname($path);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            return false;
        }
        $now = gmdate('c');
        $lines = [];
        foreach ($entries as $entry) {
            // Порядок флагов не совпадает с SignedPayload::FLAGS: это журнал,
            // а не подписываемые байты (сторож HmacSignatureCopyTest).
            $lines[] = json_encode(['received_at' => $now] + $entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        $incoming = implode("\n", $lines) . "\n";

        $existing = is_file($path) ? (string) @file_get_contents($path) : '';
        $all = $existing . $incoming;
        $parts = array_values(array_filter(explode("\n", $all), static fn (string $l): bool => trim($l) !== ''));
        if (count($parts) > self::MAX_ENTRIES) {
            $parts = array_slice($parts, -self::MAX_ENTRIES);
        }

        return @file_put_contents($path, implode("\n", $parts) . "\n", LOCK_EX) !== false;
    }

    /**
     * Последние записи, новые первыми.
     *
     * @return list<array<string, mixed>>
     */
    public static function recent(int $limit = 50): array
    {
        $limit = max(1, min(self::MAX_ENTRIES, $limit));
        $path = self::path();
        if (! is_file($path)) {
            return [];
        }
        $raw = @file_get_contents($path);
        if (! is_string($raw) || $raw === '') {
            return [];
        }
        $lines = array_values(array_filter(explode("\n", $raw), static fn (string $l): bool => trim($l) !== ''));
        $lines = array_slice($lines, -$limit);
        $out = [];
        foreach (array_reverse($lines) as $line) {
            $decoded = json_decode($line, true);
            if (is_array($decoded)) {
                $out[] = $decoded;
            }
        }

        return $out;
    }

    public static function clear(): void
    {
        $path = self::path();
        if (is_file($path)) {
            @unlink($path);
        }
    }
}
