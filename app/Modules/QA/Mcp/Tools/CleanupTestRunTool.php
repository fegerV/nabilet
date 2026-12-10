<?php

declare(strict_types=1);

namespace Nabilet\Modules\QA\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Nabilet\Modules\QA\Services\TestRunner;
use Nabilet\Modules\QA\Support\TestRunStore;
use Nabilet\Modules\QA\Support\TestScenarioRegistry;

#[IsOpenWorld(false)]
#[Name('cleanup_test_run')]
#[Description('Удалить данные sandbox-запуска после разбора. Доступно только в sandbox.')]
final class CleanupTestRunTool extends QATool
{
    public static function neededCapability(): string
    {
        return 'agent:tests:run';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'run_id' => $schema->string()->description('Идентификатор запуска'),
        ];
    }

    protected function doHandle(Request $request): mixed
    {
        $validated = $request->validate(['run_id' => ['required', 'string', 'regex:/^[a-f0-9]{16}$/']]);
        $run = TestRunStore::read((string) $validated['run_id']);
        if ($run === null) {
            return Response::error('TEST_RUN_NOT_FOUND');
        }
        if (in_array($run['state'], [TestRunStore::STATE_QUEUED, TestRunStore::STATE_RUNNING], true)) {
            return Response::error('TEST_RUN_ACTIVE: отмените запуск перед удалением');
        }
        if (($run['mode'] ?? '') !== TestScenarioRegistry::MODE_SANDBOX && ($run['mode'] ?? '') !== 'suite') {
            return Response::error('CLEANUP_ONLY_SANDBOX');
        }
        $env = app(TestRunner::class)->sandboxEnvironment();
        if (! $env['enabled']) {
            return Response::error('SANDBOX_NOT_CONFIGURED');
        }
        TestRunStore::delete((string) $validated['run_id']);

        return Response::structured(['run_id' => $validated['run_id'], 'deleted' => true]);
    }
}
