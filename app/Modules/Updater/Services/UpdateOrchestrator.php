<?php

declare(strict_types=1);

namespace Nabilet\Modules\Updater\Services;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Nabilet\Modules\Updater\Jobs\RunLocalBackupJob;
use Nabilet\Core\Errors\AppError;
use Nabilet\Core\Errors\ConflictError;
use Nabilet\Core\Errors\ValidationError;
use Nabilet\Core\Support\SignedPayload;
use Nabilet\Modules\System\Services\HealthProbe;
use Nabilet\Modules\System\Services\InstalledRelease;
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
        private readonly LocalBackupStatus $localBackup,
        private readonly UpdateCheckpoint $checkpoint,
    ) {
    }

    /** @return array<string, mixed> */
    public function check(bool $force = false): array
    {
        $release = app(InstalledRelease::class)->identity();
        $result = $this->feed->check($force);
        $result['current_commit'] = $release['commit'];
        $result['executor_ready'] = $this->storage->heartbeatFresh();
        $result['executor_message'] = $result['executor_ready']
            ? 'Планировщик работает.'
            : 'Планировщик не запускался больше трёх минут. Проверьте однократную настройку cron.';

        return $result;
    }

    /**
     * @param array{version?: string, source: string, file?: string, checksum?: string} $data
     */
    public function start(array $data, int $actorId): SystemUpdate
    {
        // Проверка «нет активного обновления» и создание записи обязаны быть
        // одной критической секцией: два администратора могли одновременно
        // пройти проверку и запустить два обновления.
        $result = $this->storage->withGlobalLock(fn (): SystemUpdate => $this->startLocked($data, $actorId));
        if ($result === null) {
            throw new ConflictError('Обновление уже выполняется.', 'UPDATE_IN_PROGRESS');
        }

        return $result;
    }

    /** @param array{version?: string, source: string, file?: string, checksum?: string} $data */
    private function startLocked(array $data, int $actorId): SystemUpdate
    {
        if (SystemUpdate::query()->whereIn('status', UpdateStatus::ACTIVE)->exists()) {
            throw new ConflictError('Обновление уже выполняется.', 'UPDATE_IN_PROGRESS');
        }

        $this->storage->ensureRecoveryScript();

        $current = (string) config('nabilet.version', '0.0.0');
        $source = (string) $data['source'];
        $manifest = null;
        $manifestRaw = '';
        $file = '';
        $checksum = '';
        $version = '';

        if ($source === SystemUpdate::SOURCE_FEED) {
            $manifest = $this->feed->fetch();
            $this->verifier->verify($manifest);
            $version = (string) ($data['version'] ?? $manifest->version);
            if (! hash_equals($manifest->version, $version) || ! $manifest->appliesTo($current)) {
                throw new ValidationError(['version' => ['Выбранный релиз не применим к текущей версии.']]);
            }
            $checksum = strtolower($manifest->sha256);
            // Байты снимка собирает владелец канонической сериализации, а не
            // копия флагов здесь: снимок — это ровно подписанный манифест.
            $manifestRaw = (string) SignedPayload::encode(
                $manifest->toArray() + ['signature' => $manifest->signature],
            );
        } elseif ($source === SystemUpdate::SOURCE_UPLOAD) {
            $file = basename((string) ($data['file'] ?? ''));
            if ($file === '' || preg_match('/^[a-f0-9]{64}\.zip$/', $file) !== 1) {
                throw new ValidationError(['file' => ['Некорректное имя загруженного пакета.']]);
            }
            $checksum = substr($file, 0, 64);
            $path = $this->storage->uploads() . '/' . $file;
            if (! is_file($path)) {
                throw new ValidationError(['file' => ['Загруженный архив не найден.']]);
            }

            // Метаданные и манифест сохранены сервером при загрузке: клиент не
            // может подменить ни версию, ни хэш. Повторно сверяем файл с тем,
            // что реально проверяли, — защита от подмены между upload и start.
            $meta = $this->storage->readUploadMeta($checksum);
            if ($meta === null) {
                throw new ValidationError(['file' => ['Метаданные пакета потеряны. Загрузите архив заново.']]);
            }
            $actual = hash_file('sha256', $path);
            if ($actual === false || ! hash_equals((string) ($meta['sha256'] ?? ''), strtolower($actual))
                || (int) ($meta['size'] ?? 0) !== (int) filesize($path)) {
                throw new ValidationError(['file' => ['Архив изменился после проверки. Загрузите его заново.']]);
            }

            $manifest = $this->storedUploadManifest($checksum);
            if ($manifest === null) {
                throw new ValidationError(['file' => ['Манифест пакета потерян. Загрузите архив заново.']]);
            }
            $this->verifier->verify($manifest);
            if (! $manifest->appliesTo($current)) {
                throw new ValidationError(['file' => ['Релиз не применим к установленной версии.']]);
            }
            $version = $manifest->version;
            $manifestRaw = (string) @file_get_contents($this->storage->uploads() . '/' . $checksum . '.manifest.json');
        } else {
            throw new ValidationError(['source' => ['Неизвестный источник обновления.']]);
        }

        if ($manifestRaw === '') {
            throw new ValidationError(['file' => ['Не удалось прочитать проверенный манифест релиза.']]);
        }

        $this->storage->ensureDirectories(0);

        $update = SystemUpdate::query()->create([
            'from_version' => $current,
            'to_version' => $version,
            'source' => $source,
            'status' => UpdateStatus::PREPARING,
            'step' => 'created',
            'artifact' => $source === SystemUpdate::SOURCE_FEED ? $manifest->artifact : $file,
            'artifact_sha256' => $checksum,
            'backup_status' => null,
            'actor_id' => $actorId,
            'started_at' => now(),
        ]);

        // Неизменяемый снимок манифеста живёт вместе с операцией: даже если
        // загруженный файл или журнал будут потеряны, требования релиза и
        // карта файлов останутся доказуемо теми же.
        $this->storage->writeManifestSnapshot((int) $update->id, $manifestRaw);
        $this->storage->writeMaintenanceSecret((int) $update->id, bin2hex(random_bytes(32)));

        $this->journal->begin((int) $update->id, [
            'from_version' => $current,
            'to_version' => $version,
            'source' => $source,
            'artifact_sha256' => (string) $update->artifact_sha256,
        ]);
        $this->journal->record((int) $update->id, 'release_selected', [
            'status' => 'done',
            'manifest' => $manifest->toArray() + ['signature' => $manifest->signature],
        ]);

        $backup = $this->preflight->backupState();
        if ((bool) config('updates.require_backup', true)) {
            // Перед подменой нужна копия, которую можно ПРОВЕРИТЬ. Успешная
            // выгрузка на Диск не даёт ни файла, ни хэша, поэтому страховочная
            // копия всегда создаётся локально и проверяется BackupVerifier.
            if (! (bool) config('updates.allow_local_backup', true)) {
                $update->status = UpdateStatus::FAILED;
                $update->step = 'error';
                $update->error = 'Локальная проверяемая копия обязательна перед обновлением: включите NABILET_UPDATE_ALLOW_LOCAL_BACKUP.';
                $update->finished_at = now();
            } else {
                $this->localBackup->recordQueued((int) $update->id);
                RunLocalBackupJob::dispatch((int) $update->id, $actorId)
                    ->onConnection(config('queue.default') === 'sync' ? 'database' : config('queue.default'));
                $update->backup_status = 'queued_local';
                $update->step = 'waiting_backup';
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
        return $this->runTick(null);
    }

    /**
     * Ограниченный web-driven runner.
     *
     * Выполняет ровно один короткий шаг и только для статусов, где работа
     * укладывается в HTTP-запрос: замена уже распакованных файлов, миграции
     * и проверка. Скачивание, распаковка и откат остаются за планировщиком,
     * поэтому закрытый браузер не оставляет сайт в смешанном состоянии.
     *
     * @return array{handled: bool, update_id?: int, status?: string, message?: string}
     */
    public function advance(): array
    {
        return $this->runTick([
            UpdateStatus::READY,
            UpdateStatus::MIGRATING,
            UpdateStatus::VERIFYING,
        ]);
    }

    /** @param list<string>|null $allowed null — любой активный статус (cron). */
    private function runTick(?array $allowed): array
    {
        // Один тик на весь сайт: параллельные schedule:run не должны оба
        // захватывать один и тот же шаг или крутить откат.
        $result = $this->storage->withGlobalLock(function () use ($allowed): array {
            $this->storage->touchHeartbeat();
            $this->recoverInterrupted();

            return $this->tickLocked($allowed);
        });

        return $result ?? ['handled' => false, 'message' => 'Другое обновление уже выполняется.'];
    }

    /**
     * Обновление, прерванное SIGKILL/перезапуском PHP, оставалось в APPLYING
     * навсегда: блокировка истекала, а статус — нет. Переводим его в состояние,
     * из которого планировщик сможет инициировать откат.
     */
    private function recoverInterrupted(): void
    {
        $staleMinutes = max(5, (int) config('updates.lock_stale_minutes', 15));
        // `locked_at` снимается на границе тиков по дизайну (каждый тик — новый
        // процесс), поэтому его отсутствие НЕ признак прерывания. Истинный
        // признак — давность последнего сохранения статуса: нормальный тик
        // обновляет `updated_at`, а SIGKILL оставляет старую метку.
        $stale = SystemUpdate::query()
            ->whereIn('status', [UpdateStatus::APPLYING, UpdateStatus::MIGRATING, UpdateStatus::VERIFYING])
            ->where('updated_at', '<=', now()->subMinutes($staleMinutes))
            ->orderBy('id')
            ->get();

        foreach ($stale as $update) {
            /** @var SystemUpdate $update */
            if (! UpdateStatus::canTransition((string) $update->status, UpdateStatus::FAILED_AFTER_SWAP)) {
                continue;
            }
            $update->status = UpdateStatus::FAILED_AFTER_SWAP;
            $update->step = 'interrupted_by_process_exit';
            $update->error = 'Обновление прервано завершением процесса; требуется откат.';
            $update->finished_at = now();
            $update->save();
            $this->writeState($update);
            Log::channel('alerts')->warning('self-update: обнаружено прерванное обновление', ['update_id' => $update->id]);
        }
    }

    /** @param list<string>|null $allowed */
    private function tickLocked(?array $allowed = null): array
    {
        $staleMinutes = max(5, (int) config('updates.lock_stale_minutes', 15));
        /** @var SystemUpdate|null $update */
        $update = DB::transaction(function () use ($staleMinutes, $allowed): ?SystemUpdate {
            /** @var SystemUpdate|null $candidate */
            $candidate = SystemUpdate::query()
                ->whereIn('status', $allowed ?? UpdateStatus::ACTIVE)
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
            return $allowed === null ? $this->autoRollbackStuck() : ['handled' => false];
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
            // Неполный откат внутри `apply()` и `rollBack()` переводит запись
            // в `recovery_required` сам: это ручное состояние, а не обычный
            // сбой, который можно повторить автоматическим тиком.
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

            // Терминальный статус — коммерческие записи больше не должны ждать.
            // Нет статуса — отметку снимет таймаут в `gateActive()`.
            if (UpdateStatus::isTerminal((string) $update->status)) {
                $this->checkpoint->releaseGate();
            }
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
        // Отмена не проходит через `advance()`, а остановка записей могла быть
        // уже включена в подготовке: без этого продажи ждали бы таймаут.
        $this->checkpoint->releaseGate();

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
        if ($state !== 'not_started') {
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

    /**
     * Девять реальных этапов обновления для админки.
     *
     * Этапы выводятся из статуса, маркера бэкапа и журнала операций, а не из
     * таймера: после перезагрузки страницы, повторного входа или потери сети
     * прогресс восстанавливается по фактическим данным на сервере.
     *
     * @return list<array{key: string, label: string, state: string, detail: string|null}>
     */
    public function stepProgress(SystemUpdate $update): array
    {
        $status = (string) $update->status;
        $rank = match ($status) {
            UpdateStatus::PREPARING => 0,
            UpdateStatus::READY => 1,
            UpdateStatus::APPLYING => 2,
            UpdateStatus::MIGRATING => 3,
            UpdateStatus::VERIFYING => 4,
            UpdateStatus::DONE => 5,
            default => -1,
        };

        $backupDone = in_array((string) $update->backup_status, ['success', 'success_local'], true)
            || (string) $update->step === 'backup_ready';
        $failed = in_array($status, [UpdateStatus::FAILED, UpdateStatus::FAILED_AFTER_SWAP, UpdateStatus::RECOVERY_REQUIRED], true);
        $rolling = in_array($status, [UpdateStatus::ROLLING_BACK, UpdateStatus::ROLLED_BACK], true);

        $stages = [
            ['package', 'Пакет проверен', 0],
            ['preflight', 'Совместимость и место', 0],
            ['backup', 'Проверяемая копия', 0],
            ['extract', 'Распаковка', $rank >= 1 ? 1 : 0],
            ['swap', 'Замена файлов', $rank >= 2 ? 1 : 0],
            ['migrate', 'Миграции', $rank >= 3 ? 1 : 0],
            ['verify', 'Проверка сайта', $rank >= 4 ? 1 : 0],
            ['cleanup', 'Кэш и финализация', $rank >= 5 ? 1 : 0],
            ['complete', 'Готово', $rank >= 5 ? 1 : 0],
        ];

        if ($backupDone) {
            $stages[2][2] = 1;
        }

        $out = [];
        $activeAssigned = false;
        foreach ($stages as $index => [$key, $label, $done]) {
            $state = $done === 1 ? 'done' : 'pending';
            if ($state !== 'done' && ! $activeAssigned && ! $rolling) {
                $state = 'active';
                $activeAssigned = true;
            }
            if ($failed) {
                $state = $index <= max(0, $rank) ? 'failed' : 'skipped';
            } elseif ($rolling) {
                $state = $index <= 4 ? 'rolled_back' : 'skipped';
            }

            $out[] = [
                'key' => $key,
                'label' => $label,
                'state' => $state,
                'detail' => $index === 0 ? (string) $update->to_version : null,
            ];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function prepare(SystemUpdate $update): array
    {
        if ((bool) config('updates.require_backup', true)) {
            $startedAt = $update->created_at;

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
                if ($startedAt !== null && $startedAt->lt(now()->subMinutes(30))) {
                    $this->fail($update, 'Резервное копирование не завершилось за 30 минут.', false);

                    return ['handled' => true, 'status' => UpdateStatus::FAILED];
                }

                $update->step = 'waiting_backup';
                $update->save();

                return ['handled' => true, 'status' => UpdateStatus::PREPARING, 'message' => 'Ожидание проверяемой резервной копии'];
            }
        }

        $manifest = $this->manifestFor($update);
        if ($update->source === SystemUpdate::SOURCE_FEED) {
            $this->verifier->verify($manifest);
        }

        $uploadMeta = $update->source === SystemUpdate::SOURCE_UPLOAD
            ? $this->storage->readUploadMeta((string) $update->artifact_sha256)
            : null;
        $checks = $this->preflight->check($manifest, $uploadMeta);
        if (! $checks['ok']) {
            $this->fail($update, implode(' ', $checks['problems']), false);

            return ['handled' => true, 'status' => UpdateStatus::FAILED];
        }

        $this->storage->ensureDirectories((int) $update->id);
        $archive = $this->storage->archive((int) $update->id, (string) $update->artifact);
        $sha = (string) $update->artifact_sha256;

        if ($update->source === SystemUpdate::SOURCE_FEED) {
            $size = $this->downloader->download($this->downloader->artifactUrl((string) $update->artifact, $manifest->version), $archive, $sha);
        } else {
            $meta = $this->storage->readUploadMeta($sha);
            if ($meta === null) {
                throw new AppError('Метаданные загруженного пакета потеряны. Загрузите архив заново.', 'UPDATE_UPLOAD_MISSING', 409);
            }
            $size = $this->downloader->import(
                $this->storage->uploads() . '/' . basename((string) $update->artifact),
                $archive,
                $sha,
            );
            if ((int) ($meta['size'] ?? 0) !== $size) {
                throw new AppError('Размер архива не совпадает с проверенным при загрузке.', 'UPDATE_SIZE_MISMATCH', 422);
            }
        }

        $uploadMeta = $update->source === SystemUpdate::SOURCE_UPLOAD ? $this->storage->readUploadMeta($sha) : null;
        $expectedSize = $manifest->sizeBytes > 0
            ? $manifest->sizeBytes
            : (int) ($uploadMeta['size'] ?? 0);
        if ($expectedSize > 0 && $size !== $expectedSize) {
            throw new AppError('Размер архива не соответствует подписанному манифесту.', 'UPDATE_SIZE_MISMATCH', 422);
        }
        $unpacked = $this->extractor->extract($archive, (int) $update->id, $manifest);
        $this->recordStagedIdentity($update, $manifest);
        $update->step = sprintf('staged (%d файлов, %.1f МБ)', $unpacked['entries'], round($size / 1024 / 1024, 1));
        $this->transition($update, UpdateStatus::READY, (string) $update->step);

        return ['handled' => true, 'status' => UpdateStatus::READY, 'message' => 'Архив подготовлен'];
    }

    /**
     * Проверяет, что распакованный архив — именно тот релиз, который выбран.
     *
     * `release.json` лежит внутри архива, а хэш архива подписан в манифесте.
     * Поэтому commit из архива доказуемо связан с подписью, хотя сам commit_sha
     * не входит в канонические байты манифеста.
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

        $this->journal->record((int) $update->id, 'archive_identity', [
            'status' => 'done',
            'version' => $identity['version'],
            'commit' => $identity['commit'],
        ]);
    }

    /** @return array{handled: bool, status: string, message: string} */
    private function apply(SystemUpdate $update): array
    {
        // Согласованная точка БД ДО подмены: незавершённая оплата, входящий
        // вебхук или DDL в чужом процессе превратили бы обновление в смесь
        // старой и новой схемы. Здесь ещё не поздно отказаться без простоя.
        $checkpoint = $this->checkpoint->capture((int) $update->id);
        if (! $checkpoint['ok']) {
            $this->fail($update, implode(' ', $checkpoint['problems']), false);

            return ['handled' => true, 'status' => UpdateStatus::FAILED, 'message' => 'Нет согласованной точки БД'];
        }

        // Отдельный статус до подмены нужен, чтобы при сбое тик знал: файлы уже
        // тронуты, и надо оставить сайт в режиме обслуживания до ручного разбора.
        $this->transition($update, UpdateStatus::APPLYING, 'swapping');
        try {
            $this->applier->apply((int) $update->id);
        } catch (\Throwable $e) {
            // `UpdateApplier::apply()` уже попытался восстановить оригиналы.
            // Если откат неполный — сайт нельзя считать неизменённым, и тик
            // обязан вести в recovery_required, а не в «ошибка до подмены».
            $recovery = $e instanceof AppError
                && in_array($e->errorCode, ['UPDATE_RECOVERY_REQUIRED', 'UPDATE_ROLLBACK_FAILED'], true);
            if ($recovery) {
                // Файлы уже тронуты, и восстановить их автоматически не
                // удалось. Режим обслуживания остаётся включённым, статус —
                // `recovery_required`: сайт нельзя считать неизменённым.
                $this->transition($update, UpdateStatus::RECOVERY_REQUIRED, 'recovery_required');
                $update->error = mb_substr($e->getMessage(), 0, 4000);
                $update->finished_at = now();
                $update->save();
                $this->writeState($update);
                Log::channel('alerts')->error('self-update: подмена не отменена, требуется восстановление', [
                    'update_id' => $update->id,
                    'message' => $update->error,
                ]);

                return ['handled' => true, 'status' => UpdateStatus::RECOVERY_REQUIRED, 'message' => $e->getMessage()];
            }

            // Applier восстановил оригиналы, но подтверждения нет. Режим
            // обслуживания остаётся включённым, а откат завершает штатный
            // проверенный путь: простой заканчивается только после проверки в
            // отдельном PHP-процессе.
            $this->fail($update, $e->getMessage(), true);
            $this->transition($update, UpdateStatus::ROLLING_BACK, 'auto_rollback_after_swap');

            return ['handled' => true, 'status' => UpdateStatus::ROLLING_BACK, 'message' => 'Файлы восстановлены, откат проверяется'];
        }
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
        $identity = app(InstalledRelease::class)->identity();
        $installed = $identity['version'];
        $installedCommit = $identity['commit'];
        $expectedCommit = $this->expectedCommit((int) $update->id);
        $target = (string) $update->to_version;
        $healthy = ! in_array($this->probe->status(), [HealthProbe::DOWN, HealthProbe::ERROR], true);
        $filesOk = is_file(base_path('vendor/autoload.php')) && is_file(base_path('public_html/index.php'));
        $commitOk = $expectedCommit === '' || hash_equals($expectedCommit, $installedCommit);
        $migrationState = $this->journal->migrationState((int) $update->id);
        $dbCompatible = ! in_array($migrationState, ['started', 'partial', 'uncertain'], true)
            && ! $this->hasPendingMigrations();

        if (! hash_equals($target, $installed) || ! $commitOk || ! $healthy || ! $filesOk || ! $dbCompatible) {
            $this->fail($update, sprintf(
                'Проверка не прошла: версия %s, ожидалась %s, commit %s, ожидался %s, состояние зависимостей %s, миграции %s.',
                $installed,
                $target,
                $installedCommit === '' ? '—' : $installedCommit,
                $expectedCommit === '' ? '—' : $expectedCommit,
                $this->probe->status(),
                $migrationState . ($this->hasPendingMigrations() ? ' (есть неприменённые)' : ''),
            ), true);

            return ['handled' => true, 'status' => UpdateStatus::FAILED_AFTER_SWAP, 'message' => 'Миграции не применены'];
        }

        $http = app(UpdateHttpVerifier::class);
        $checks = $http->verify($target, $expectedCommit);
        $this->journal->record((int) $update->id, 'http_verified', ['status' => 'done', 'checks' => $checks]);
        $this->applier->maintenanceOff();
        try {
            $http->verify($target, $expectedCommit, false);
        } catch (\Throwable $e) {
            $this->applier->maintenanceOn($this->storage->readMaintenanceSecret((int) $update->id));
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
        try {
            $this->applier->rollback((int) $update->id);
        } catch (AppError $e) {
            if ($e->errorCode === 'UPDATE_RECOVERY_REQUIRED') {
                // Неполный откат: режим обслуживания остаётся включённым,
                // статус — recovery_required (требует ручного восстановления).
                $this->transition($update, UpdateStatus::RECOVERY_REQUIRED, 'recovery_required');
                $update->error = mb_substr($e->getMessage(), 0, 4000);
                $update->finished_at = now();
                $update->save();
                $this->writeState($update);
                Log::channel('alerts')->error('self-update: откат неполный, требуется восстановление', [
                    'update_id' => $update->id,
                    'message' => $update->error,
                ]);

                return ['handled' => true, 'status' => UpdateStatus::RECOVERY_REQUIRED, 'message' => $e->getMessage()];
            }
            throw $e;
        }

        // Откат файлов — не доказательство отката системы. Проверяем
        // восстановленное приложение в НОВОМ PHP-процессе: классы в памяти
        // этого запроса загружены до подмены и могли остаться от новой версии.
        $probe = $this->verifyInstalledInNewProcess();
        $expected = (string) $update->from_version;
        $installed = (string) $probe['version'];
        // Отсутствие сведений о версии — НЕ успех: иначе скрипт, у которого
        // ничего не загрузилось, объявлял бы откат завершённым.
        $versionOk = $probe['ok'] && $expected !== '' && $installed !== '' && hash_equals($expected, $installed);
        $dbOk = $probe['db'] && ! $this->hasPendingMigrations();

        if (! $versionOk || ! $dbOk) {
            $this->recoveryRequired($update, sprintf(
                'Откат файлов выполнен, но система не подтверждена: версия %s, ожидалась %s, БД %s, ошибка проверки: %s.',
                $installed === '' ? '—' : $installed,
                $expected === '' ? '—' : $expected,
                $dbOk ? 'ok' : 'не подтверждена',
                $probe['error_message'] === '' ? 'нет' : $probe['error_message'],
            ));

            return ['handled' => true, 'status' => UpdateStatus::RECOVERY_REQUIRED, 'message' => (string) $update->error];
        }

        // Код и БД совместимы. Снимаем обслуживание и проверяем сайт по HTTPS;
        // при неудаче обслуживание возвращается, а статус — recovery_required.
        $this->applier->maintenanceOff();
        try {
            app(UpdateHttpVerifier::class)->verify($expected, '', false);
        } catch (\Throwable $e) {
            $this->applier->maintenanceOn($this->storage->readMaintenanceSecret((int) $update->id));
            $this->recoveryRequired($update, 'Откат восстановил файлы, но сайт не отвечает: ' . $e->getMessage());

            return ['handled' => true, 'status' => UpdateStatus::RECOVERY_REQUIRED, 'message' => (string) $update->error];
        }

        $this->journal->record((int) $update->id, 'rollback_verified', [
            'status' => 'done',
            'version' => $installed,
            'commit' => (string) $probe['commit'],
        ]);
        $this->transition($update, UpdateStatus::ROLLED_BACK, 'restored');
        $update->finished_at = now();
        $update->save();
        $this->writeState($update);

        Cache::forget((string) config('updates.check_cache_key', 'updates:feed:check'));
        Log::channel('security')->warning('Обновление системы откачено', ['update_id' => $update->id]);

        return ['handled' => true, 'status' => UpdateStatus::ROLLED_BACK, 'message' => 'Откат завершён'];
    }

    private function recoveryRequired(SystemUpdate $update, string $message): void
    {
        if (UpdateStatus::canTransition((string) $update->status, UpdateStatus::RECOVERY_REQUIRED)) {
            $this->transition($update, UpdateStatus::RECOVERY_REQUIRED, 'rollback_unverified');
        }
        $update->error = mb_substr($message, 0, 4000);
        $update->finished_at = now();
        $update->save();
        $this->writeState($update);
        Log::channel('alerts')->error('self-update: откат не подтверждён проверкой', [
            'update_id' => $update->id,
            'message' => $update->error,
        ]);
    }

    /**
     * Проверка установленного кода в отдельном PHP-процессе.
     *
     * Закрывает главную дыру отката: после подмены файлов текущий процесс всё
     * ещё держит в памяти классы новой версии, поэтому `app(...)` здесь ничего
     * не доказывает. Скрипт печатает JSON; ненулевой код выхода или мусор в
     * ответе означают «не подтверждено», а не «успех».
     *
     * @return array{ok: bool, version: string, commit: string, db: bool, error_message: string}
     */
    private function verifyInstalledInNewProcess(): array
    {
        $failed = ['ok' => false, 'version' => '', 'commit' => '', 'db' => false];
        $script = base_path('scripts/verify-installed.php');
        if (! is_file($script)) {
            return $failed + ['error_message' => 'скрипт проверки не найден'];
        }

        $php = $this->cliPhpBinary();
        if ($php === null) {
            return $failed + ['error_message' => 'нет пути к PHP CLI'];
        }

        try {
            $timeout = max(10, (int) config('updates.verify_process_timeout', 120));
            $process = new \Symfony\Component\Process\Process([$php, $script], base_path(), null, null, $timeout);
            $process->run();
            $raw = trim($process->getOutput());
        } catch (\Throwable $e) {
            return $failed + ['error_message' => 'не удалось запустить проверку: ' . $e->getMessage()];
        }

        $data = json_decode($raw, true);
        if (! is_array($data)) {
            return $failed + ['error_message' => 'проверка не вернула JSON: ' . mb_substr($raw, 0, 200)];
        }

        return [
            'ok' => ($data['ok'] ?? false) === true,
            'version' => (string) ($data['version'] ?? ''),
            'commit' => (string) ($data['commit'] ?? ''),
            'db' => ($data['db'] ?? false) === true,
            'error_message' => (string) ($data['error'] ?? ''),
        ];
    }

    /** Путь к PHP CLI на шаред-хостинге (PHP_BINARY у FPM указывает на fpm). */
    private function cliPhpBinary(): ?string
    {
        $configured = (string) config('updates.php_cli_binary', '');
        if ($configured !== '' && is_file($configured)) {
            return $configured;
        }
        if (PHP_SAPI === 'cli' && PHP_BINARY !== '') {
            return PHP_BINARY;
        }
        $candidate = rtrim((string) PHP_BINDIR, '/\\') . '/php';

        return is_file($candidate) ? $candidate : null;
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
        // Приоритет — неизменяемый снимок, записанный вместе с операцией.
        $snapshot = $this->storage->readManifestSnapshot((int) $update->id);
        if (is_array($snapshot)) {
            try {
                $manifest = ReleaseManifest::fromArray($snapshot);
            } catch (\InvalidArgumentException $e) {
                throw new AppError('Снимок манифеста повреждён. Запустите обновление заново.', 'UPDATE_MANIFEST_INVALID', 409);
            }
            $this->assertManifestMatchesUpdate($manifest, $update);
            // Снимок мог быть повреждён или подменён на диске: подпись
            // проверяется заново, а не считается доказанной фактом записи.
            $this->verifier->verify($manifest);

            return $manifest;
        }

        if ($update->source === SystemUpdate::SOURCE_UPLOAD) {
            $signed = $this->storedUploadManifest((string) $update->artifact_sha256);
            if ($signed !== null) {
                $this->verifier->verify($signed);
                if ($signed->schema === 1
                    && ! hash_equals($signed->sha256, (string) $update->artifact_sha256)) {
                    throw new AppError('Загруженный манифест не совпадает с выбранным релизом.', 'UPDATE_MANIFEST_CHANGED', 409);
                }
                $this->assertManifestMatchesUpdate($signed, $update);
                $raw = (string) @file_get_contents($this->storage->uploads() . '/' . (string) $update->artifact_sha256 . '.manifest.json');
                if ($raw !== '') {
                    $this->storage->writeManifestSnapshot((int) $update->id, $raw);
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
        // Искусственный манифест из параметров записи запрещён: фиктивные
        // требования PHP, пустой список совместимых версий и нулевое число
        // миграций не должны подставляться. Версия и совместимость берутся
        // ТОЛЬКО из сохранённого проверенного манифеста.
        throw new AppError(
            'Нет сохранённого проверенного манифеста релиза. Загрузите пакет с манифестом и запустите обновление заново.',
            'UPDATE_MANIFEST_MISSING',
            409,
        );
    }

    /** Манифест обязан описывать именно эту операцию. */
    private function assertManifestMatchesUpdate(ReleaseManifest $manifest, SystemUpdate $update): void
    {
        if (! hash_equals($manifest->version, (string) $update->to_version)) {
            throw new AppError('Версия манифеста не совпадает с операцией обновления.', 'UPDATE_MANIFEST_CHANGED', 409);
        }
        if ($update->source === SystemUpdate::SOURCE_FEED
            && (! hash_equals($manifest->sha256, (string) $update->artifact_sha256)
                || ! hash_equals($manifest->artifact, (string) $update->artifact))) {
            throw new AppError('Артефакт манифеста не совпадает с операцией обновления.', 'UPDATE_MANIFEST_CHANGED', 409);
        }
        if ($update->source === SystemUpdate::SOURCE_UPLOAD) {
            $meta = $this->storage->readUploadMeta((string) $update->artifact_sha256);
            if ($meta !== null && ! hash_equals((string) ($meta['sha256'] ?? ''), (string) $update->artifact_sha256)) {
                throw new AppError('Манифест не привязан к загруженному архиву.', 'UPDATE_MANIFEST_CHANGED', 409);
            }
        }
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

        // Длительность этапов нужна для отчёта и для поиска узкого места на
        // дешёвом хостинге. Время пишется в журнал, а не в память процесса:
        // каждый этап живёт в отдельном запуске PHP.
        if ($update->started_at !== null) {
            $this->journal->record((int) $update->id, 'stage', [
                'status' => 'done',
                'name' => $step,
                'to_status' => $to,
                'at' => now()->toIso8601String(),
                'elapsed_seconds' => max(0, now()->getTimestamp() - $update->started_at->getTimestamp()),
            ]);
        }
    }

    /**
     * Длительность каждого этапа и общая длительность простоя.
     *
     * @return array{total_seconds: int|null, down_seconds: int|null, stages: list<array<string, mixed>>}
     */
    public function stageTimings(SystemUpdate $update): array
    {
        $stages = [];
        $previous = null;
        foreach ($this->journal->entries((int) $update->id) as $entry) {
            if (($entry['op'] ?? '') !== 'stage') {
                continue;
            }
            $at = isset($entry['at']) ? (string) $entry['at'] : null;
            $timestamp = $at !== null ? strtotime($at) : false;
            $elapsed = (int) ($entry['elapsed_seconds'] ?? 0);
            $stages[] = [
                'name' => (string) ($entry['name'] ?? ''),
                'at' => $at,
                'duration_seconds' => $previous !== null && $timestamp !== false ? max(0, $timestamp - $previous) : null,
                'elapsed_seconds' => $elapsed,
            ];
            if ($timestamp !== false) {
                $previous = $timestamp;
            }
        }

        return [
            'total_seconds' => $update->durationSeconds(),
            'down_seconds' => $this->maintenanceSeconds($update),
            'stages' => $stages,
        ];
    }

    /** Сколько длился простой (от включения режима обслуживания до снятия). */
    private function maintenanceSeconds(SystemUpdate $update): ?int
    {
        $started = null;
        $finished = null;
        foreach ($this->journal->entries((int) $update->id) as $entry) {
            if ((string) ($entry['op'] ?? '') !== 'stage') {
                continue;
            }
            $at = isset($entry['at']) ? strtotime((string) $entry['at']) : false;
            if ($at === false) {
                continue;
            }
            // Простой начинается с подмены файлов и кончается снятием режима
            // обслуживания (переход в DONE). Подготовка идёт без простоя.
            if ($started === null && (string) ($entry['name'] ?? '') === 'swapping') {
                $started = $at;
            }
            if ($started !== null && (string) ($entry['to_status'] ?? '') === \Nabilet\Modules\Updater\Domain\UpdateStatus::DONE) {
                $finished = $at;
            }
        }

        return $started !== null && $finished !== null ? max(0, $finished - $started) : null;
    }

    private function writeState(SystemUpdate $update): void
    {
        $state = $update->toAdminArray() + [
            'updated_at' => now()->toIso8601String(),
            'locked' => $update->locked_at !== null,
        ];
        $this->storage->writeState((int) $update->id, $state);
    }
}
