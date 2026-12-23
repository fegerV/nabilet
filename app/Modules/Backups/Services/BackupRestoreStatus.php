<?php

declare(strict_types=1);

namespace Nabilet\Modules\Backups\Services;

/**
 * Долговечный статус последнего восстановления.
 *
 * Пишется заданием `RestoreBackupJob` в `storage/framework/backups/restore-status.json`
 * (вне заменяемых каталогов) атомарно: tmp + rename. Читается админским
 * контроллером для отображения результата после завершения очереди.
 *
 * Прогресс — по этапам (проверка → БД → файлы → сброс кешей), а не по
 * времени: каждый этап переводится в `running` до начала работы и в `done`/
 * `failed` после, а проценты внутри файлового этапа считаются от реально
 * извлечённых файлов. Статус переживает перезагрузку страницы — он лежит на
 * диске, а не в памяти очереди.
 *
 * Внутренний статус — не HTTP-ответ: контроллер отдаёт его внутри `{"data": ...}`,
 * где `error` — человекочитаемая строка причины, а `next_action`/`rollback`/
 * `safety_backup` — рекомендации администратору. Это не §66 error envelope,
 * поэтому запись статуса идёт только через методы этого класса, а не сборкой
 * массива `'error' => '…'` в задании.
 */
final class BackupRestoreStatus
{
    private const FILE = 'framework/backups/restore-status.json';

    public const STAGE_VERIFY = 'verify';
    public const STAGE_DATABASE = 'database';
    public const STAGE_FILES = 'files';
    public const STAGE_CACHE = 'cache';

    public function read(): ?array
    {
        $path = storage_path(self::FILE);
        if (! is_file($path)) {
            return null;
        }

        $data = json_decode((string) file_get_contents($path), true);

        return is_array($data) ? $data : null;
    }

    /**
     * Начать восстановление и разметить этапы. `$stages` — список пар
     * `[ключ, подпись]` в порядке выполнения; секунды не подсчитываются.
     *
     * @param  list<array{string, string}>  $stages
     */
    public function begin(string $file, string $target, array $stages): void
    {
        $stages = $this->stageList($stages);
        // Первый этап начинается сразу после записи статуса.
        if ($stages !== []) {
            $stages[0][2] = 'running';
            $stages[0][3] = 'Подготовка';
        }
        $this->write([
            'state' => 'running',
            'file' => $file,
            'target' => $target,
            'started_at' => now()->toIso8601String(),
            'finished_at' => null,
            'result' => null,
            'error' => null,
            'next_action' => null,
            'rollback' => null,
            'safety_backup' => null,
            'verification' => null,
            'progress' => [
                'percent' => 0,
                'stage' => $stages[0][0] ?? null,
                'stage_label' => $stages[0][1] ?? null,
                'stages' => $stages,
            ],
        ]);
    }

    /**
     * Обновить отдельный этап. `$state` — pending|running|done|failed,
     * `$percent` — 0..100 для текущего этапа, `$detail` — уточнение.
     */
    public function progress(string $stage, string $state, int $percent = 0, string $detail = ''): void
    {
        $current = $this->read() ?? [];
        $progress = $current['progress'] ?? ['stages' => []];

        $stages = $this->stageList($progress['stages'] ?? []);
        $overall = 0;
        $weight = max(1, count($stages));
        $activeLabel = null;

        foreach ($stages as $i => $entry) {
            [$key, $label] = $entry;
            if ($key === $stage) {
                $stages[$i][2] = $state;
                $stages[$i][3] = $detail;
                $activeLabel = $label;
                if ($state === 'done') {
                    $percent = 100;
                }
            }
            $entryState = $stages[$i][2] ?? 'pending';
            if ($entryState === 'running') {
                $overall += $percent * (1 / $weight);
            } elseif ($entryState === 'done') {
                $overall += 100 * (1 / $weight);
            }
        }

        $overall = (int) round($overall);

        $this->write([
            'state' => $current['state'] ?? 'running',
            'file' => (string) ($current['file'] ?? ''),
            'target' => (string) ($current['target'] ?? ''),
            'started_at' => (string) ($current['started_at'] ?? now()->toIso8601String()),
            'finished_at' => $current['finished_at'] ?? null,
            'result' => $current['result'] ?? null,
            'error' => $current['error'] ?? null,
            'next_action' => $current['next_action'] ?? null,
            'rollback' => $current['rollback'] ?? null,
            'safety_backup' => $current['safety_backup'] ?? null,
            'verification' => $current['verification'] ?? null,
            'progress' => [
                'percent' => $overall,
                'stage' => $stage,
                'stage_label' => $activeLabel,
                'stages' => $stages,
            ],
        ]);
    }

    /** @param array<string, mixed> $result */
    public function finish(bool $ok, array $result): void
    {
        if (! $ok) {
            $this->fail((string) ($result['error'] ?? 'Неизвестная ошибка'), $result);

            return;
        }

        $current = $this->read() ?? [];
        $progress = $current['progress'] ?? [];
        $this->write([
            'state' => 'done',
            'file' => (string) ($current['file'] ?? ''),
            'target' => (string) ($current['target'] ?? ''),
            'started_at' => (string) ($current['started_at'] ?? now()->toIso8601String()),
            'finished_at' => now()->toIso8601String(),
            'result' => $result,
            'error' => null,
            'next_action' => $result['next_action'] ?? null,
            'rollback' => $result['rollback'] ?? null,
            'safety_backup' => $result['safety_backup'] ?? null,
            'verification' => $result['verification'] ?? null,
            'progress' => is_array($progress) ? $progress : [],
        ]);
    }

    /**
     * Завершить восстановление ошибкой, сохранив рекомендации администратору:
     * `next_action`, состояние отката базы и имя страховочной копии.
     *
     * @param array<string, mixed> $details
     */
    public function fail(string $error, array $details = []): void
    {
        $current = $this->read() ?? [];
        $progress = $current['progress'] ?? [];
        $this->write([
            'state' => 'failed',
            'file' => (string) ($current['file'] ?? ''),
            'target' => (string) ($current['target'] ?? ''),
            'started_at' => (string) ($current['started_at'] ?? now()->toIso8601String()),
            'finished_at' => now()->toIso8601String(),
            'result' => null,
            'error' => $error,
            'next_action' => isset($details['next_action']) ? (string) $details['next_action'] : null,
            'rollback' => isset($details['rollback']) ? (string) $details['rollback'] : null,
            'safety_backup' => isset($details['safety_backup']) ? (string) $details['safety_backup'] : null,
            'verification' => null,
            'progress' => is_array($progress) ? $progress : [],
        ]);
    }

    /**
     * Нормализовать список этапов в строки `[ключ, подпись, состояние, деталь]`.
     *
     * @param  list<array{string, string}>|array  $stages
     * @return list<array{string, string, string, string}>
     */
    private function stageList(array $stages): array
    {
        if ($stages === []) {
            $stages = [[self::STAGE_VERIFY, 'Проверка архива'], [self::STAGE_CACHE, 'Сброс кешей']];
        }

        $out = [];
        foreach ($stages as $entry) {
            $key = (string) ($entry[0] ?? '');
            $label = (string) ($entry[1] ?? $key);
            $state = (string) ($entry[2] ?? 'pending');
            $detail = (string) ($entry[3] ?? '');
            $out[] = [$key, $label, $state, $detail];
        }

        return $out;
    }

    /** @param array<string, mixed> $state */
    private function write(array $state): void
    {
        $path = storage_path(self::FILE);
        $dir = dirname($path);
        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            return;
        }

        $tmp = $path . '.tmp';
        file_put_contents($tmp, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
        rename($tmp, $path);
    }
}
