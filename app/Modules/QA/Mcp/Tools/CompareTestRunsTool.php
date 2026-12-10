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
#[Name('compare_test_runs')]
#[Description('Сравнение двух запусков одного сценария: состояния шагов и итоги.')]
final class CompareTestRunsTool extends QATool
{
    public static function neededCapability(): string
    {
        return 'agent:tests:read';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'run_a' => $schema->string()->description('Первый запуск'),
            'run_b' => $schema->string()->description('Второй запуск'),
        ];
    }

    protected function doHandle(Request $request): mixed
    {
        $validated = $request->validate([
            'run_a' => ['required', 'string', 'regex:/^[a-f0-9]{16}$/'],
            'run_b' => ['required', 'string', 'regex:/^[a-f0-9]{16}$/'],
        ]);
        $a = TestRunStore::read((string) $validated['run_a']);
        $b = TestRunStore::read((string) $validated['run_b']);
        if ($a === null || $b === null) {
            return Response::error('TEST_RUN_NOT_FOUND');
        }

        $diffs = [];
        $count = max(count($a['steps']), count($b['steps']));
        for ($i = 0; $i < $count; $i++) {
            $sa = $a['steps'][$i] ?? ['state' => 'missing', 'detail' => ''];
            $sb = $b['steps'][$i] ?? ['state' => 'missing', 'detail' => ''];
            if ($sa['state'] !== $sb['state'] || $sa['detail'] !== $sb['detail']) {
                $diffs[] = [
                    'step' => $i + 1,
                    'label' => $sa['label'] ?? $sb['label'] ?? (string) ($i + 1),
                    'run_a' => $sa,
                    'run_b' => $sb,
                ];
            }
        }

        return Response::structured([
            'run_a' => ['run_id' => $a['id'], 'state' => $a['state']],
            'run_b' => ['run_id' => $b['id'], 'state' => $b['state']],
            'differences' => $diffs,
        ]);
    }
}
