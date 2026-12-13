<?php

declare(strict_types=1);

namespace Nabilet\Modules\Updater\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Nabilet\Modules\Backups\Services\BackupVerifier;
use Nabilet\Modules\Backups\Services\YandexDiskSettings;
use Nabilet\Modules\System\Services\HostChecks;
use Nabilet\Modules\Updater\Domain\ReleaseManifest;

/**
 * Блокирующие проверки перед скачиванием и подменой файлов.
 *
 * Возвращает структуру, а не бросает исключение: причина отказа должна быть
 * видна на экране обновления целиком (диск, cron, бэкап, миграции), а не по
 * одному сообщению за раз. Ответственность за «что делать дальше» — у оркестратора.
 */
final class UpdatePreflight
{
    public function __construct(
        private readonly HostChecks $host,
        private readonly ManifestVerifier $verifier,
        private readonly UpdateStorage $storage,
        private readonly YandexDiskSettings $backups,
    ) {
    }

    /**
     * @param  array<string, mixed>|null  $package  метаданные загруженного пакета
     * @return array{ok: bool, problems: list<string>, warnings: list<string>, backup: array<string, mixed>, disk: array<string, mixed>}
     */
    public function check(ReleaseManifest $manifest, ?array $package = null): array
    {
        $problems = [];
        $warnings = [];

        if (! is_file(storage_path('install.lock'))) {
            $problems[] = 'Система не установлена: отсутствует storage/install.lock.';
        }

        $current = (string) config('nabilet.version', '0.0.0');
        if (! $manifest->appliesTo($current)) {
            $problems[] = sprintf('Релиз %s не является обновлением для версии %s.', $manifest->version, $current);
        }

        try {
            $this->verifier->verifyPlatform($manifest);
        } catch (\Nabilet\Core\Errors\AppError $e) {
            $problems[] = $e->getMessage();
        }

        $disk = $this->host->diskSpace();
        $need = $this->requiredBytes($manifest, $package);
        if ($need['archive'] <= 0) {
            // Нулевой размер архива раньше давал «проверку пройдена»: место
            // считалось по мусорной оценке, а подмена начиналась без
            // возможности доказать, что архив вообще помещается.
            $problems[] = 'Не удалось определить размер архива обновления: проверка свободного места невозможна. Загрузите пакет заново.';
        }
        if ((string) $disk['status'] === 'error') {
            $problems[] = 'Не удалось определить свободное место на диске.';
        } elseif (! isset($disk['free_bytes'])) {
            $problems[] = 'Не удалось определить свободное место на диске.';
        } elseif ((int) $disk['free_bytes'] < $need['total']) {
            $problems[] = sprintf(
                'Нужно не менее %.1f МБ свободного места: архив %.1f МБ, распаковка %.1f МБ, страховочная копия %.1f МБ, запас %.1f МБ. Свободно %.1f МБ.',
                $need['total'] / 1024 / 1024,
                $need['archive'] / 1024 / 1024,
                $need['staging'] / 1024 / 1024,
                $need['backup'] / 1024 / 1024,
                $need['headroom'] / 1024 / 1024,
                (int) $disk['free_bytes'] / 1024 / 1024,
            );
        } elseif ((string) $disk['status'] === 'warning') {
            $warnings[] = 'Диск заполнен более чем на 80 % — после обновления места станет меньше.';
        }

        foreach ([base_path(), storage_path(), base_path('bootstrap/cache'), base_path('public_html')] as $dir) {
            if (is_dir($dir) && ! is_writable($dir)) {
                $problems[] = 'Нет прав на запись: ' . $dir;
            }
        }

        if (! $this->storage->heartbeatFresh()) {
            $problems[] = 'Планировщик не запускался больше трёх минут. Проверьте cron с artisan schedule:run.';
        }

        $pending = $this->pendingMigrations();
        if ($pending !== []) {
            $problems[] = 'Есть неприменённые миграции от предыдущей попытки: ' . implode(', ', array_slice($pending, 0, 3));
        }

        $backup = $this->backupState();
        if ((bool) config('updates.require_backup', true) && ! $backup['fresh']) {
            if ($backup['remote_fresh']) {
                $warnings[] = 'На Яндекс.Диске есть свежая копия, но её содержимое нельзя проверить локально. Перед обновлением будет создана проверяемая локальная копия.';
            } elseif (! $backup['disk_connected'] && ! (bool) config('updates.allow_local_backup', true)) {
                $problems[] = 'Нет проверяемой свежей полной копии, а локальные бэкапы запрещены настройками.';
            } elseif (! $backup['disk_connected']) {
                $warnings[] = 'Будет создан локальный полный бэкап (без выгрузки на Яндекс.Диск).';
            } else {
                $warnings[] = 'Будет создана полная резервная копия перед обновлением.';
            }
        }

        return [
            'ok' => count($problems) === 0,
            'problems' => $problems,
            'warnings' => $warnings,
            'backup' => $backup,
            'disk' => [
                'free_bytes' => (int) ($disk['free_bytes'] ?? 0),
                'required_bytes' => $need['total'],
                'archive_bytes' => $need['archive'],
                'staging_bytes' => $need['staging'],
                'backup_bytes' => $need['backup'],
                'headroom_bytes' => $need['headroom'],
            ],
        ];
    }

    /**
     * Реальная потребность в свободном месте на одном томе.
     *
     * Обновление хранит одновременно: загруженный ZIP, его копию для операции,
     * распакованный staging, страховочную копию и запас. Оценка «3 × размер
     * архива» занижала потребность у архивов с большим vendor и не учитывала
     * фактический размер распаковки из манифеста/метаданных загрузки.
     *
     * @param  array<string, mixed>|null  $package
     * @return array{archive: int, staging: int, backup: int, headroom: int, total: int}
     */
    public function requiredBytes(ReleaseManifest $manifest, ?array $package): array
    {
        // Приоритет — фактически загруженный файл: его размер сервер измерил
        // сам. Подписанный размер манифеста используется как резерв, потому что
        // для ленты файла на диске ещё нет.
        $archive = $package !== null ? max(0, (int) ($package['size'] ?? 0)) : 0;
        if ($archive <= 0) {
            $archive = max(0, $manifest->sizeBytes);
        }

        $staging = $package !== null ? max(0, (int) ($package['unpacked'] ?? 0)) : 0;
        if ($staging <= 0) {
            // Лента не сообщает распакованный объём: берём консервативную
            // оценку из фактического архива, но не меньше 32 МБ.
            $staging = max(32 * 1024 * 1024, $archive * 3);
        }

        $backup = $this->latestBackupBytes();
        if ($backup <= 0) {
            $backup = max(64 * 1024 * 1024, $archive * 3);
        }
        if ($archive <= 0) {
            // Неизвестный архив: оценку не выдаём, чтобы не пропустить подмену
            // при нехватке места. `check()` превратит это в блокирующую ошибку.
            return ['archive' => 0, 'staging' => 0, 'backup' => 0, 'headroom' => 0, 'total' => 0];
        }

        $headroom = max(0, (int) config('updates.disk_headroom_bytes', 64 * 1024 * 1024));
        $total = $archive * 2 + $staging + $backup + $headroom;

        return [
            'archive' => $archive,
            'staging' => $staging,
            'backup' => $backup,
            'headroom' => $headroom,
            'total' => $total,
        ];
    }

    /** Размер последней полной копии — реальная верхняя оценка страховочной копии. */
    private function latestBackupBytes(): int
    {
        $dir = storage_path('app/backups');
        $best = 0;
        foreach (['full_*.zip', 'full_*.zip.enc'] as $pattern) {
            foreach (glob($dir . '/' . $pattern) ?: [] as $file) {
                $size = (int) @filesize($file);
                if ($size > $best) {
                    $best = $size;
                }
            }
        }

        return $best;
    }

    /**
     * Свежая полная копия, пригодность которой подтверждена проверкой.
     *
     * Успешная запись «на Диск» сама по себе доказательством не является:
     * в ней нет ни файла, ни контрольной суммы. Поэтому `fresh` означает
     * только локально проверенный архив; удалённая запись отражается отдельно
     * и приводит к созданию проверяемой копии перед обновлением.
     *
     * @return array{fresh: bool, verified: bool, remote_fresh: bool, needs_run: bool, disk_connected: bool, detail: string}
     */
    public function backupState(): array
    {
        $last = $this->host->lastBackup();
        $localFresh = $this->hasFreshLocalFullBackup();

        // Штатный `backup:run` после выгрузки удаляет локальный файл, поэтому
        // успешная полная копия на Диске тоже учитывается — но только как
        // сигнал remote_fresh, а не как доказательство пригодности.
        $remote = $this->backups->forAdmin()['last_run'] ?? [];
        $remoteAt = isset($remote['at']) ? strtotime((string) $remote['at']) : false;
        $remoteFresh = ($remote['status'] ?? '') === 'success'
            && ($remote['mode'] ?? '') === 'full'
            && $remoteAt !== false
            && $remoteAt >= time() - (int) config('updates.backup_max_age_hours', 6) * 3600;
        $fresh = $localFresh;

        return [
            'fresh' => $fresh,
            'verified' => $localFresh,
            'remote_fresh' => $remoteFresh,
            'needs_run' => ! $fresh && (bool) config('updates.require_backup', true),
            'disk_connected' => $this->backups->isConnected(),
            'detail' => isset($last['message']) ? (string) $last['message'] : (string) ($last['last_backup'] ?? ''),
        ];
    }

    /** Свежий полный архив именно в локальном каталоге бэкапов. */
    public function hasFreshLocalFullBackup(): bool
    {
        $dir = storage_path('app/backups');
        $threshold = time() - (int) config('updates.backup_max_age_hours', 6) * 3600;

        $key = (string) config('nabilet.backup.encryption_key', '');
        $verifier = new BackupVerifier($key);

        foreach (['full_*.zip', 'full_*.zip.enc'] as $pattern) {
            foreach (glob($dir . '/' . $pattern) ?: [] as $file) {
                $mtime = @filemtime($file);
                if ($mtime === false || $mtime < $threshold || (int) filesize($file) <= 0) {
                    continue;
                }
                // Одна проверка на оба формата: ZIP открывается, внутри есть
                // SQL-дамп, нет .env и ZIP Slip; для .enc дополнительно
                // проверяются ключ и HMAC, затем содержимое после расшифровки.
                if ($verifier->verify($file)['ok']) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return list<string> */
    private function pendingMigrations(): array
    {
        if (! Schema::hasTable('migrations')) {
            return [];
        }

        $ran = DB::table('migrations')->pluck('migration')->all();
        $ran = array_map('strval', $ran);
        $pending = [];

        foreach (glob(database_path('migrations/*.php')) ?: [] as $path) {
            $name = basename($path, '.php');
            if (! in_array($name, $ran, true)) {
                $pending[] = $name;
            }
        }

        return $pending;
    }
}
