<?php

declare(strict_types=1);

namespace Nabilet\Modules\Backups\Console;

use Nabilet\Modules\Backups\Services\BackupScheduleSettings;
use Nabilet\Modules\Backups\Services\BackupVerifier;
use Nabilet\Modules\Backups\Services\YandexDiskBackupService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Резервное копирование по расписанию (ТЗ §72).
 *
 * До появления этой команды `YandexDiskBackupService` не вызывался НИОТКУДА:
 * ни одной команды, ни одной задачи в `routes/console.php`. То есть контур
 * бэкапов существовал только в виде класса — отказ диска означал безвозвратную
 * потерю данных, а «резервное копирование» в документации не имело исполнителя.
 *
 * Команда намеренно возвращает ненулевой код при неудаче: планировщик и
 * мониторинг должны видеть провал, а не «тихо ничего не сделал».
 */
final class RunBackupCommand extends Command
{
    protected $signature = 'backup:run
        {--mode=full : Режим: db (только БД), files (только файлы), full (БД + файлы)}
        {--database-only : Только дамп БД, без файлов storage (алиас --mode=db)}
        {--keep-local : Не удалять локальную копию после выгрузки}
        {--local : Создать только локальную копию без выгрузки на Диск (Диск не требуется)}
        {--no-encrypt : НЕ шифровать бэкап (по умолчанию шифруем, если задан ключ)}
        {--keep= : Сколько последних копий хранить в каждой очереди (по умолчанию NABILET_BACKUP_KEEP)}
        {--no-rotate : Не удалять старые копии после успешной выгрузки}';

    protected $description = 'Создать резервную копию и выгрузить её во внешнее хранилище (Яндекс.Диск)';

    public function handle(): int
    {
        // Настройки читаются из того же файла, которым управляет админка:
        // уведомление и проверка копии — часть расписания, а не отдельная
        // команда, которую владелец забудет включить.
        $settings = BackupScheduleSettings::load();

        $exitCode = $this->runBackup($settings);

        $this->notify($settings, $exitCode);

        return $exitCode;
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function runBackup(array $settings): int
    {
        $service = app(YandexDiskBackupService::class);

        $localOnly = (bool) $this->option('local');
        $token = (string) (config('services.yandex_disk.oauth_token') ?? '');

        if ($localOnly) {
            return $this->handleLocal($service, $settings);
        }

        if ($token === '') {
            // Без внешнего хранилища бэкап на том же диске не защищает от отказа
            // этого диска. Сообщаем громко и не делаем вид, что всё хорошо.
            Log::error('Backup skipped: YANDEX_DISK_OAUTH_TOKEN is not configured');

            $this->error('YANDEX_DISK_OAUTH_TOKEN не задан — выгрузка во внешнее хранилище невозможна. Используйте --local для локальной копии.');

            return self::FAILURE;
        }

        $keepLocal = (bool) $this->option('keep-local');

        // Шифрование по умолчанию: если ключ не задан — предупреждаем и идём
        // без шифрования (сохранение обратной совместимости), но громко.
        $encrypt = ! (bool) $this->option('no-encrypt');
        $hasKey = (string) (config('nabilet.backup.encryption_key') ?? '') !== '';

        if ($encrypt && ! $hasKey) {
            $this->warn('NABILET_BACKUP_ENCRYPTION_KEY не задан — бэкап пойдёт БЕЗ шифрования.');
            $encrypt = false;
        }

        $mode = $this->backupMode();

        try {
            $result = match ($mode) {
                'db' => $this->backupDatabaseOnly($service, $keepLocal, $encrypt),
                'files' => $service->createFilesBackup(deleteLocal: ! $keepLocal, encrypt: $encrypt),
                'full' => $service->createFullBackup(deleteLocal: ! $keepLocal, encrypt: $encrypt),
            };
        } catch (\Throwable $e) {
            Log::error('Backup failed', [
                'exception' => $e->getMessage(),
                'mode' => $mode,
            ]);

            $this->error('Резервное копирование не удалось: ' . $e->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Бэкап [%s] создан и выгружен: %s',
            $mode,
            (string) ($result['remote_path'] ?? '—'),
        ));

        // Проверка копии: скачиваем только что выгруженный файл и прогоняем те
        // же проверки, что перед восстановлением. Это ловит повреждение при
        // передаче, которое локальная проверка до выгрузки не увидела.
        if (! empty($settings['verify'])) {
            $verification = $this->verifyRemoteCopy(
                $service,
                (string) ($result['remote_path'] ?? ''),
                (bool) $this->option('keep-local'),
            );
            if (! $verification['ok']) {
                Log::error('Backup verification failed after upload', ['detail' => $verification['detail']]);
                $this->error('Копия выгружена, но НЕ прошла проверку: ' . $verification['detail']);

                return self::FAILURE;
            }
            $this->info('Копия проверена после выгрузки.');
        }

        // Ротация — ПОСЛЕ успешной выгрузки. До неё удалять старое нельзя:
        // если диск недоступен и новый бэкап не создан, старая копия остаётся
        // единственной. Сбой самой ротации не отменяет успешный бэкап — это
        // отдельная задача сопровождения, поэтому пишем предупреждение, а не
        // роняем команду.
        if (! (bool) $this->option('no-rotate')) {
            try {
                $this->rotate(
                    $service,
                    $this->rotationKeep(),
                    basename((string) ($result['remote_path'] ?? '')),
                );
            } catch (\Throwable $e) {
                Log::warning('Backup rotation failed', ['exception' => $e->getMessage()]);
                $this->warn('Ротация старых копий не удалась: ' . $e->getMessage());
            }
        }

        return self::SUCCESS;
    }

    /**
     * Создать только локальную копию, без выгрузки на Диск.
     *
     * Диск и токен не требуются. Ротация затрагивает только локальные копии.
     *
     * @param  array<string, mixed>  $settings
     */
    private function handleLocal(YandexDiskBackupService $service, array $settings): int
    {
        $encrypt = ! (bool) $this->option('no-encrypt');
        $hasKey = (string) (config('nabilet.backup.encryption_key') ?? '') !== '';
        if ($encrypt && ! $hasKey) {
            $this->warn('NABILET_BACKUP_ENCRYPTION_KEY не задан — локальная копия пойдёт БЕЗ шифрования.');
            $encrypt = false;
        }

        $mode = $this->backupMode();

        try {
            $result = match ($mode) {
                'db' => ['path' => $db = $service->createDatabaseBackup($encrypt), 'name' => basename($db)],
                'files' => $service->createFilesBackupLocal($encrypt),
                'full' => $service->createFullBackupLocal($encrypt),
            };
        } catch (\Throwable $e) {
            Log::error('Local backup failed', ['exception' => $e->getMessage(), 'mode' => $mode]);
            $this->error('Локальная резервная копия не создана: ' . $e->getMessage());

            return self::FAILURE;
        }

        $name = (string) $result['name'];
        $this->info(sprintf('Локальный бэкап [%s] создан: %s', $mode, $name));

        if (! empty($settings['verify'])) {
            $verification = $this->verifyLocalCopy((string) ($result['path'] ?? ''));
            if (! $verification['ok']) {
                Log::error('Local backup verification failed', ['detail' => $verification['detail'], 'name' => $name]);
                $this->error('Локальная копия НЕ прошла проверку: ' . $verification['detail']);

                return self::FAILURE;
            }
            $this->info('Локальная копия проверена.');
        }

        if (! (bool) $this->option('no-rotate')) {
            try {
                $rotated = $service->rotateLocalBackups($this->rotationKeep(), $name !== '' ? [$name] : []);
                if ($rotated['deleted'] !== []) {
                    $this->line('Ротация локальных копий: удалено ' . count($rotated['deleted']) . '.');
                }
            } catch (\Throwable $e) {
                Log::warning('Local backup rotation failed', ['exception' => $e->getMessage()]);
                $this->warn('Ротация локальных копий не удалась: ' . $e->getMessage());
            }
        }

        return self::SUCCESS;
    }

    /** @return array{ok: bool, detail: string} */
    private function verifyLocalCopy(string $path): array
    {
        if ($path === '' || ! is_file($path)) {
            return ['ok' => false, 'detail' => 'файл копии не найден'];
        }

        $key = (string) config('nabilet.backup.encryption_key', '');
        $isZip = str_ends_with(strtolower($path), '.enc')
            || (string) file_get_contents($path, false, null, 0, 4) === "PK\x03\x04";

        if (! $isZip) {
            // Сырой SQL-дамп: проверяем структуру, а не ZIP-инварианты.
            return YandexDiskBackupService::dumpLooksValid($path)
                ? ['ok' => true, 'detail' => 'структура дампа найдена']
                : ['ok' => false, 'detail' => 'в дампе нет структуры таблиц'];
        }

        $result = (new BackupVerifier($key))->verify($path);
        $failed = [];
        foreach ($result['checks'] as $check) {
            if (! $check['ok']) {
                $failed[] = $check['name'] . ': ' . $check['detail'];
            }
        }

        return [
            'ok' => $result['ok'],
            'detail' => $result['ok'] ? 'проверки пройдены' : implode('; ', $failed),
        ];
    }

    /** @return array{ok: bool, detail: string} */
    private function verifyRemoteCopy(YandexDiskBackupService $service, string $remotePath, bool $keepLocal): array
    {
        if ($remotePath === '') {
            return ['ok' => false, 'detail' => 'путь выгруженной копии неизвестен'];
        }

        try {
            $download = $service->downloadFromYandexDisk($remotePath);
        } catch (\Throwable $e) {
            return ['ok' => false, 'detail' => 'не удалось скачать копию: ' . $e->getMessage()];
        }

        try {
            return $this->verifyLocalCopy($download['local']);
        } finally {
            if (! $keepLocal) {
                @unlink($download['local']);
            }
        }
    }

    /** @param array<string, mixed> $settings */
    private function notify(array $settings, int $exitCode): void
    {
        $to = trim((string) ($settings['notify_email'] ?? ''));
        if ($to === '') {
            return;
        }

        $ok = $exitCode === self::SUCCESS;
        $subject = ($ok ? 'Резервная копия создана' : 'Резервное копирование НЕ ВЫПОЛНЕНО')
            . ' — ' . (string) config('app.name', 'Nabilet');

        $body = implode("\n", [
            $ok
                ? 'Плановое резервное копирование завершилось успешно.'
                : 'Плановое резервное копирование завершилось ошибкой.',
            'Сайт: ' . (string) config('app.url', ''),
            'Режим: ' . (string) $this->option('mode') . ($this->option('local') ? ' (локально)' : ''),
            'Время: ' . gmdate('Y-m-d H:i:s') . ' UTC',
            '',
            $ok ? 'Проверьте раздел «Бэкапы», если включена проверка копий.' : 'Откройте журнал приложения и раздел «Бэкапы»; последняя пригодная копия сохранена.',
        ]);

        try {
            Mail::raw($body, static function ($message) use ($to, $subject): void {
                $message->to($to)->subject($subject);
            });
        } catch (\Throwable $e) {
            // Почта — уведомление, а не часть бэкапа: её отказ не отменяет копию.
            Log::warning('Backup notification failed', ['exception' => $e->getMessage()]);
        }
    }

    /** Режим бэкапа: --mode или устаревший --database-only как алиас. */
    private function backupMode(): string
    {
        if ($this->option('database-only')) {
            return 'db';
        }

        $mode = strtolower(trim((string) ($this->option('mode') ?? 'full')));
        if (! in_array($mode, ['db', 'files', 'full'], true)) {
            throw new \InvalidArgumentException('--mode должен быть db, files или full.');
        }

        return $mode;
    }

    /**
     * Сколько последних копий оставлять в каждой очереди.
     */
    private function rotationKeep(): int
    {
        $value = $this->option('keep');

        if ($value === null || $value === '') {
            $value = config('nabilet.backup.keep', 7);
        }

        if (! is_numeric($value) || (int) $value < 0) {
            throw new \InvalidArgumentException('--keep должен быть целым числом не меньше нуля.');
        }

        return (int) $value;
    }

    /**
     * Удалить старые копии локально и на Яндекс.Диске.
     *
     * Только что выгруженный файл защищён явно: даже при `--keep=0` он
     * остаётся. Это последняя линия обороны против политики, которая однажды
     * окажется слишком агрессивной.
     */
    private function rotate(YandexDiskBackupService $service, int $keep, string $currentFile): void
    {
        $protect = $currentFile !== '' ? [$currentFile] : [];

        $local = $service->rotateLocalBackups($keep, $protect);
        $this->reportRotation('локальных копий', $local);

        $remote = $service->rotateRemoteBackups($keep, $protect);
        $this->reportRotation('копий на Яндекс.Диске', $remote);
    }

    /**
     * @param  array{deleted: list<string>, failed: array<string, string>, kept: int}  $result
     */
    private function reportRotation(string $where, array $result): void
    {
        if ($result['deleted'] === []) {
            $this->line("Ротация {$where}: удалять нечего.");
        } else {
            $this->line(sprintf(
                'Ротация %s: удалено %d, оставлено %d.',
                $where,
                count($result['deleted']),
                $result['kept'],
            ));
        }

        foreach ($result['failed'] as $name => $error) {
            Log::warning('Backup rotation: cannot delete file', ['file' => $name, 'where' => $where, 'error' => $error]);
            $this->warn("Не удалось удалить {$name}: {$error}");
        }
    }

    /**
     * @return array{success: bool, remote_path: string|null, url: string|null}
     */
    private function backupDatabaseOnly(YandexDiskBackupService $service, bool $keepLocal, bool $encrypt): array
    {
        $path = $service->createDatabaseBackup($encrypt);

        $remoteDir = rtrim((string) config('services.yandex_disk.backups_path', '/backups'), '/');

        return $service->uploadToYandexDisk(
            $path,
            $remoteDir . '/' . basename($path),
            deleteLocal: ! $keepLocal,
        );
    }
}
