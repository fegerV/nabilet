<?php

declare(strict_types=1);

namespace Nabilet\Modules\QA\Mcp\Tools;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Nabilet\Modules\QA\Support\TestScenarioRegistry;

#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
#[Name('list_test_scenarios')]
#[Description('Список зарегистрированных тестовых сценариев с режимом (diagnostics/sandbox) и шагами.')]
final class ListTestScenariosTool extends QATool
{
    public static function neededCapability(): string
    {
        return 'agent:tests:read';
    }

    protected function doHandle(Request $request): mixed
    {
        $validated = $request->validate(['mode' => ['sometimes', 'string', 'in:diagnostics,sandbox']]);
        $mode = $validated['mode'] ?? null;
        $scenarios = TestScenarioRegistry::all();
        if (is_string($mode)) {
            $scenarios = array_filter($scenarios, static fn (array $s): bool => $s['mode'] === $mode);
        }

        return Response::structured(['scenarios' => $scenarios]);
    }
}
