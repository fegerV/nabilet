<?php

declare(strict_types=1);

namespace Nabilet\Modules\QA\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Nabilet\Modules\QA\Support\TestRunStore;

#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
#[Name('list_test_runs')]
#[Description('Последние запуски тестов (состояние, сценарий, время).')]
final class ListTestRunsTool extends QATool
{
    public static function neededCapability(): string
    {
        return 'agent:tests:read';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'limit' => $schema->integer()->description('Сколько запусков вернуть (1..50).')->default(10),
        ];
    }

    protected function doHandle(Request $request): mixed
    {
        $validated = $request->validate(['limit' => ['sometimes', 'integer', 'min:1', 'max:50']]);
        $runs = array_map(static fn (array $run): array => [
            'run_id' => $run['id'],
            'scenario' => $run['scenario'],
            'state' => $run['state'],
            'created_at' => $run['created_at'],
            'finished_at' => $run['finished_at'],
        ], TestRunStore::all((int) ($validated['limit'] ?? 10)));

        return Response::structured(['runs' => $runs]);
    }
}
