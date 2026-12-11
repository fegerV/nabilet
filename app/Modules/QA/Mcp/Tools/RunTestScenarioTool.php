<?php

declare(strict_types=1);

namespace Nabilet\Modules\QA\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Nabilet\Modules\QA\Jobs\RunTestScenarioJob;
use Nabilet\Modules\QA\Support\TestRunStore;
use Nabilet\Modules\QA\Support\TestScenarioRegistry;

#[IsOpenWorld(false)]
#[Name('run_test_scenario')]
#[Description('Поставить в очередь выполнение тестового сценария по его идентификатору из реестра. Сценарии с изменением данных работают только в sandbox.')]
final class RunTestScenarioTool extends QATool
{
    public static function neededCapability(): string
    {
        return 'agent:tests:run';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'scenario' => $schema->string()->description('Идентификатор сценария из list_test_scenarios'),
        ];
    }

    protected function doHandle(Request $request): mixed
    {
        $validated = $request->validate(['scenario' => ['required', 'string']]);
        $scenario = (string) $validated['scenario'];

        $max = max(1, (int) config('qa.max_runs_per_hour', 20));
        if (TestRunStore::countCreatedWithin(3600) >= $max) {
            return Response::error('TEST_RUN_RATE_LIMIT: превышен лимит запусков за час');
        }
        if (! TestScenarioRegistry::exists($scenario)) {
            return Response::error('SCENARIO_UNKNOWN: ' . $scenario);
        }

        $steps = TestScenarioRegistry::get($scenario)['steps'] ?? [];
        $run = TestRunStore::create($scenario, array_values(array_map(
            static fn (string $label): array => ['label' => $label, 'state' => 'pending', 'detail' => ''],
            $steps,
        )), (string) (TestScenarioRegistry::get($scenario)['mode'] ?? ''));

        RunTestScenarioJob::dispatch($run['id'], $scenario, $request->user()?->getAuthIdentifier());

        return Response::structured(['run_id' => $run['id'], 'scenario' => $scenario, 'state' => TestRunStore::STATE_QUEUED]);
    }
}
