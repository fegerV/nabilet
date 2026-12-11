<?php

declare(strict_types=1);

namespace Nabilet\Modules\QA\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Nabilet\Modules\QA\Support\TestRunStore;

#[IsOpenWorld(false)]
#[Name('cancel_test_run')]
#[Description('Отменить запуск (если он ещё не завершён).')]
final class CancelTestRunTool extends QATool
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
        if (in_array($run['state'], [TestRunStore::STATE_DONE, TestRunStore::STATE_FAILED, TestRunStore::STATE_CANCELLED], true)) {
            return Response::error('TEST_RUN_ALREADY_FINISHED');
        }
        $run['state'] = TestRunStore::STATE_CANCELLED;
        $run['finished_at'] = now()->toIso8601String();
        $run['error'] = 'cancelled';
        TestRunStore::write($run);

        return Response::structured(['run_id' => $run['id'], 'state' => TestRunStore::STATE_CANCELLED]);
    }
}
