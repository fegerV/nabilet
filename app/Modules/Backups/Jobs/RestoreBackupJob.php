<?php

declare(strict_types=1);

namespace Nabilet\Modules\Backups\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Nabilet\Modules\Backups\Services\BackupRestoreService;
use Nabilet\Modules\Backups\Services\BackupRestoreStatus;

/**
 * Тяжёлое восстановление вне HTTP-запроса.
 *
 * Накат дампа БД и замена медиа могут превышать таймаут шаред-хостинга,
 * поэтому контроллер только ставит эту задачу в очередь (как `RunBackupJob`).
 * На время деструктивной фазы включается режим обслуживания, чтобы продажи и
 * webhook'и не писали в БД во время её замены.
 *
 * Безопасность: при ошибке режим обслуживания ОСТАЁТСЯ включённым — система
 * не должна работать на возможно частично восстановленной/несогласованной БД.
 */
final class RestoreBackupJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;
    public int $timeout = 1800;

    public function __construct(
        public readonly string $file,
        public readonly string $target,
        public readonly ?int $userId = null,
    ) {}

    public function handle(BackupRestoreService $service, BackupRestoreStatus $status): void
    {
        // Этапы зависят от цели: для `database` файлового этапа нет, для
        // `files` — нет БД. Проверка и сброс кешей есть всегда.
        $stages = [[BackupRestoreStatus::STAGE_VERIFY, 'Проверка архива']];
        if ($this->target !== 'files') {
            $stages[] = [BackupRestoreStatus::STAGE_DATABASE, 'Восстановление базы данных'];
        }
        if ($this->target !== 'database') {
            $stages[] = [BackupRestoreStatus::STAGE_FILES, 'Восстановление файлов'];
        }
        $stages[] = [BackupRestoreStatus::STAGE_CACHE, 'Сброс кешей'];

        $status->begin($this->file, $this->target, $stages);
        Log::channel('security')->info('Restore queued job started', [
            'file' => $this->file,
            'target' => $this->target,
            'user_id' => $this->userId,
        ]);

        /** @var MaintenanceMode $maintenance */
        $maintenance = app(MaintenanceMode::class);

        $maintenance->activate([
            'secret' => bin2hex(random_bytes(32)),
            'time' => time(),
            'message' => 'Восстановление из резервной копии. Пожалуйста, подождите.',
            'retry' => 30,
        ]);

        $report = static function (string $stage, int $percent, string $state, string $detail = '') use ($status): void {
            $status->progress($stage, $state, $percent, $detail);
        };

        try {
            $result = $service->restore($this->file, $this->target, $report);

            // После восстановления БД/файлов сбрасываем кеши.
            $status->progress(BackupRestoreStatus::STAGE_CACHE, 'running', 0, 'Очистка кешей');
            foreach (['cache:clear', 'config:clear', 'route:clear', 'view:clear'] as $command) {
                Artisan::call($command);
            }
            $status->progress(BackupRestoreStatus::STAGE_CACHE, 'done', 100, 'Кеши сброшены');
        } catch (\Throwable $e) {
            // Оставляем режим обслуживания включённым: система не должна работать
            // на возможно частично восстановленной/несогласованной БД.
            Log::error('Restore failed', [
                'file' => $this->file,
                'target' => $this->target,
                'exception' => $e->getMessage(),
            ]);
            $status->finish(false, ['error' => $e->getMessage()]);

            throw $e;
        }

        $maintenance->deactivate();
        $status->finish(true, $result);
        Log::channel('security')->info('Restore finished', [
            'file' => $this->file,
            'target' => $this->target,
            'user_id' => $this->userId,
            'result' => $result,
        ]);
    }
}
