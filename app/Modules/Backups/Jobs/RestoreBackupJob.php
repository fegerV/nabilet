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
use Nabilet\Modules\Backups\Services\BackupRestoreGuard;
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
 * До первой записи: общий лок с обновлениями, проверка возможностей хостинга
 * и проверенная страховочная копия БД. Журнал и статус лежат на диске в
 * `storage/framework/backups`, то есть переживают накат БД и перезапуск
 * воркера. Если сбой случился после наката, но до конца замены файлов,
 * БД откатывается из страховочной копии.
 *
 * Безопасность: при ошибке без успешного отката режим обслуживания ОСТАЁТСЯ
 * включённым — система не должна работать на возможно несогласованных данных.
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

    public function handle(
        BackupRestoreService $service,
        BackupRestoreStatus $status,
        BackupRestoreGuard $guard,
    ): void {
        $stages = $this->stages();
        $needsDatabase = $this->target !== 'files';

        // Продолжение после перезапуска воркера: если БД уже накатана, повторный
        // накат опасен (дамп может быть старше текущего состояния) — делаем
        // только файловый этап. Прерванный накат НЕ повторяем автоматически.
        $runId = bin2hex(random_bytes(8));
        $resumeFiles = false;
        $journal = $guard->readJournal();
        if (is_array($journal) && ($journal['state'] ?? '') === 'running'
            && ($journal['file'] ?? '') === $this->file) {
            $dbState = (string) ($journal['stages']['database']['state'] ?? '');
            if ($dbState === 'done' && $this->target !== 'database') {
                $resumeFiles = true;
                $runId = (string) ($journal['run_id'] ?? $runId);
            } elseif ($dbState === 'running' || $dbState === 'failed') {
                $status->begin($this->file, $this->target, $stages);
                $status->finish(false, [
                    'error_message' => 'Предыдущее восстановление прервано во время наката базы. Повторный автоматический накат запрещён.',
                    'next_action' => 'Проверьте состояние базы и страховочную копию в журнале восстановления, затем запустите восстановление вручную.',
                ]);

                return;
            }
        }

        $status->begin($this->file, $this->target, $stages);
        Log::channel('security')->info('Restore queued job started', [
            'file' => $this->file,
            'target' => $this->target,
            'user_id' => $this->userId,
            'run_id' => $runId,
            'resume_files' => $resumeFiles,
        ]);

        // Общий лок с обновлениями: обновление и восстановление не должны
        // менять данные одновременно; он же защищает от двойного клика.
        $outcome = $guard->runExclusive(function () use (
            $service, $status, $guard, $needsDatabase, $resumeFiles, $runId,
        ): array {
            $guard->beginJournal($runId, $this->file, $this->target, ['resume_files' => $resumeFiles]);

            $preflight = $guard->preflight($needsDatabase && ! $resumeFiles);
            $failedChecks = array_values(array_filter($preflight['checks'], static fn (array $c): bool => ! $c['ok']));
            if ($preflight['ok'] !== true) {
                $reason = 'Предполётная проверка не пройдена: ' . implode('; ', array_map(
                    static fn (array $c): string => $c['name'] . ' (' . $c['detail'] . ')',
                    $failedChecks,
                ));
                $guard->finishJournal(false, null, $reason);
                $status->finish(false, [
                    'error' => $reason,
                    'next_action' => 'Устраните причину (PHP CLI, mysql/mysqldump, место на диске) и повторите восстановление.',
                ]);

                return ['ok' => false, 'maintenance' => false];
            }

            // Страховочная копия создаётся ДО первой записи и проверяется.
            $safety = null;
            if ($needsDatabase && ! $resumeFiles) {
                try {
                    $safety = $guard->createSafetyDump($runId);
                    $guard->markStage('safety', 'done', 'страховочная копия БД проверена');
                } catch (\Throwable $e) {
                    $reason = 'Страховочная копия базы не создана, восстановление не начиналось: ' . $e->getMessage();
                    $guard->finishJournal(false, null, $reason);
                    $status->finish(false, [
                        'error' => $reason,
                        'next_action' => 'Проверьте mysqldump и свободное место на диске, затем повторите.',
                    ]);

                    return ['ok' => false, 'maintenance' => false];
                }
            }

            /** @var MaintenanceMode $maintenance */
            $maintenance = app(MaintenanceMode::class);
            $maintenance->activate([
                'secret' => bin2hex(random_bytes(32)),
                'time' => time(),
                'message' => 'Восстановление из резервной копии. Пожалуйста, подождите.',
                'retry' => 30,
            ]);

            $dbWritten = $resumeFiles;
            $filesWritten = false;
            $lastError = '';
            $report = static function (string $stage, int $percent, string $state, string $detail = '')
                use ($status, $guard, &$dbWritten, &$filesWritten): void {
                if ($stage === BackupRestoreStatus::STAGE_DATABASE && $state === 'running') {
                    $dbWritten = true;
                }
                if ($stage === BackupRestoreStatus::STAGE_FILES && $state === 'running') {
                    $filesWritten = true;
                }
                $guard->markStage($stage, $state, $detail);
                $status->progress($stage, $state, $percent, $detail);
            };

            try {
                $result = $service->restore(
                    $this->file,
                    $resumeFiles ? 'files' : $this->target,
                    $report,
                );

                $status->progress(BackupRestoreStatus::STAGE_CACHE, 'running', 0, 'Очистка кешей');
                foreach (['cache:clear', 'config:clear', 'route:clear', 'view:clear'] as $command) {
                    Artisan::call($command);
                }
                $status->progress(BackupRestoreStatus::STAGE_CACHE, 'done', 100, 'Кеши сброшены');
            } catch (\Throwable $e) {
                $lastError = $e->getMessage();
                $rollback = 'not_needed';
                if ($dbWritten && $safety !== null) {
                    $rollback = $guard->rollbackDatabase($safety['path']) ? 'ok' : 'failed';
                }

                Log::error('Restore failed', [
                    'file' => $this->file,
                    'target' => $this->target,
                    'exception' => $lastError,
                    'rollback' => $rollback,
                ]);
                $guard->finishJournal(false, $safety, $lastError . '; rollback=' . $rollback);

                // Откат вернул согласованное состояние и файлы не трогались —
                // можно снять обслуживание. Иначе оставляем паузу и даём действие.
                $maintenanceOff = $rollback === 'ok' && ! $filesWritten;
                if ($maintenanceOff) {
                    $maintenance->deactivate();
                }
                $status->finish(false, [
                    'error' => $lastError,
                    'rollback' => $rollback,
                    'safety_backup' => $safety['name'] ?? null,
                    'next_action' => $maintenanceOff
                        ? 'База возвращена к состоянию до восстановления. Повторите операцию с другой копией.'
                        : 'Сайт остался в режиме обслуживания. Проверьте журнал и страховочную копию, затем снимите обслуживание или повторите восстановление.',
                ]);

                return ['ok' => false, 'maintenance' => ! $maintenanceOff];
            }

            $maintenance->deactivate();
            $guard->finishJournal(true, $safety);
            $status->finish(true, $result + [
                'safety_backup' => $safety['name'] ?? null,
                'verification' => 'restore_completed_and_verified',
            ]);
            Log::channel('security')->info('Restore finished', [
                'file' => $this->file,
                'target' => $this->target,
                'user_id' => $this->userId,
                'run_id' => $runId,
                'result' => $result,
            ]);

            return ['ok' => true, 'maintenance' => false];
        });

        if ($outcome === null) {
            // Лок занят обновлением или параллельным восстановлением.
            $status->finish(false, [
                'error_message' => 'Одновременно выполняется обновление или другое восстановление.',
                'next_action' => 'Дождитесь завершения текущей операции и повторите.',
            ]);
            Log::warning('Restore skipped: global lock is busy', ['file' => $this->file]);
        }
    }

    /** @return list<array{string, string}> */
    private function stages(): array
    {
        $stages = [[BackupRestoreStatus::STAGE_VERIFY, 'Проверка архива']];
        if ($this->target !== 'files') {
            $stages[] = [BackupRestoreStatus::STAGE_DATABASE, 'Восстановление базы данных'];
        }
        if ($this->target !== 'database') {
            $stages[] = [BackupRestoreStatus::STAGE_FILES, 'Восстановление файлов'];
        }
        $stages[] = [BackupRestoreStatus::STAGE_CACHE, 'Сброс кешей'];

        return $stages;
    }
}
