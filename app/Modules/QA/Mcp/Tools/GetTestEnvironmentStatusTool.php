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
use Nabilet\Modules\QA\Services\TestRunner;

#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
#[Name('get_test_environment_status')]
#[Description('Состояние тестового окружения: включён ли sandbox, отдельная ли БД.')]
final class GetTestEnvironmentStatusTool extends QATool
{
    public static function neededCapability(): string
    {
        return 'agent:tests:read';
    }

    protected function doHandle(Request $request): mixed
    {
        return Response::structured(app(TestRunner::class)->sandboxEnvironment());
    }
}
