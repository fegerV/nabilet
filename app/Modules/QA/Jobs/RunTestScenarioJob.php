<?php

declare(strict_types=1);

namespace Nabilet\Modules\QA\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Nabilet\Modules\QA\Services\TestRunner;
use Nabilet\Modules\QA\Support\TestRunStore;

/**
 * Тяжёлый запуск тестового сценария вне HTTP-запроса.
 *
 * Статус пишется в `storage/framework/qa/runs/{id}.json` на каждом шаге —
 * переживает перезапуск воркера. Отмена (`cancel_test_run`) выставляет
 * состояние cancelled; исполнитель проверяет перед каждым шагом.
 */
final class RunTestScenarioJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;
    public int $timeout = 1800;

    public function __construct(
        public readonly string $runId,
        public readonly string $scenario,
        public readonly ?int $userId = null,
    ) {
    }

    public function handle(TestRunner $runner): void
    {
        $run = TestRunStore::read($this->runId);
        if ($run === null || ($run['state'] ?? '') === TestRunStore::STATE_CANCELLED) {
            return;
        }

        // Лок параллельных запусков: только один тест может исполняться в один
        // момент (защита от наложения sandbox-подготовок и гонок).
        $lockDir = dirname(TestRunStore::dir());
        if (! is_dir($lockDir) && ! mkdir($lockDir, 0775, true) && ! is_dir($lockDir)) {
            $this->failRun($run, 'TEST_RUN_LOCK_DIR_FAILED');
            return;
        }
        $lock = @fopen($lockDir . '/runs.lock', 'c+b');
        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            if ($lock !== false) {
                fclose($lock);
            }
            $this->failRun($run, 'TEST_RUN_BUSY: уже выполняется другой тестовый запуск.');
            return;
        }

        try {
            $this->handleLocked($runner, $run);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @param array<string, mixed> $run */
    private function failRun(array $run, string $reason): void
    {
        $run['state'] = TestRunStore::STATE_FAILED;
        $run['finished_at'] = now()->toIso8601String();
        $run['error'] = $reason;
        TestRunStore::write($run);
    }

    /** @param array<string, mixed> $run */
    private function handleLocked(TestRunner $runner, array $run): void
    {
        $run['state'] = TestRunStore::STATE_RUNNING;
        $run['started_at'] = now()->toIso8601String();
        $run['production_before'] = $this->productionFingerprint();
        TestRunStore::write($run);

        $onStep = function (string $scenario, array $step): void {
            $current = TestRunStore::read($this->runId);
            if ($current === null) {
                return;
            }
            $current['heartbeat_at'] = now()->toIso8601String();
            foreach ($current['steps'] as $i => $entry) {
                if ($entry['state'] === 'running') {
                    $current['steps'][$i]['state'] = $step['state'] === 'failed' ? 'failed' : 'done';
                    if ($step['state'] === 'failed') {
                        $current['steps'][$i]['detail'] = (string) ($step['detail'] ?? '');
                    } elseif ($entry['detail'] === '') {
                        $current['steps'][$i]['detail'] = (string) ($step['detail'] ?? '');
                    }
                }
            }
            $current['current_step'] = $step['state'] ?? '';
            TestRunStore::write($current);
        };

        $isCancelled = fn (): bool => (TestRunStore::read($this->runId)['state'] ?? '') === TestRunStore::STATE_CANCELLED;
        $result = $runner->run($this->scenario, $onStep, $isCancelled);

        $final = TestRunStore::read($this->runId) ?? $run;
        foreach ($result['steps'] as $i => $step) {
            if (isset($final['steps'][$i])) {
                $final['steps'][$i] = $step;
            } else {
                $final['steps'][] = $step;
            }
        }
        if (($final['state'] ?? '') === TestRunStore::STATE_CANCELLED) {
            $final['finished_at'] = now()->toIso8601String();
            $final['error'] = 'cancelled';
            TestRunStore::write($final);

            return;
        }
        $final['state'] = $result['ok'] ? TestRunStore::STATE_DONE : TestRunStore::STATE_FAILED;
        $final['finished_at'] = now()->toIso8601String();
        foreach ($final['steps'] as $i => $step) {
            if (($step['state'] ?? '') === 'failed' && isset($step['detail'])) {
                $final['steps'][$i]['detail'] = self::scrub((string) $step['detail']);
            }
        }
        $final['result'] = $result;
        $final['error'] = self::scrub((string) ($result['error'] ?? $result['error_message'] ?? ''));
        $final['production_after'] = $this->productionFingerprint();
        $before = $final['production_before'] ?? null;
        $after = $final['production_after'];
        $final['production_changed'] = is_array($before) && $before['db'] !== $after['db'];
        TestRunStore::write($final);
    }

    /** Редактирование чувствительных данных перед сохранением запуска. */
    private static function scrub(string $text): string
    {
        if ($text === '') {
            return '';
        }

        try {
            return app(\Nabilet\Core\Logging\RedactSensitiveData::class)->scrubText($text);
        } catch (\Throwable) {
            return mb_substr($text, 0, 500);
        }
    }

    /**
     * Лёгкий отпечаток production: число строк ключевых таблиц и хэш списка
     * медиа-файлов. Используется для проверки неизменности production до и
     * после тестового запуска.
     *
     * @return array{db: array<string, int|null>, files_hash: string}
     */
    private function productionFingerprint(): array
    {
        $counts = [];
        foreach (['users', 'organizations', 'events', 'orders', 'tickets', 'migrations'] as $table) {
            try {
                $counts[$table] = (int) \Illuminate\Support\Facades\DB::connection('mysql')->table($table)->count();
            } catch (\Throwable) {
                $counts[$table] = null;
            }
        }

        $media = [];
        $dir = storage_path('app/public');
        if (is_dir($dir)) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $item) {
                if ($item->isFile()) {
                    $media[] = substr((string) $item->getPathname(), strlen($dir)) . ':' . $item->getSize();
                }
            }
            sort($media);
        }

        return ['db' => $counts, 'files_hash' => \Nabilet\Core\Support\Sha256Hex::of(implode("\n", $media))];
    }
}
