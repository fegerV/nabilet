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
#[Name('list_backups')]
#[Description('Список локальных резервных копий: имя, размер, дата, тип, шифрование. Без содержимого и секретов.')]
final class ListBackupsTool extends DiagnosticsTool
{
    protected function section(): string
    {
        return 'backupList';
    }
}
