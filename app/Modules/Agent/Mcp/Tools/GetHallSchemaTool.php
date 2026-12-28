<?php

declare(strict_types=1);

namespace Nabilet\Modules\Agent\Mcp\Tools;

use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
#[Name('get_hall_schema')]
#[Description('Опубликованная версия схемы зала с геометрией. Принимает public_id зала из search_halls (или числовой id для обратной совместимости).')]
final class GetHallSchemaTool extends ContentTool
{
    protected function section(): string
    {
        return 'getHallSchema';
    }
}