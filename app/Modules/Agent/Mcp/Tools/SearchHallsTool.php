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
#[Name('search_halls')]
#[Description('Поиск залов по названию; возвращает public_id зала, который можно передать в get_hall_schema как hall_id.')]
final class SearchHallsTool extends ContentTool
{
    protected function section(): string
    {
        return 'searchHalls';
    }
}