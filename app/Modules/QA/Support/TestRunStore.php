<?php

declare(strict_types=1);

namespace Nabilet\Modules\QA\Support;

/**
 * Долговечное хранилище запусков тестовых сценариев.
 *
 * Каждый запуск — файл `storage/framework/qa/runs/{run_id}.json` (вне БД и
 * заменяемых каталогов), записываемый атомарно: tmp + rename. Так статус
 * переживает перезапуск воркера, сбой очереди и недоступность БД.
 *
 * Поля запуска: id, scenario, mode, state (queued|running|done|failed|cancelled),
 * steps (шаги со state/detail), progress, heartbeat_at, started_at, finished_at,
 * result, error.
 */
final class TestRunStore
{
    private const DIR = 'framework/qa/runs';

    public const STATE_QUEUED = 'queued';
    public const STATE_RUNNING = 'running';
    public const STATE_DONE = 'done';
    public const STATE_FAILED = 'failed';
    public const STATE_CANCELLED = 'cancelled';

    public static function dir(): string
    {
        return storage_path(self::DIR);
    }

    public static function newId(): string
    {
        do {
            $id = bin2hex(random_bytes(8));
        } while (is_file(self::dir() . '/' . $id . '.json'));

        return $id;
    }

    /**
     * @param  list<array{label:string, state:string, detail:string}>  $steps
     * @return array<string, mixed>
     */
    public static function create(string $scenario, array $steps, string $mode = '', ?string $suiteRunId = null): array
    {
        $id = self::newId();
        $stages = [];
        foreach ($steps as $step) {
            $stages[] = [
                'label' => $step['label'],
                'state' => $step['state'],
                'detail' => $step['detail'],
            ];
        }

        $run = [
            'id' => $id,
            'scenario' => $scenario,
            'mode' => $mode,
            'suite_run_id' => $suiteRunId,
            'state' => self::STATE_QUEUED,
            'steps' => $stages,
            'current_step' => null,
            'progress' => 0,
            'heartbeat_at' => now()->toIso8601String(),
            'started_at' => null,
            'finished_at' => null,
            'result' => null,
            'error' => null,
            'created_at' => now()->toIso8601String(),
        ];
        self::write($run);

        return $run;
    }

    /** @return array<string, mixed>|null */
    public static function read(string $runId): ?array
    {
        $path = self::dir() . '/' . $runId . '.json';
        if (! is_file($path)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($path), true);

        return is_array($data) ? $data : null;
    }

    /** @return list<array<string, mixed>> */
    public static function all(int $limit = 50): array
    {
        $dir = self::dir();
        if (! is_dir($dir)) {
            return [];
        }
        $runs = [];
        foreach (glob($dir . '/*.json') ?: [] as $path) {
            $data = json_decode((string) file_get_contents($path), true);
            if (is_array($data)) {
                $runs[] = $data;
            }
        }
        usort($runs, static fn (array $a, array $b): int => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));

        return array_slice($runs, 0, max(1, min(200, $limit)));
    }

    /** @param array<string, mixed> $run */
    public static function write(array $run): void
    {
        $dir = self::dir();
        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new \RuntimeException('Не удалось создать каталог запусков тестов.');
        }
        $path = $dir . '/' . ($run['id'] ?? '') . '.json';
        $tmp = $path . '.tmp';
        if (file_put_contents($tmp, json_encode($run, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX) === false
            || ! rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException('Не удалось записать запуск теста.');
        }
    }

    public static function delete(string $runId): bool
    {
        $path = self::dir() . '/' . $runId . '.json';

        return @unlink($path);
    }

    /** @param array<string, mixed> $run */
    public static function touchHeartbeat(array $run): array
    {
        $run['heartbeat_at'] = now()->toIso8601String();
        self::write($run);

        return $run;
    }

    /**
     * Рекурсивное обезличивание результата запуска перед записью на диск.
     *
     * Все строки прогоняются через RedactSensitiveData; при недоступности
     * контейнера применяется обрезка. Ошибка механизма обезличивания НЕ
     * возвращает исходный текст: вместо него подставляется маркер.
     *
     * @template T of array
     * @param  T  $value
     * @return T
     */
    public static function sanitize(array $value): array
    {
        $scrub = static function (string $text): string {
            try {
                $redacted = app(\Nabilet\Core\Logging\RedactSensitiveData::class)->scrubText($text);

                return $redacted === '' ? '[redaction: empty]' : $redacted;
            } catch (\Throwable) {
                // Механизм обезличивания недоступен/сломан — исходный текст
                // наружу не отдаём, заменяем маркером.
                return '[redaction failed]';
            }
        };

        $walk = static function (mixed $node) use (&$walk, $scrub): mixed {
            if (is_string($node)) {
                return $scrub($node);
            }
            if (is_array($node)) {
                $out = [];
                foreach ($node as $key => $child) {
                    // Значение секретного КЛЮЧА не маскируется по формату: в
                    // `['token' => 'super-secret']` нет ни адреса, ни телефона,
                    // и scrubText оставляет строку как есть.
                    $out[$key] = is_string($key) && preg_match('/token|secret|password|api_key|private_key/i', $key) === 1
                        ? '[redacted]'
                        : $walk($child);
                }

                return $out;
            }

            return $node;
        };

        return $walk($value);
    }

    /** Сколько запусков создано за последние `$seconds` секунд. */
    public static function countCreatedWithin(int $seconds): int
    {
        // Отрицательное окно — не «хотя бы секунда», а пустой интервал: иначе
        // проверка «за последние N секунд» отвечает 1 там, где ждут 0.
        if ($seconds < 0) {
            return 0;
        }

        $since = now()->subSeconds(max(1, $seconds))->toIso8601String();
        $count = 0;
        foreach (self::all(200) as $run) {
            if ((string) ($run['created_at'] ?? '') >= $since) {
                $count++;
            }
        }

        return $count;
    }
}
