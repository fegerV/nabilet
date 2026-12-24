<?php

declare(strict_types=1);

namespace Nabilet\Modules\Updater\Services;

use Illuminate\Support\Facades\DB;
use Nabilet\Modules\Backups\Services\BackupRestoreGuard;
use Nabilet\Modules\Updater\Domain\ReleaseManifest;
use Nabilet\Modules\Updater\Domain\SpaceRequirement;

/**
 * Готовность виртуального хостинга к обновлению.
 *
 * Не меняет файлов кода, БД и конфигурации. Единственная запись — временный
 * пробный файл квоты в `storage/framework`, который сразу удаляется: на
 * виртуальном хостинге `disk_free_space()` показывает свободное место
 * физического тома, а не остаток пользовательской квоты, поэтому одного
 * `disk_free_space()` недостаточно. Используется `nabilet:update:pull
 * --dry-run` и админским разделом состояния staging.
 *
 * Владельцы правил не дублируются: место считает `SpaceRequirement`,
 * возможность резервного копирования — `BackupRestoreGuard::preflight()`,
 * свежесть планировщика — `UpdateStorage::heartbeatFresh()`.
 */
final class HostingReadiness
{
    public function __construct(
        private readonly BackupRestoreGuard $backupGuard,
        private readonly UpdateStorage $storage,
    ) {
    }

    /**
     * @return array{
     *   ok: bool,
     *   problems: list<string>,
     *   warnings: list<string>,
     *   details: array<string, mixed>
     * }
     */
    public function check(?ReleaseManifest $manifest = null): array
    {
        $problems = [];
        $warnings = [];
        $details = [];

        $details['php_version'] = PHP_VERSION;
        $details['php_binary'] = PHP_BINARY;
        $details['memory_limit'] = (string) ini_get('memory_limit');
        $details['max_execution_time'] = (string) ini_get('max_execution_time');
        $details['pull_max_run_seconds'] = (int) config('updates.pull_max_run_seconds', 50);

        if ((int) ini_get('max_execution_time') > 0 && (int) ini_get('max_execution_time') < 30) {
            $warnings[] = 'max_execution_time меньше 30 секунд: длительные шаги выполняет только CLI-крон.';
        }

        // 1. Требования манифеста (или базовый набор, если манифеста нет).
        $extensions = $manifest !== null ? $manifest->extensions : ['openssl', 'zip', 'pdo', 'mbstring', 'json'];
        $missing = [];
        foreach ($extensions as $extension) {
            if (! extension_loaded($extension)) {
                $missing[] = $extension;
            }
        }
        if ($missing !== []) {
            $problems[] = 'Отсутствуют расширения PHP: ' . implode(', ', $missing);
        }
        if ($manifest !== null
            && (version_compare(PHP_VERSION, $manifest->phpMin, '<') || version_compare(PHP_VERSION, $manifest->phpMax, '>='))) {
            $problems[] = sprintf('Нужен PHP %s … %s, установлен %s.', $manifest->phpMin, $manifest->phpMax, PHP_VERSION);
        }

        // 2. Свободное место: архив + распакованный staging + бэкап.
        $free = @disk_free_space(storage_path());
        $details['free_bytes'] = $free === false ? null : (int) $free;
        $archiveBytes = $manifest !== null ? $manifest->sizeBytes : 0;
        $required = SpaceRequirement::requiredBytes($archiveBytes);
        $details['required_bytes'] = $required;
        // Оценка ФС — только первый фильтр. На виртуальном хостинге квота
        // пользователя может быть меньше свободного места тома, поэтому
        // готовность подтверждается реальной записью требуемого объёма во
        // временный файл (с последующим удалением). При отсутствии манифеста
        // (админская проверка) достаточно минимальной пробы 64 КиБ.
        $probeBytes = max(64 * 1024, $required);
        $probe = $this->probeQuota($probeBytes);
        $details['quota_probe'] = [
            'ok' => $probe['ok'],
            'bytes' => $probe['bytes'],
        ];
        if ($free === false) {
            $problems[] = 'Не удалось определить свободное место на диске.';
        } elseif (! SpaceRequirement::isEnough((int) $free, $archiveBytes)) {
            $problems[] = SpaceRequirement::describe($archiveBytes);
        }
        if (! $probe['ok']) {
            $problems[] = sprintf(
                'Квота хостинга не подтверждена записью пробного файла: записано %d из %d байт%s.',
                $probe['bytes'],
                $probeBytes,
                $probe['reason'] !== '' ? ' (' . $probe['reason'] . ')' : '',
            );
        }

        // 3. Права на запись в каталоги, которые меняет обновление.
        $writable = [];
        foreach ([base_path(), storage_path(), base_path('bootstrap/cache'), base_path('public_html')] as $dir) {
            $ok = is_dir($dir) && is_writable($dir);
            $writable[$dir] = $ok;
            if (! $ok) {
                $problems[] = 'Нет прав на запись: ' . $dir;
            }
        }
        $details['writable'] = $writable;

        // 4. Защищённые данные на месте: .env и APP_KEY не должны потеряться.
        $envPath = base_path('.env');
        $details['env_present'] = is_file($envPath);
        if (! is_file($envPath)) {
            $problems[] = 'Файл .env не найден: обновление не должно запускаться без конфигурации.';
        } elseif (trim((string) env('APP_KEY', '')) === '') {
            $problems[] = 'APP_KEY пуст: после обновления сессии и шифрование не восстановятся.';
        }

        // 5. Возможность резервного копирования (переиспользуем владельца).
        $backup = $this->backupGuard->preflight(true);
        $details['backup_capability'] = $backup['checks'];
        if (! $backup['ok']) {
            $failed = [];
            foreach ($backup['checks'] as $check) {
                // Форма `preflight()` объявлена как
                // `array{name:string, ok:bool, detail:string}` — все три поля
                // обязательны, поэтому подстраховка `??` здесь была бы копией
                // уже объявленного контракта.
                $name = $check['name'];
                $detail = $check['detail'];
                if ($check['ok'] === false) {
                    $failed[] = $name . ': ' . $detail;
                }
            }
            // `mysqldump` нужен для самой копии, а клиент `mysql` — для её
            // применения при откате. Формулировка «резервное копирование
            // недоступно» вводила бы в заблуждение, когда копия как раз
            // делается, а не хватает именно возможности отката.
            $problems[] = 'Недостаточно возможностей для резервного копирования и отката: '
                . implode('; ', $failed)
                . '. Нужны CLI `mysqldump` (создание копии) и `mysql` (применение копии при откате), '
                . 'доступный exec() и расширение zip.';
        }

        // 6. Соединение с БД (без запросов на запись).
        try {
            DB::connection()->getPdo();
            $details['database'] = 'ok';
        } catch (\Throwable $e) {
            $details['database'] = 'error';
            $problems[] = 'Нет подключения к базе данных: ' . mb_substr($e->getMessage(), 0, 200);
        }

        // 7. Планировщик (крон) жив.
        $maxAge = (int) config('updates.heartbeat_max_age_seconds', 180);
        $cronInterval = (int) config('updates.cron_interval_seconds', 60);
        $details['heartbeat_max_age_seconds'] = $maxAge;
        $details['cron_interval_seconds'] = $cronInterval;
        $details['heartbeat_fresh'] = $this->storage->heartbeatFresh($maxAge);
        if (! $details['heartbeat_fresh']) {
            $warnings[] = sprintf('Планировщик не запускался больше %d секунд: проверьте cron.', $maxAge);
        }

        // Допустимый возраст метки обязан перекрывать интервал крона с запасом
        // на длительность самого тика. Иначе `UpdatePreflight` (для него
        // протухшая метка — БЛОКИРУЮЩАЯ проблема) отклонит каждое обновление
        // на живом, но редком кроне: на виртуальном хостинге это 5 минут.
        if ($maxAge < $cronInterval + 60) {
            $problems[] = sprintf(
                'Допустимый возраст метки планировщика (%d с) меньше интервала крона (%d с) с запасом: '
                . 'предполётная проверка сочтёт планировщик мёртвым и обновление не применится. '
                . 'Задайте NABILET_UPDATE_HEARTBEAT_MAX_AGE не менее %d.',
                $maxAge,
                $cronInterval,
                $cronInterval + 60,
            );
        }

        return [
            'ok' => $problems === [],
            'problems' => $problems,
            'warnings' => $warnings,
            'details' => $details,
        ];
    }

    /**
     * Неразрушающая проверка пользовательской квоты реальной записью.
     *
     * Пишет ровно `$bytes` (не меньше 64 КиБ) во временный файл в
     * `storage/framework` и удаляет его в `finally` даже при ошибке. Возвращает
     * фактически записанный объём, чтобы проблему было видно в `details`.
     *
     * @return array{ok: bool, bytes: int, reason: string}
     */
    private function probeQuota(int $bytes): array
    {
        $target = max(64 * 1024, $bytes);
        $dir = storage_path('framework');
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            return ['ok' => false, 'bytes' => 0, 'reason' => 'каталог storage/framework недоступен'];
        }

        try {
            $name = '.quota-probe-' . bin2hex(random_bytes(8)) . '.tmp';
        } catch (\Throwable) {
            $name = '.quota-probe-' . str_replace('.', '', uniqid('', true)) . '.tmp';
        }
        $path = $dir . '/' . $name;
        $handle = @fopen($path, 'xb');
        if ($handle === false) {
            return ['ok' => false, 'bytes' => 0, 'reason' => 'не удалось создать пробный файл'];
        }

        $written = 0;
        $error = '';
        $chunk = str_repeat("\0", 64 * 1024);
        try {
            while ($written < $target) {
                $want = min(strlen($chunk), $target - $written);
                $piece = $want === strlen($chunk) ? $chunk : substr($chunk, 0, $want);
                $count = @fwrite($handle, $piece);
                if ($count === false || $count === 0) {
                    $error = 'запись прервана';
                    break;
                }
                $written += $count;
            }
            @fflush($handle);
        } finally {
            @fclose($handle);
            @unlink($path);
        }

        return ['ok' => $written === $target && $error === '', 'bytes' => $written, 'reason' => $error];
    }
}
