<?php

declare(strict_types=1);

namespace Nabilet\Modules\QA\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Служебная задача-«проба» для сценария sandbox.queue_roundtrip: записывает
 * маркер-файл, доказывая, что очередь реально исполнила задачу.
 */
final class QueueProbeJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;
    public int $timeout = 60;

    public function __construct(public readonly string $markerPath)
    {
    }

    public function handle(): void
    {
        $dir = dirname($this->markerPath);
        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            return;
        }
        @file_put_contents($this->markerPath, now()->toIso8601String());
    }
}
