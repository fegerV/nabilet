<?php

declare(strict_types=1);

namespace Nabilet\Modules\QA\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Nabilet\Modules\QA\Jobs\RunTestSuiteJob;
use Nabilet\Modules\QA\Support\TestRunStore;
use Nabilet\Modules\QA\Support\TestScenarioRegistry;

#[IsOpenWorld(false)]
#[Name('run_test_suite')]
#[Description('Поставить в очередь набор сценариев. Возвращает id запуска набора.')]
final class RunTestSuiteTool extends QATool
{
    public static function neededCapability(): string
    {
        return 'agent:tests:run';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'scenarios' => $schema->array()->items($schema->string())->description('Список идентификаторов сценариев'),
        ];
    }

    protected function doHandle(Request $request): mixed
    {
        $validated = $request->validate([
            'scenarios' => ['required', 'array', 'min:1', 'max:20'],
            'scenarios.*' => ['required', 'string'],
        ]);
        $scenarios = array_values(array_unique($validated['scenarios']));
        $max = max(1, (int) config('qa.max_runs_per_hour', 20));
        if (TestRunStore::countCreatedWithin(3600) >= $max) {
            return Response::error('TEST_RUN_RATE_LIMIT: превышен лимит запусков за час');
        }
        foreach ($scenarios as $scenario) {
            if (! TestScenarioRegistry::exists($scenario)) {
                return Response::error('SCENARIO_UNKNOWN: ' . $scenario);
            }
        }

        $suiteId = TestRunStore::newId();
        $suite = [
            'id' => $suiteId,
            'scenario' => 'suite',
            'mode' => 'suite',
            'suite' => true,
            'state' => TestRunStore::STATE_QUEUED,
            'steps' => array_map(static fn (string $s): array => ['label' => $s, 'state' => 'pending', 'detail' => ''], $scenarios),
            'current_step' => null,
            'progress' => 0,
            'heartbeat_at' => now()->toIso8601String(),
            'started_at' => null,
            'finished_at' => null,
            'result' => null,
            'error' => null,
            'created_at' => now()->toIso8601String(),
        ];
        TestRunStore::write($suite);
        RunTestSuiteJob::dispatch($suiteId, $scenarios, $request->user()?->getAuthIdentifier());

        return Response::structured(['run_id' => $suiteId, 'state' => TestRunStore::STATE_QUEUED, 'scenarios' => $scenarios]);
    }
}
