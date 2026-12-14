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
#[Name('get_test_artifacts')]
#[Description('Список артефактов запуска (скриншоты, вложения). В текущей реализации артефакты не создаются — возвращается пустой список.')]
final class GetTestArtifactsTool extends QATool
{
    public static function neededCapability(): string
    {
        return 'agent:tests:read';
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
        if (TestRunStore::read((string) $validated['run_id']) === null) {
            return Response::error('TEST_RUN_NOT_FOUND');
        }

        return Response::structured(['run_id' => $validated['run_id'], 'artifacts' => []]);
    }
}
