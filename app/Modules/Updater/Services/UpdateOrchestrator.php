<?php

declare(strict_types=1);

namespace Nabilet\Modules\Updater\Services;

use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Nabilet\Modules\Backups\Jobs\RunBackupJob;
use Nabilet\Modules\Backups\Services\YandexDiskSettings;
use Nabilet\Modules\Updater\Jobs\RunLocalBackupJob;
use Nabilet\Core\Errors\AppError;
use Nabilet\Core\Errors\ConflictError;
use Nabilet\Core\Errors\ValidationError;
use Nabilet\Modules\System\Services\HealthProbe;
use Nabilet\Modules\System\Services\InstalledRelease;
use Nabilet\Modules\Updater\Domain\MigrationState;
use Nabilet\Modules\Updater\Domain\ReleaseManifest;
use Nabilet\Modules\Updater\Domain\UpdateStatus;
use Nabilet\Modules\Updater\Models\SystemUpdate;

/**
 * Конечный автомат обновления: один тик = один переход.
 *
 * Два правила, без которых механизм ломается на шаред-хостинге:
 *   1. Тяжёлая работа НЕ делается в HTTP. Запрос только создаёт запись и
 *      возвращает 202; скачивание, распаковка, подмена и миграции идут в cron.
 *   2. После подмены файлов текущий PHP-процесс ещё держит старый код в памяти.
 *      Поэтому `migrate` и очистка кеша выполняются СЛЕДУЮЩИМ тиком — новым
 *      процессом с новым autoload-ом.
 */
final class UpdateOrchestrator
{
    public function __construct(
        private readonly UpdateStorage $storage,
        private readonly UpdateJournal $journal,
        private readonly UpdateFeed $feed,
        private readonly ManifestVerifier $verifier,
        private readonly ArchiveDownloader $downloader,
        private readonly ReleaseExtractor $extractor,
        private readonly UpdatePreflight $preflight,
        private readonly UpdateApplier $applier,
        private readonly HealthProbe $probe,
        private readonly YandexDiskSettings $backups,
        private readonly LocalBackupStatus $localBackup,
    ) {
    }

    /** @return array<string, mixed> */
    public function check(bool $force = false): array
    {
        $release = app(InstalledRelease::class)->identity();
        $result = $this->feed->check($force);
        $result['current_commit'] = $release['commit'];
        $maxAge = (int) config('updates.heartbeat_max_age_seconds', 180);
        $result['executor_ready'] = $this->storage->heartbeatFresh($maxAge);
        $result['executor_message'] = $result['executor_ready']
            ? 'Планировщик работает.'
            : sprintf('Планировщик не запускался больше %d секунд. Проверьте однократную настройку cron.', $maxAge);

        return $result;
    }

    /**
     * @param array{version: string, source: string, file?: string, checksum?: string} $data
     */
    public function start(array $data, int $actorId): SystemUpdate
    {
        // Проверка «нет активного обновления» и создание записи обязаны быть
        // одной критической секцией: два администратора могли одновременно
        // пройти проверку и запустить два обновления.
        $result = $this->storage->withGlobalLock(fn (): SystemUpdate => $this->startLocked($data, $actorId));
        if ($result === null) {
            throw new ConflictError('Обновление уже выполняется.', 'UPDATE_IN_PROGRESS', ['reason' => 'lock_busy']);
        }

        return $result;
    }

    /** @param array{version: string, source: string, file?: string, checksum?: string} $data */
    private function startLocked(array $data, int $actorId): SystemUpdate
    {
        if (SystemUpdate::query()->whereIn('status', UpdateStatus::ACTIVE)->exists()) {
            throw new ConflictError('Обновление уже выполняется.', 'UPDATE_IN_PROGRESS', ['reason' => 'active_update']);
        }

        $this->storage->ensureRecoveryScript();

        $current = (string) config('nabilet.version', '0.0.0');
        $version = (string) $data['version'];
        $source = (string) $data['source'];

        if ($source === SystemUpdate::SOURCE_FEED) {
            $manifest = $this->feed->fetch();
            $this->verifier->verify($manifest);
            if (! hash_equals($manifest->version, $version) || ! app(InstalledRelease::class)->accepts($manifest)) {
                throw new ValidationError(['version' => ['Выбранный релиз не применим к текущей версии.']]);
            }
        } elseif ($source === SystemUpdate::SOURCE_UPLOAD) {
            $file = basename((string) ($data['file'] ?? ''));
            $checksum = strtolower((string) ($data['checksum'] ?? ''));
            if ($file === '' || preg_match('/^[a-f0-9]{64}$/', $checksum) !== 1) {
                throw new ValidationError(['file' => ['Укажите архив и корректный SHA-256.']]);
            }
            $path = $this->storage->uploads() . '/' . $file;
            if (! is_file($path)) {
                throw new ValidationError(['file' => ['Загруженный архив не найден.']]);
            }
            $this->downloader->verifyHash($path, $checksum);

            // Подписанный пакет несёт манифест рядом с архивом. Версия берётся
            // из манифеста, а не из тела запроса: клиент не должен выбирать,
            // какой релиз устанавливается.
            $uploaded = $this->storedUploadManifest($checksum);
            if ($uploaded !== null) {
                $this->verifier->verify($uploaded);
                if (! hash_equals($uploaded->sha256, $checksum)) {
                    throw new ValidationError(['checksum' => ['SHA-256 не совпадает с манифестом.']]);
                }
                if (! app(InstalledRelease::class)->accepts($uploaded)) {
                    throw new ValidationError(['version' => ['Релиз не применим к установленной сборке.']]);
                }
                if (! hash_equals($uploaded->version, $version)) {
                    throw new ValidationError(['version' => ['Версия не совпадает с манифестом.']]);
                }
            }
        } else {
            throw new ValidationError(['source' => ['Неизвестный источник обновления.']]);
        }

        $this->storage->ensureDirectories(0);

        $update = SystemUpdate::query()->create([
            'from_version' => $current,
            'to_version' => $version,
            'source' => $source,
            'status' => UpdateStatus::PREPARING,
            'step' => 'created',
            'artifact' => $source === SystemUpdate::SOURCE_FEED ? $manifest->artifact : $file,
            'artifact_sha256' => $source === SystemUpdate::SOURCE_FEED ? $manifest->sha256 : $checksum,
            'backup_status' => null,
            'actor_id' => $actorId,
            'started_at' => now(),
        ]);

        $this->journal->begin((int) $update->id, [
            'from_version' => $current,
            'to_version' => $version,
            'source' => $source,
            'artifact_sha256' => (string) $update->artifact_sha256,
        ]);

        if ($source === SystemUpdate::SOURCE_FEED) {
            $this->journal->record((int) $update->id, 'release_selected', [
                'status' => 'done',
                'manifest' => $manifest->toArray() + ['signature' => $manifest->signature],
            ]);
        } elseif ($source === SystemUpdate::SOURCE_UPLOAD
            && ($signed = $this->storedUploadManifest((string) $update->artifact_sha256)) !== null) {
            $this->journal->record((int) $update->id, 'release_selected', [
                'status' => 'done',
                'manifest' => $signed->toArray() + ['signature' => $signed->signature],
            ]);
        }

        $backup = $this->preflight->backupState();
        if ((bool) config('updates.require_backup', true)) {
            if ($backup['disk_connected']) {
                RunBackupJob::dispatch('full', $actorId)->onConnection(config('queue.default') === 'sync' ? 'database' : config('queue.default'));
                $update->backup_status = 'queued';
                $update->step = 'waiting_backup';
            } elseif ((bool) config('updates.allow_local_backup', true)) {
                // Диск не подключён — делаем локальный полный бэкап в очередь,
                // чтобы mysqldump не выполнялся внутри HTTP-запроса.
                $this->localBackup->recordQueued((int) $update->id);
                RunLocalBackupJob::dispatch((int) $update->id, $actorId)->onConnection(config('queue.default') === 'sync' ? 'database' : config('queue.default'));
                $update->backup_status = 'queued_local';
                $update->step = 'waiting_backup';
            } else {
                $update->status = UpdateStatus::FAILED;
                $update->step = 'error';
                $update->error = 'Нет свежей полной копии, локальные бэкапы запрещены настройками.';
                $update->finished_at = now();
            }
        }

        $update->save();
        $this->writeState($update);

        if ((string) $update->status === UpdateStatus::FAILED) {
            Log::channel('alerts')->warning('self-update: старт заблокирован', [
                'update_id' => $update->id,
                'message' => $update->error,
            ]);

            return $update;
        }

        Log::channel('security')->info('Обновление системы запущено', [
            'update_id' => $update->id,
            'from_version' => $current,
            'to_version' => $version,
            'source' => $source,
            'user_id' => $actorId,
        ]);

        return $update;
    }

    /**
     * Один шаг автомата из крона.
     *
     * @return array{handled: bool, update_id?: int, status?: string, message?: string}
     */
    public function tick(): array
    {
        // Один тик на весь сайт: параллельные schedule:run не должны оба
        // захватывать один и тот же шаг или крутить откат.
        $result = $this->storage->withGlobalLock(function (): array {
            $this->storage->touchHeartbeat();
            $this->recoverInterrupted();
            $this->reportStuck();

            return $this->tickLocked();
        });

        return $result ?? ['handled' => false, 'message' => 'Другое обновление уже выполняется.'];
    }

    /**
     * Обновление, прерванное SIGKILL/перезапуском PHP, оставалось в APPLYING
     * навсегда: блокировка истекала, а статус — нет. Переводим его в состояние,
     * из которого планировщик сможет инициировать откат.
     *
     * VERIFYING сюда намеренно не входит: проверка только читает состояние и
     * идемпотентна, поэтому следующий тик просто повторит её. Объявлять такое
     * обновление failed_after_swap опасно: после завершённых миграций откат
     * файлов заблокирован до восстановления БД, и рабочий сайт остался бы
     * закрытым навсегда.
     */
    private function recoverInterrupted(): void
    {
        $staleMinutes = max(5, (int) config('updates.lock_stale_minutes', 15));
        // `locked_at` снимается на границе тиков по дизайну (каждый тик — новый
        // процесс), поэтому его отсутствие НЕ признак прерывания. Истинный
        // признак — давность последнего сохранения статуса: нормальный тик
        // обновляет `updated_at`, а SIGKILL оставляет старую метку.
        $stale = SystemUpdate::query()
            ->whereIn('status', [UpdateStatus::APPLYING, UpdateStatus::MIGRATING])
            ->where('updated_at', '<=', now()->subMinutes($staleMinutes))
            ->orderBy('id')
            ->get();

        foreach ($stale as $update) {
            /** @var SystemUpdate $update */
            if (! UpdateStatus::canTransition((string) $update->status, UpdateStatus::FAILED_AFTER_SWAP)) {
                continue;
            }
            $previousStatus = (string) $update->status;
            $previousStep = $update->step === null ? null : (string) $update->step;
            // Таймер автоотката стартует от последнего реального прогресса,
            // а не от момента обнаружения: иначе простой процесса добавлял бы
            // к недоступности сайта ещё и auto_rollback_after_minutes.
            $lastProgress = $update->updated_at ?? now();
            $update->status = UpdateStatus::FAILED_AFTER_SWAP;
            $update->step = 'interrupted_by_process_exit';
            $update->error = 'Обновление прервано завершением процесса; требуется откат.';
            $update->finished_at = $lastProgress;
            $update->save();
            $this->writeState($update);
            Log::channel('alerts')->warning('self-update: обнаружено прерванное обновление', [
                'update_id' => $update->id,
                'status' => $previousStatus,
                'step' => $previousStep,
            ]);
        }
    }

    /** @return array{handled: bool, update_id?: int, status?: string, message?: string} */
    private function tickLocked(): array
    {
        $staleMinutes = max(5, (int) config('updates.lock_stale_minutes', 15));
        /** @var SystemUpdate|null $update */
        $update = DB::transaction(function () use ($staleMinutes): ?SystemUpdate {
            /** @var SystemUpdate|null $candidate */
            $candidate = SystemUpdate::query()
                ->whereIn('status', UpdateStatus::ACTIVE)
                ->where(static function ($q) use ($staleMinutes): void {
                    $q->whereNull('locked_at')->orWhere('locked_at', '<', now()->subMinutes($staleMinutes));
                })
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if ($candidate !== null) {
                $candidate->locked_at = now();
                $candidate->save();
            }

            return $candidate;
        });

        if ($update === null) {
            return $this->autoRollbackStuck();
        }

        try {
            $result = match ((string) $update->status) {
                UpdateStatus::PREPARING => $this->prepare($update),
                UpdateStatus::READY => $this->apply($update),
                UpdateStatus::MIGRATING => $this->migrate($update),
                UpdateStatus::VERIFYING => $this->verify($update),
                UpdateStatus::ROLLING_BACK => $this->rollBack($update),
                default => ['handled' => false],
            };
        } catch (\Throwable $e) {
            report($e);
            $afterSwap = in_array((string) $update->status, [
                UpdateStatus::APPLYING,
                UpdateStatus::MIGRATING,
                UpdateStatus::VERIFYING,
            ], true);
            $this->fail($update, $e->getMessage(), $afterSwap);

            $result = ['handled' => true, 'status' => (string) $update->status, 'message' => $e->getMessage()];
        } finally {
            $update->locked_at = null;
            $update->save();
        }

        return $result + ['update_id' => (int) $update->id];
    }

    /**
     * Если после замены файлов что-то пошло не так, сайт остаётся в режиме
     * обслуживания — а значит, админка с кнопкой «Откатить» тоже недоступна.
     * Поэтому по истечении таймаута откат инициирует сам планировщик.
     *
     * @return array{handled: bool, update_id?: int, status?: string, message?: string}
     */
    private function autoRollbackStuck(): array
    {
        $minutes = (int) config('updates.auto_rollback_after_minutes', 10);
        if ($minutes <= 0) {
            return ['handled' => false];
        }

        /** @var SystemUpdate|null $stuck */
        $stuck = SystemUpdate::query()
            ->where('status', UpdateStatus::FAILED_AFTER_SWAP)
            ->where('finished_at', '<=', now()->subMinutes($minutes))
            ->orderByDesc('id')
            ->first();

        if ($stuck === null) {
            return ['handled' => false];
        }

        try {
            // Автооткат обязан проходить те же проверки, что и ручной: иначе
            // он снял бы код до устаревшей версии при уже применённых миграциях.
            $this->assertRollbackAllowed($stuck);
        } catch (ConflictError $e) {
            // Режим обслуживания НЕ снимаем: совместимость кода и БД не подтверждена.
            Log::channel('alerts')->error('self-update: автоматический откат заблокирован', [
                'update_id' => $stuck->id,
                'code' => $e->errorCode,
                'message' => $e->getMessage(),
            ]);

            return ['handled' => false, 'update_id' => (int) $stuck->id, 'status' => (string) $stuck->status, 'message' => $e->getMessage()];
        }

        $this->transition($stuck, UpdateStatus::ROLLING_BACK, 'auto_rollback');

        Log::channel('alerts')->warning('self-update: автоматический откат после ошибки', [
            'update_id' => $stuck->id,
        ]);

        return [
            'handled' => true,
            'update_id' => (int) $stuck->id,
            'status' => UpdateStatus::ROLLING_BACK,
            'message' => 'Автоматический откат после таймаута',
        ];
    }

    public function cancel(int $updateId): void
    {
        $this->storage->withGlobalLock(function () use ($updateId): void {
            $this->cancelLocked($updateId);
        });
    }

    private function cancelLocked(int $updateId): void
    {
        /** @var SystemUpdate $update */
        $update = SystemUpdate::query()->findOrFail($updateId);
        if (! in_array((string) $update->status, [UpdateStatus::PREPARING, UpdateStatus::READY], true)) {
            throw new ConflictError('Обновление уже нельзя отменить.', 'UPDATE_NOT_CANCELLABLE');
        }

        $this->transition($update, UpdateStatus::CANCELLED, 'cancelled');
        $update->finished_at = now();
        $update->save();
        $this->writeState($update);

        Log::channel('security')->info('Обновление системы отменено', ['update_id' => $updateId]);
    }

    /**
     * Единая проверка допустимости отката для ручного, автоматического и
     * аварийного контуров. Раньше autoRollbackStuck обходил её и мог откатить
     * файлы после применённых миграций или поверх более новой версии.
     */
    private function assertRollbackAllowed(SystemUpdate $update): void
    {
        if (! in_array((string) $update->status, [UpdateStatus::DONE, UpdateStatus::FAILED_AFTER_SWAP], true)) {
            throw new ConflictError('Откат доступен только после обновления или ошибки после замены файлов.', 'UPDATE_NOT_ROLLBACKABLE');
        }

        $latestId = (int) SystemUpdate::query()
            ->whereIn('status', [UpdateStatus::DONE, UpdateStatus::FAILED_AFTER_SWAP, UpdateStatus::ROLLED_BACK])
            ->max('id');
        if ((int) $update->id !== $latestId) {
            throw new ConflictError(
                'Нельзя откатить устаревшее обновление: после него были установлены другие версии.',
                'UPDATE_STALE_ROLLBACK',
                ['update_id' => (int) $update->id, 'latest_update_id' => $latestId],
            );
        }

        $state = $this->journal->migrationState((int) $update->id);
        if (! MigrationState::allowsFilesRollback($state)) {
            $backupState = $this->localBackup->latest();
            $backupFile = '';
            $restoreAvailable = false;
            if (is_array($backupState) && (int) ($backupState['update_id'] ?? 0) === (int) $update->id
                && ($backupState['status'] ?? '') === 'success') {
                $backupFile = (string) ($backupState['file'] ?? '');
                $restoreAvailable = $backupFile !== ''
                    && is_file(storage_path('app/backups/' . basename($backupFile)));
            }

            throw new ConflictError(
                'Миграции находятся в состоянии ' . $state . '. Откат файлов возможен только после восстановления БД из страховочной копии.',
                'UPDATE_ROLLBACK_REQUIRES_DB_RESTORE',
                [
                    'update_id' => (int) $update->id,
                    'migration_state' => $state,
                    'restore_available' => $restoreAvailable,
                    'restore_archive' => $restoreAvailable ? basename($backupFile) : null,
                ],
            );
        }

        if (SystemUpdate::query()->whereIn('status', UpdateStatus::ACTIVE)->exists()) {
            throw new ConflictError('Другое обновление уже выполняется.', 'UPDATE_IN_PROGRESS');
        }
    }

    /** Поставить откат в очередь тика (не выполнять в HTTP-запросе). */
    public function requestRollback(int $updateId): SystemUpdate
    {
        $result = $this->storage->withGlobalLock(fn (): SystemUpdate => $this->requestRollbackLocked($updateId));
        if ($result === null) {
            throw new ConflictError('Обновление уже выполняется.', 'UPDATE_IN_PROGRESS');
        }

        return $result;
    }

    private function requestRollbackLocked(int $updateId): SystemUpdate
    {
        /** @var SystemUpdate $update */
        $update = SystemUpdate::query()->findOrFail($updateId);
        $this->assertRollbackAllowed($update);

        $this->transition($update, UpdateStatus::ROLLING_BACK, 'rollback_queued');

        return $update;
    }

    /** @return array{data: list<array<string, mixed>>} */
    public function history(int $limit = 20): array
    {
        $rows = SystemUpdate::query()->orderByDesc('id')->limit(max(1, min(50, $limit)))->get();
        $data = [];

        foreach ($rows as $u) {
            /** @var SystemUpdate $u */
            $data[] = [
                'id' => (int) $u->id,
                'from_version' => (string) $u->from_version,
                'to_version' => (string) $u->to_version,
                'status' => (string) $u->status,
                'source' => (string) $u->source,
                'started_at' => $u->started_at?->toIso8601String(),
                'finished_at' => $u->finished_at?->toIso8601String(),
                'error' => $u->error,
            ];
        }

        return ['data' => $data];
    }

    /** @return array<string, mixed> */
    private function prepare(SystemUpdate $update): array
    {
        $backup = $this->preflight->backupState();
        $remote = $this->backups->forAdmin()['last_run'] ?? [];
        $remoteAt = strtotime((string) ($remote['at'] ?? ''));
        $remoteReady = $update->backup_status === 'queued'
            && ($remote['status'] ?? '') === 'success'
            && ($remote['mode'] ?? '') === 'full'
            && $remoteAt !== false && $update->created_at !== null
            && $remoteAt >= $update->created_at->getTimestamp();

        if ((bool) config('updates.require_backup', true)) {
            if ($remoteReady && $backup['fresh']) {
                $update->backup_status = 'success';
                $update->step = 'backup_ready';
                $update->save();
            } else {
                $startedAt = $update->created_at;

                // Локальный бэкап сообщает результат через свой маркер.
                if ($startedAt !== null && $this->localBackup->isFailedFor((int) $update->id, $startedAt)) {
                    $state = $this->localBackup->latest();
                    $this->fail($update, 'Локальный бэкап не удался: ' . (string) ($state['error'] ?? ''), false);

                    return ['handled' => true, 'status' => UpdateStatus::FAILED];
                }

                if ($startedAt !== null && $this->localBackup->isSuccessFor((int) $update->id, $startedAt)) {
                    $update->backup_status = 'success_local';
                    $update->step = 'backup_ready';
                    $update->save();
                } else {
                    // Ветка с Яндекс.Диском: ошибка приходит в last_run.
                    $settings = $this->backups->forAdmin();
                    $lastRun = isset($settings['last_run']) && is_array($settings['last_run']) ? $settings['last_run'] : [];
                    $finishedAt = isset($lastRun['at']) ? (string) $lastRun['at'] : '';
                    $failedAt = $finishedAt !== '' ? strtotime($finishedAt) : false;

                    if ($failedAt !== false && $startedAt !== null
                        && $failedAt >= $startedAt->getTimestamp()
                        && ($lastRun['status'] ?? '') === 'failed') {
                        $this->fail($update, 'Резервное копирование не удалось: ' . (string) ($lastRun['message'] ?? ''), false);

                        return ['handled' => true, 'status' => UpdateStatus::FAILED];
                    }

                    if ($startedAt !== null && $startedAt->lt(now()->subMinutes(30))) {
                        $this->fail($update, 'Резервное копирование не завершилось за 30 минут.', false);

                        return ['handled' => true, 'status' => UpdateStatus::FAILED];
                    }

                    $update->step = 'waiting_backup';
                    $update->save();

                    return ['handled' => true, 'status' => UpdateStatus::PREPARING, 'message' => 'Ожидание резервной копии'];
                }
            }
        }

        $manifest = $this->manifestFor($update);
        if ($update->source === SystemUpdate::SOURCE_FEED) {
            $this->verifier->verify($manifest);
        }

        $checks = $this->preflight->check($manifest);
        if (! $checks['ok']) {
            $this->fail($update, implode(' ', $checks['problems']), false);

            return ['handled' => true, 'status' => UpdateStatus::FAILED];
        }

        $this->storage->ensureDirectories((int) $update->id);
        $archive = $this->storage->archive((int) $update->id, (string) $update->artifact);
        $sha = (string) $update->artifact_sha256;

        if ($update->source === SystemUpdate::SOURCE_FEED) {
            $size = $this->downloader->download(
                $this->downloader->artifactUrl((string) $update->artifact, $manifest->version),
                $archive,
                $sha,
                $manifest->sizeBytes,
            );
        } else {
            $size = $this->downloader->import(
                $this->storage->uploads() . '/' . basename((string) $update->artifact),
                $archive,
                $sha,
            );
        }

        if ($update->source === SystemUpdate::SOURCE_FEED && $size !== $manifest->sizeBytes) {
            throw new AppError('Размер архива не соответствует подписанному манифесту.', 'UPDATE_SIZE_MISMATCH', 422);
        }
        $unpacked = $this->extractor->extract($archive, (int) $update->id);
        $this->recordStagedIdentity($update, $manifest);
        $update->step = sprintf('staged (%d файлов, %.1f МБ)', $unpacked['entries'], round($size / 1024 / 1024, 1));
        $this->transition($update, UpdateStatus::READY, (string) $update->step);

        return ['handled' => true, 'status' => UpdateStatus::READY, 'message' => 'Архив подготовлен'];
    }

    /**
     * Проверяет, что распакованный архив — именно тот релиз, который выбран.
     *
     * `release.json` лежит внутри архива, а хэш архива подписан в манифесте.
     * Поэтому commit из архива доказуемо связан с подписью; для V2 (staging)
     * commit_sha и build_number входят и в канонические байты манифеста.
     */
    private function recordStagedIdentity(SystemUpdate $update, ReleaseManifest $manifest): void
    {
        $identity = app(InstalledRelease::class)->read($this->storage->staging((int) $update->id));
        if ($identity === null) {
            // Архивы до появления release.json: версию подтверждает config.
            return;
        }

        if (! hash_equals((string) $update->to_version, $identity['version'])) {
            throw new AppError(
                'Версия внутри архива не совпадает с выбранным релизом.',
                'UPDATE_ARCHIVE_VERSION_MISMATCH',
                422,
            );
        }

        $expected = strtolower($manifest->commit);
        if ($expected !== '' && $expected !== 'unknown'
            && ($identity['commit'] === '' || ! hash_equals($expected, $identity['commit']))) {
            throw new AppError(
                'Commit внутри архива не совпадает с подписанным манифестом.',
                'UPDATE_ARCHIVE_COMMIT_MISMATCH',
                422,
            );
        }

        // Для development-сборок сверяем номер сборки и канал из release.json
        // с подписанным манифестом — иначе архив можно подменить другой сборкой
        // той же версии продукта.
        if ($manifest->isDevelopment()) {
            if ($identity['build_number'] !== $manifest->buildNumber
                || $identity['channel'] !== $manifest->channel) {
                throw new AppError(
                    'Номер/канал сборки внутри архива не совпадает с подписанным манифестом.',
                    'UPDATE_ARCHIVE_BUILD_MISMATCH',
                    422,
                );
            }
        }

        $this->journal->record((int) $update->id, 'archive_identity', [
            'status' => 'done',
            'version' => $identity['version'],
            'commit' => $identity['commit'],
            'build_number' => $identity['build_number'],
            'channel' => $identity['channel'],
        ]);
    }

    /** @return array{handled: bool, status: string, message: string} */
    private function apply(SystemUpdate $update): array
    {
        // Отдельный статус до подмены нужен, чтобы при сбое тик знал: файлы уже
        // тронуты, и надо оставить сайт в режиме обслуживания до ручного разбора.
        $this->transition($update, UpdateStatus::APPLYING, 'swapping');
        $this->applier->apply((int) $update->id, $this->siteRoot());
        $this->transition($update, UpdateStatus::MIGRATING, 'swap_done');

        return ['handled' => true, 'status' => UpdateStatus::MIGRATING, 'message' => 'Файлы обновлены, применяются миграции'];
    }

    /** @return array{handled: bool, status: string, message: string} */
    private function migrate(SystemUpdate $update): array
    {
        // Фиксируем НАЧАЛО миграций до вызова Artisan: DDL в MySQL не
        // транзакционен, поэтому прерванный процесс оставляет неопределённое
        // состояние, которое нельзя назвать «миграций не было».
        $this->journal->record((int) $update->id, 'migrate', [
            'status' => 'started',
            'from_version' => (string) $update->from_version,
            'to_version' => (string) $update->to_version,
        ]);

        // `--force` обязателен: сайт в этот момент в режиме обслуживания
        // (и обычно production), а без флага команда migrate запросила бы
        // подтверждение и не выполнилась бы тиком крона.
        $exit = Artisan::call('migrate', ['--force' => true]);
        $output = trim(Artisan::output());

        if ($exit !== 0) {
            $this->journal->record((int) $update->id, 'migrate', [
                'status' => 'uncertain',
                'output' => mb_substr($output, -1000),
            ]);
            Log::error('Миграция при обновлении завершилась с ошибкой', [
                'update_id' => $update->id,
                'output' => mb_substr($output, -4000),
            ]);
            // Режим обслуживания НЕ снимаем: смешанное состояние кода и БД
            // опаснее, чем временная недоступность.
            $this->fail($update, 'Не удалось применить миграции. Подробности — в журнале логов.', true);

            return ['handled' => true, 'status' => UpdateStatus::FAILED_AFTER_SWAP, 'message' => 'Миграции не применены'];
        }

        $this->journal->record((int) $update->id, 'migrate', [
            'status' => 'done',
            'from_version' => (string) $update->from_version,
            'to_version' => (string) $update->to_version,
            'output' => mb_substr($output, -1000),
        ]);
        $this->applier->clearCaches();
        $this->transition($update, UpdateStatus::VERIFYING, 'migrations_done');

        return ['handled' => true, 'status' => UpdateStatus::VERIFYING, 'message' => 'Миграции применены'];
    }

    /** @return array{handled: bool, status: string, message: string} */
    private function verify(SystemUpdate $update): array
    {
        $root = $this->siteRoot();
        $identity = app(InstalledRelease::class)->identity($root);
        $installed = $identity['version'];
        $installedCommit = $identity['commit'];
        $expectedCommit = $this->expectedCommit((int) $update->id);
        $expectedBuild = $this->expectedBuildNumber((int) $update->id);
        $target = (string) $update->to_version;
        $healthy = ! in_array($this->probe->status(), [HealthProbe::DOWN, HealthProbe::ERROR], true);
        $filesOk = is_file($root . '/vendor/autoload.php') && is_file($root . '/public_html/index.php');
        $commitOk = $expectedCommit === '' || hash_equals($expectedCommit, $installedCommit);
        $buildOk = $expectedBuild === null || $identity['build_number'] === $expectedBuild;
        $migrationState = $this->journal->migrationState((int) $update->id);
        $dbCompatible = ! MigrationState::blocksVerification($migrationState)
            && ! $this->hasPendingMigrations();

        if (! hash_equals($target, $installed) || ! $commitOk || ! $buildOk || ! $healthy || ! $filesOk || ! $dbCompatible) {
            $this->fail($update, sprintf(
                'Проверка не прошла: версия %s, ожидалась %s, commit %s, ожидался %s, build %d, ожидался %s, состояние зависимостей %s, миграции %s.',
                $installed,
                $target,
                $installedCommit === '' ? '—' : $installedCommit,
                $expectedCommit === '' ? '—' : $expectedCommit,
                $identity['build_number'],
                $expectedBuild === null ? '—' : (string) $expectedBuild,
                $this->probe->status(),
                $migrationState . ($this->hasPendingMigrations() ? ' (есть неприменённые)' : ''),
            ), true);

            return ['handled' => true, 'status' => UpdateStatus::FAILED_AFTER_SWAP, 'message' => 'Проверка не прошла'];
        }

        $http = app(UpdateHttpVerifier::class);
        $checks = $http->verify($target, $expectedCommit);
        $this->journal->record((int) $update->id, 'http_verified', ['status' => 'done', 'checks' => $checks]);
        $this->applier->maintenanceOff();
        try {
            // Повторная ПОЛНАЯ проверка уже без режима обслуживания: сайт
            // обязан отвечать 200 без обходной cookie, иначе обновление не done.
            $http->verify($target, $expectedCommit);
        } catch (\Throwable $e) {
            $this->applier->maintenanceOn();
            throw $e;
        }
        $this->journal->record((int) $update->id, 'complete', [
            'status' => 'done',
            'version' => $installed,
        ]);
        $this->transition($update, UpdateStatus::DONE, 'verified');
        $update->finished_at = now();
        $update->save();
        $this->writeState($update);

        Cache::forget((string) config('updates.check_cache_key', 'updates:feed:check'));
        $this->storage->prune((int) config('updates.keep_releases', 2));

        Log::channel('security')->info('Обновление системы завершено', [
            'update_id' => $update->id,
            'version' => $target,
        ]);

        return ['handled' => true, 'status' => UpdateStatus::DONE, 'message' => 'Обновление завершено'];
    }

    /** @return array{handled: bool, status: string, message: string} */
    private function rollBack(SystemUpdate $update): array
    {
        $this->applier->rollback((int) $update->id, $this->siteRoot());
        $this->transition($update, UpdateStatus::ROLLED_BACK, 'restored');
        $update->finished_at = now();
        $update->save();
        $this->writeState($update);

        Cache::forget((string) config('updates.check_cache_key', 'updates:feed:check'));
        Log::channel('security')->warning('Обновление системы откачено', ['update_id' => $update->id]);

        return ['handled' => true, 'status' => UpdateStatus::ROLLED_BACK, 'message' => 'Откат завершён'];
    }

    /** Есть ли миграции, которые не зафиксированы в таблице migrations. */
    private function hasPendingMigrations(): bool
    {
        try {
            if (! \Illuminate\Support\Facades\Schema::hasTable('migrations')) {
                return true;
            }
            $ran = array_map('strval', DB::table('migrations')->pluck('migration')->all());
            foreach (glob(database_path('migrations/*.php')) ?: [] as $path) {
                if (! in_array(basename($path, '.php'), $ran, true)) {
                    return true;
                }
            }

            return false;
        } catch (\Throwable) {
            // Нет соединения с БД — совместимость подтвердить нельзя.
            return true;
        }
    }

    /** Commit, который должен отдавать установленный код. */
    private function expectedCommit(int $updateId): string
    {
        foreach (array_reverse($this->journal->entries($updateId)) as $entry) {
            if (($entry['op'] ?? '') === 'archive_identity' && is_string($entry['commit'] ?? null)) {
                return strtolower(trim((string) $entry['commit']));
            }
        }

        return '';
    }

    /** Ожидаемый номер тестовой сборки из журнала (null для стабильных релизов). */
    private function expectedBuildNumber(int $updateId): ?int
    {
        foreach (array_reverse($this->journal->entries($updateId)) as $entry) {
            if (($entry['op'] ?? '') === 'archive_identity' && isset($entry['build_number'])) {
                return (int) $entry['build_number'];
            }
        }

        return null;
    }

    private function storedUploadManifest(string $checksum): ?ReleaseManifest
    {
        $checksum = strtolower(trim($checksum));
        if (preg_match('/^[a-f0-9]{64}$/', $checksum) !== 1) {
            return null;
        }
        $path = $this->storage->uploads() . '/' . $checksum . '.manifest.json';
        if (! is_file($path)) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($path), true);
        if (! is_array($data)) {
            return null;
        }

        try {
            return ReleaseManifest::fromArray($data);
        } catch (\InvalidArgumentException $e) {
            report($e);

            return null;
        }
    }

    private function hasReleaseSelected(int $updateId): bool
    {
        foreach ($this->journal->entries($updateId) as $entry) {
            if (($entry['op'] ?? '') === 'release_selected') {
                return true;
            }
        }

        return false;
    }

    private function manifestFor(SystemUpdate $update): ReleaseManifest
    {
        if ($update->source === SystemUpdate::SOURCE_UPLOAD) {
            $signed = $this->storedUploadManifest((string) $update->artifact_sha256);
            if ($signed !== null) {
                $this->verifier->verify($signed);
                if (! hash_equals($signed->sha256, (string) $update->artifact_sha256)
                    || ! hash_equals($signed->version, (string) $update->to_version)) {
                    throw new AppError('Загруженный манифест не совпадает с выбранным релизом.', 'UPDATE_MANIFEST_CHANGED', 409);
                }

                return $signed;
            }
            if ($this->hasReleaseSelected((int) $update->id)) {
                throw new AppError('Подписанный манифест загруженного пакета пропал. Запустите обновление заново.', 'UPDATE_MANIFEST_MISSING', 409);
            }
        }

        if ($update->source === SystemUpdate::SOURCE_FEED) {
            foreach ($this->journal->entries((int) $update->id) as $entry) {
                if (($entry['op'] ?? '') !== 'release_selected' || ! is_array($entry['manifest'] ?? null)) {
                    continue;
                }
                $manifest = ReleaseManifest::fromArray($entry['manifest']);
                if (! hash_equals($manifest->sha256, (string) $update->artifact_sha256)
                    || ! hash_equals($manifest->version, (string) $update->to_version)
                    || ! hash_equals($manifest->artifact, (string) $update->artifact)) {
                    throw new AppError('Выбранный релиз не совпадает с журналом.', 'UPDATE_MANIFEST_CHANGED', 409);
                }

                return $manifest;
            }
            // Legacy queued attempts must restart rather than invent requirements.
            throw new AppError('Нет сохранённого подписанного манифеста. Запустите обновление заново.', 'UPDATE_MANIFEST_MISSING', 409);
        }
        $sha = (string) $update->artifact_sha256;

        return new ReleaseManifest(
            (string) $update->to_version,
            (string) ($update->created_at?->toIso8601String() ?? now()->toIso8601String()),
            (string) config('updates.channel', 'stable'),
            basename((string) $update->artifact),
            $sha,
            (int) (@filesize($this->storage->archive((int) $update->id, (string) $update->artifact)) ?: 0),
            '8.3.0',
            '9.0.0',
            [],
            [],
            0,
            '',
        );
    }

    private function fail(SystemUpdate $update, string $message, bool $afterSwap): void
    {
        $target = $afterSwap ? UpdateStatus::FAILED_AFTER_SWAP : UpdateStatus::FAILED;
        if (UpdateStatus::canTransition((string) $update->status, $target)) {
            $this->transition($update, $target, 'error');
        } else {
            $update->status = $target;
            $update->step = 'error';
        }

        $update->error = mb_substr($message, 0, 4000);
        $update->finished_at = now();
        $update->save();
        $this->writeState($update);

        Log::channel('security')->error('Обновление системы прервано', [
            'update_id' => $update->id,
            'status' => $target,
            'message' => $update->error,
        ]);
        Log::channel('alerts')->error('self-update: ' . $target, [
            'update_id' => $update->id,
            'message' => $update->error,
        ]);
    }

    private function transition(SystemUpdate $update, string $to, string $step): void
    {
        $from = (string) $update->status;
        if ($from !== $to && ! UpdateStatus::canTransition($from, $to)) {
            throw new AppError(
                sprintf('Недопустимый переход обновления: %s → %s.', $from, $to),
                'UPDATE_INVALID_TRANSITION',
                409,
            );
        }

        $update->status = $to;
        $update->step = $step;
        $update->save();
        $this->writeState($update);
    }

    private function writeState(SystemUpdate $update): void
    {
        $state = $update->toAdminArray() + [
            'updated_at' => now()->toIso8601String(),
            'locked' => $update->locked_at !== null,
        ];
        $this->storage->writeState((int) $update->id, $state);
    }

    /**
     * Диагностика зависших обновлений: почему тик не двигает запись и что делать.
     *
     * Только читает состояние (БД, маркер планировщика, режим обслуживания) и не
     * запускает команд. Используется админским статусом, MCP-диагностикой и
     * алертом из tick().
     *
     * @return array<string, mixed>
     */
    public function diagnostics(): array
    {
        $now = now();
        $staleMinutes = max(5, (int) config('updates.lock_stale_minutes', 15));
        $stuckMinutes = max(1, (int) config('updates.stuck_after_minutes', 15));

        try {
            /** @var SystemUpdate|null $active */
            $active = SystemUpdate::query()
                ->whereIn('status', UpdateStatus::ACTIVE)
                ->orderBy('id')
                ->first();
            /** @var SystemUpdate|null $rollback */
            $rollback = SystemUpdate::query()
                ->where('status', UpdateStatus::FAILED_AFTER_SWAP)
                ->orderByDesc('id')
                ->first();
        } catch (\Throwable) {
            return [
                'available' => false,
                'stuck' => false,
                'reasons' => [],
                'error' => 'Таблица system_updates недоступна.',
            ];
        }

        $maintenance = app(MaintenanceMode::class)->active();
        $heartbeatFile = $this->storage->heartbeatFile();
        $heartbeatAge = is_file($heartbeatFile) ? max(0, time() - (int) @filemtime($heartbeatFile)) : null;
        $maxHeartbeatAge = max(60, (int) config('updates.heartbeat_max_age_seconds', 180));
        $heartbeatFresh = $heartbeatAge !== null && $heartbeatAge <= $maxHeartbeatAge;

        $reasons = [];
        $age = null;
        if ($active !== null) {
            $updated = $active->updated_at;
            $age = $updated !== null ? max(0, $now->getTimestamp() - $updated->getTimestamp()) : null;
            if ($age !== null && $age >= $stuckMinutes * 60) {
                $reasons[] = 'UPDATE_STATUS_STALE';
            }
            if ($active->locked_at !== null
                && $active->locked_at->lessThanOrEqualTo($now->copy()->subMinutes($staleMinutes))) {
                $reasons[] = 'UPDATE_LOCK_STALE';
            }
            if (! $heartbeatFresh && in_array((string) $active->status, [
                UpdateStatus::APPLYING,
                UpdateStatus::MIGRATING,
                UpdateStatus::VERIFYING,
            ], true)) {
                $reasons[] = 'SCHEDULER_STALE_DURING_UPDATE';
            }
        } elseif ($maintenance) {
            $reasons[] = 'MAINTENANCE_WITHOUT_ACTIVE_UPDATE';
        }

        if ($rollback !== null && $maintenance && $rollback->finished_at !== null
            && $rollback->finished_at->lessThanOrEqualTo($now->copy()->subMinutes($stuckMinutes))) {
            $reasons[] = 'ROLLBACK_PENDING';
        }
        if ($maintenance && ! $heartbeatFresh) {
            $reasons[] = 'SCHEDULER_STALE_IN_MAINTENANCE';
        }

        $reasons = array_values(array_unique($reasons));
        $latest = $active ?? $rollback;
        $latestAge = $age;
        if ($latest !== null && $latest !== $active) {
            $updated = $latest->updated_at;
            $latestAge = $updated !== null ? max(0, $now->getTimestamp() - $updated->getTimestamp()) : null;
        }

        return [
            'available' => true,
            'stuck' => $reasons !== [],
            'reasons' => $reasons,
            'update_id' => $latest?->id,
            'status' => $latest !== null ? (string) $latest->status : null,
            'step' => $latest !== null && $latest->step !== null ? (string) $latest->step : null,
            'age_seconds' => $latestAge,
            'stale_after_seconds' => $stuckMinutes * 60,
            'maintenance' => $maintenance,
            'scheduler_heartbeat_fresh' => $heartbeatFresh,
            'scheduler_heartbeat_age_seconds' => $heartbeatAge,
            'next_action' => $this->diagnosticNextAction($reasons),
        ];
    }

    /** @param list<string> $reasons */
    private function diagnosticNextAction(array $reasons): ?string
    {
        if (in_array('ROLLBACK_PENDING', $reasons, true)) {
            return 'DB_RESTORE_OR_ROLLBACK_CHECK';
        }
        if (in_array('MAINTENANCE_WITHOUT_ACTIVE_UPDATE', $reasons, true)) {
            return 'EMERGENCY_RECOVERY_OR_MAINTENANCE_OFF';
        }
        if (in_array('SCHEDULER_STALE_DURING_UPDATE', $reasons, true)
            || in_array('SCHEDULER_STALE_IN_MAINTENANCE', $reasons, true)
            || in_array('UPDATE_STATUS_STALE', $reasons, true)
            || in_array('UPDATE_LOCK_STALE', $reasons, true)) {
            return 'CHECK_SCHEDULER_AND_RUN_TICK';
        }

        return null;
    }

    /** Предупреждение о зависании — один раз на состав причин за интервал диагностики. */
    private function reportStuck(): void
    {
        $diagnostics = $this->diagnostics();
        if (! (bool) ($diagnostics['stuck'] ?? false)) {
            return;
        }

        $key = 'updates:stuck-alert:' . sha1((string) json_encode([
            'reasons' => $diagnostics['reasons'] ?? [],
            'update_id' => $diagnostics['update_id'] ?? null,
            'status' => $diagnostics['status'] ?? null,
        ]));
        try {
            if (! Cache::add($key, true, now()->addMinutes(max(1, (int) config('updates.stuck_after_minutes', 15))))) {
                return;
            }
        } catch (\Throwable) {
            // Кэш недоступен — лишний сигнал лучше тишины.
        }

        Log::channel('alerts')->warning('self-update: обнаружено зависшее обновление', [
            'update_id' => $diagnostics['update_id'] ?? null,
            'status' => $diagnostics['status'] ?? null,
            'step' => $diagnostics['step'] ?? null,
            'reasons' => $diagnostics['reasons'] ?? [],
            'age_seconds' => $diagnostics['age_seconds'] ?? null,
            'maintenance' => $diagnostics['maintenance'] ?? null,
            'scheduler_heartbeat_fresh' => $diagnostics['scheduler_heartbeat_fresh'] ?? null,
            'next_action' => $diagnostics['next_action'] ?? null,
        ]);
    }

    /** Корень сайта для подмены и проверки; в тестах подменяется через config. */
    private function siteRoot(): string
    {
        $configured = config('updates.site_root');
        if (is_string($configured) && trim($configured) !== '') {
            return rtrim($configured, '/\\');
        }

        return rtrim(base_path(), '/\\');
    }
}
