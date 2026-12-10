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

        $run['state'] = TestRunStore::STATE_RUNNING;
        $run['started_at'] = now()->toIso8601String();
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

        $result = $runner->run($this->scenario, $onStep);

        $final = TestRunStore::read($this->runId) ?? $run;
        foreach ($result['steps'] as $i => $step) {
            if (isset($final['steps'][$i])) {
                $final['steps'][$i] = $step;
            } else {
                $final['steps'][] = $step;
            }
        }
        $final['state'] = $result['ok']
            ? TestRunStore::STATE_DONE
            : ($final['state'] === TestRunStore::STATE_CANCELLED ? TestRunStore::STATE_CANCELLED : TestRunStore::STATE_FAILED);
        $final['finished_at'] = now()->toIso8601String();
        $final['result'] = $result;
        $final['error'] = $result['error'];
        TestRunStore::write($final);
    }
}
