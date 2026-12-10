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
 * Запуск набора сценариев последовательно в одном задании.
 *
 * Итоговый запуск набора агрегирует результаты сценариев и хранится в
 * `storage/framework/qa/runs/{suite_id}.json` с `suite=true`.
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

        $suite['state'] = TestRunStore::STATE_RUNNING;
        $suite['started_at'] = now()->toIso8601String();
        TestRunStore::write($suite);

        $childRuns = [];
        $failures = [];
        foreach ($this->scenarios as $scenario) {
            if ((TestRunStore::read($this->suiteId)['state'] ?? '') === TestRunStore::STATE_CANCELLED) {
                break;
            }
            $steps = \Nabilet\Modules\QA\Support\TestScenarioRegistry::get($scenario)['steps'] ?? [];
            $run = TestRunStore::create(
                $scenario,
                array_values(array_map(
                    static fn (string $label): array => ['label' => $label, 'state' => 'pending', 'detail' => ''],
                    $steps,
                )),
                (string) (\Nabilet\Modules\QA\Support\TestScenarioRegistry::get($scenario)['mode'] ?? ''),
                $this->suiteId,
            );

            dispatch(new RunTestScenarioJob($run['id'], $scenario, $this->userId));

            $done = TestRunStore::read($run['id']);
            $childRuns[] = $done['id'] ?? $run['id'];
            if (($done['state'] ?? '') !== TestRunStore::STATE_DONE) {
                $failures[] = $scenario . ': ' . (string) ($done['error'] ?? 'failed');
            }
        }

        $suite = TestRunStore::read($this->suiteId) ?? $suite;
        $suite['state'] = $failures === []
            ? TestRunStore::STATE_DONE
            : ($suite['state'] === TestRunStore::STATE_CANCELLED ? TestRunStore::STATE_CANCELLED : TestRunStore::STATE_FAILED);
        $suite['finished_at'] = now()->toIso8601String();
        $suite['result'] = ['scenarios' => $childRuns, 'failures' => $failures];
        $suite['error'] = $failures === [] ? null : implode('; ', $failures);
        TestRunStore::write($suite);
    }
}
