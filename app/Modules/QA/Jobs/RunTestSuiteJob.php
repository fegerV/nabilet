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
use Nabilet\Modules\QA\Support\TestScenarioRegistry;

/**
 * Запуск набора сценариев последовательно в одном задании.
 *
 * Дочерние сценарии исполняются ИНЛАЙН (без dispatch + немедленного чтения):
 * джоба набора — единственный исполнитель, поэтому нет гонки «поставили в
 * очередь и тут же прочитали статус queued». Отмена набора проверяется между
 * сценариями; статус cancelled не перезаписывается.
 */
final class RunTestSuiteJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;
    public int $timeout = 3600;

    /** @param list<string> $scenarios */
    public function __construct(
        public readonly string $suiteId,
        public readonly array $scenarios,
        public readonly ?int $userId = null,
    ) {
    }

    public function handle(TestRunner $runner): void
    {
        $suite = TestRunStore::read($this->suiteId);
        if ($suite === null || ($suite['state'] ?? '') === TestRunStore::STATE_CANCELLED) {
            return;
        }

        $lockDir = dirname(TestRunStore::dir());
        if (! is_dir($lockDir) && ! mkdir($lockDir, 0775, true) && ! is_dir($lockDir)) {
            $suite['state'] = TestRunStore::STATE_FAILED;
            $suite['finished_at'] = now()->toIso8601String();
            $suite['error'] = 'TEST_RUN_LOCK_DIR_FAILED';
            TestRunStore::write($suite);

            return;
        }
        $lock = @fopen($lockDir . '/runs.lock', 'c+b');
        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            if ($lock !== false) {
                fclose($lock);
            }
            $suite['state'] = TestRunStore::STATE_FAILED;
            $suite['finished_at'] = now()->toIso8601String();
            $suite['error'] = 'TEST_RUN_BUSY: уже выполняется другой тестовый запуск.';
            TestRunStore::write($suite);

            return;
        }

        try {
            $this->runSuiteLocked($runner, $suite);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @param array<string, mixed> $suite */
    private function runSuiteLocked(TestRunner $runner, array $suite): void
    {
        $suite['state'] = TestRunStore::STATE_RUNNING;
        $suite['started_at'] = now()->toIso8601String();
        $suite['production_before'] = ProductionFingerprint::capture();
        TestRunStore::write($suite);

        $childRuns = [];
        $failures = [];
        foreach ($this->scenarios as $i => $scenario) {
            $current = TestRunStore::read($this->suiteId);
            if (($current['state'] ?? '') === TestRunStore::STATE_CANCELLED) {
                break;
            }

            $suite = TestRunStore::read($this->suiteId) ?? $suite;
            $suite['steps'][$i]['state'] = 'running';
            $suite['steps'][$i]['detail'] = '';
            $suite['current_step'] = $scenario;
            $suite['heartbeat_at'] = now()->toIso8601String();
            TestRunStore::write($suite);

            $steps = TestScenarioRegistry::get($scenario)['steps'] ?? [];
            $child = TestRunStore::create(
                $scenario,
                array_values(array_map(
                    static fn (string $label): array => ['label' => $label, 'state' => 'pending', 'detail' => ''],
                    $steps,
                )),
                (string) (TestScenarioRegistry::get($scenario)['mode'] ?? ''),
                $this->suiteId,
            );
            $child['state'] = TestRunStore::STATE_RUNNING;
            $child['started_at'] = now()->toIso8601String();
            TestRunStore::write($child);

            $onStep = function (string $scenario, array $step) use ($child): void {
                $current = TestRunStore::read($child['id']);
                if ($current === null || ($current['state'] ?? '') === TestRunStore::STATE_CANCELLED) {
                    return;
                }
                $current['heartbeat_at'] = now()->toIso8601String();
                foreach ($current['steps'] as $j => $entry) {
                    if ($entry['state'] === 'running') {
                        $current['steps'][$j]['state'] = $step['state'] === 'failed' ? 'failed' : 'done';
                        if ($step['state'] === 'failed') {
                            $current['steps'][$j]['detail'] = (string) ($step['detail'] ?? '');
                        } elseif ($entry['detail'] === '') {
                            $current['steps'][$j]['detail'] = (string) ($step['detail'] ?? '');
                        }
                    }
                }
                $current['current_step'] = $step['state'] ?? '';
                TestRunStore::write($current);
            };

            $isCancelled = fn (): bool => (TestRunStore::read($child['id'])['state'] ?? '') === TestRunStore::STATE_CANCELLED
                || (TestRunStore::read($this->suiteId)['state'] ?? '') === TestRunStore::STATE_CANCELLED;
            $result = $runner->run($scenario, $onStep, $isCancelled);

            $childRuns[] = $child['id'];
            // Фактическое состояние перечитывается ПОСЛЕ исполнения: отмена
            // во время работы не должна перезаписываться статусами done/failed.
            $final = TestRunStore::read($child['id']) ?? $child;
            if (($final['state'] ?? '') === TestRunStore::STATE_CANCELLED) {
                $final['finished_at'] = now()->toIso8601String();
                $final['error'] = 'cancelled';
                TestRunStore::write($final);

                $suite = TestRunStore::read($this->suiteId) ?? $suite;
                $suite['steps'][$i]['state'] = TestRunStore::STATE_CANCELLED;
                $suite['steps'][$i]['detail'] = 'cancelled';
                TestRunStore::write($suite);
                break;
            }
            // Рекурсивное обезличивание перед записью дочернего результата.
            $safeResult = TestRunStore::sanitize($result);
            $latest = TestRunStore::read($child['id']);
            if (($latest['state'] ?? '') === TestRunStore::STATE_CANCELLED) {
                $latest['finished_at'] = now()->toIso8601String();
                $latest['error'] = 'cancelled';
                TestRunStore::write($latest);

                $suite = TestRunStore::read($this->suiteId) ?? $suite;
                $suite['steps'][$i]['state'] = TestRunStore::STATE_CANCELLED;
                $suite['steps'][$i]['detail'] = 'cancelled';
                TestRunStore::write($suite);
                break;
            }
            $final['state'] = $safeResult['ok'] ? TestRunStore::STATE_DONE : TestRunStore::STATE_FAILED;
            $final['finished_at'] = now()->toIso8601String();
            $final['steps'] = $safeResult['steps'];
            $final['result'] = $safeResult;
            $final['error'] = (string) ($safeResult['error_message'] ?? '');
            TestRunStore::write($final);

            $suite = TestRunStore::read($this->suiteId) ?? $suite;
            $childError = $final['error'];
            $suite['steps'][$i]['state'] = $final['state'];
            if ($final['state'] === TestRunStore::STATE_DONE) {
                $suite['steps'][$i]['detail'] = 'ok';
            } else {
                $suite['steps'][$i]['detail'] = $childError !== '' ? $childError : 'failed';
                $failures[] = $scenario . ': ' . ($childError !== '' ? $childError : 'failed');
            }
            $suite['heartbeat_at'] = now()->toIso8601String();
            TestRunStore::write($suite);
        }

        $suite = TestRunStore::read($this->suiteId) ?? $suite;
        $state = $suite['state'] ?? '';
        $suite['state'] = $failures === []
            ? TestRunStore::STATE_DONE
            : ($state === TestRunStore::STATE_CANCELLED ? TestRunStore::STATE_CANCELLED : TestRunStore::STATE_FAILED);
        $suite['finished_at'] = now()->toIso8601String();
        $suite['result'] = TestRunStore::sanitize(['scenarios' => $childRuns, 'failures' => $failures]);
        $suite['error'] = $failures === [] ? null : TestRunStore::sanitize(['message' => implode('; ', $failures)])['message'];
        $suite['production_after'] = ProductionFingerprint::capture();
        $before = $suite['production_before'] ?? null;
        $after = $suite['production_after'];
        $suite['production_changed'] = $before !== null && ProductionFingerprint::changed($before, $after);
        TestRunStore::write($suite);
    }
}
