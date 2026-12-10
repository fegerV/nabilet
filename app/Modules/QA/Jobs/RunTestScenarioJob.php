<?php

declare(strict_types=1);

namespace Nabilet\Modules\QA\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Nabilet\Modules\QA\Services\TestRunner;
use Nabilet\Modules\QA\Support\ProductionFingerprint;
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

    /**
     * Зависшие запуски (running без heartbeat дольше 30 минут) помечаются как
     * failed: они не должны вечно блокировать лок параллельных запусков.
     */
    private function sweepStaleRuns(): void
    {
        foreach (TestRunStore::all(200) as $stale) {
            if (($stale['state'] ?? '') !== TestRunStore::STATE_RUNNING) {
                continue;
            }
            $heartbeat = strtotime((string) ($stale['heartbeat_at'] ?? ''));
            if ($heartbeat === false || (time() - $heartbeat) <= 1800) {
                continue;
            }
            $stale['state'] = TestRunStore::STATE_FAILED;
            $stale['error'] = 'STUCK_TIMEOUT';
            $stale['finished_at'] = now()->toIso8601String();
            TestRunStore::write($stale);
        }
    }

    /** @param array<string, mixed> $run */
    private function handleLocked(TestRunner $runner, array $run): void
    {
        $this->sweepStaleRuns();
        $run['state'] = TestRunStore::STATE_RUNNING;
        $run['started_at'] = now()->toIso8601String();
        $run['production_before'] = ProductionFingerprint::capture();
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

        // Фактическое состояние перечитывается ПОСЛЕ исполнения: если запуск был
        // отменён во время работы, статус cancelled не должен перезаписываться.
        $final = TestRunStore::read($this->runId) ?? $run;
        if (($final['state'] ?? '') === TestRunStore::STATE_CANCELLED) {
            $final['finished_at'] = now()->toIso8601String();
            $final['error'] = 'cancelled';
            TestRunStore::write($final);

            return;
        }
        foreach ($result['steps'] as $i => $step) {
            if (isset($final['steps'][$i])) {
                $final['steps'][$i] = $step;
            } else {
                $final['steps'][] = $step;
            }
        }
        // Всё, что попадает на диск, в журнал и в API/MCP, проходит
        // рекурсивное обезличивание: исходные тексты исключений наружу не
        // возвращаются даже при сбое самого механизма обезличивания.
        $safeResult = TestRunStore::sanitize($result);

        // Финальная защита от гонки: если отмена пришла прямо перед записью,
        // оставляем cancelled, а не done/failed.
        $latest = TestRunStore::read($this->runId);
        if (($latest['state'] ?? '') === TestRunStore::STATE_CANCELLED) {
            $latest['finished_at'] = now()->toIso8601String();
            $latest['error'] = 'cancelled';
            TestRunStore::write($latest);

            return;
        }

        $final['state'] = $safeResult['ok'] ? TestRunStore::STATE_DONE : TestRunStore::STATE_FAILED;
        $final['finished_at'] = now()->toIso8601String();
        $final['steps'] = $safeResult['steps'];
        $final['result'] = $safeResult;
        $final['error'] = (string) ($safeResult['error_message'] ?? '');
        $final['production_after'] = ProductionFingerprint::capture();
        $before = $final['production_before'] ?? null;
        $after = $final['production_after'];
        $final['production_changed'] = $before !== null && ProductionFingerprint::changed($before, $after);
        TestRunStore::write($final);
    }
}
