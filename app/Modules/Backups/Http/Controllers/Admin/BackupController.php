<?php

declare(strict_types=1);

namespace Nabilet\Modules\Backups\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Nabilet\Core\Errors\NotFoundError;
use Nabilet\Core\Errors\ValidationError;
use Nabilet\Modules\Backups\Jobs\RestoreBackupJob;
use Nabilet\Modules\Backups\Jobs\RunBackupJob;
use Nabilet\Modules\Backups\Services\BackupRestoreService;
use Nabilet\Modules\Backups\Services\BackupRestoreStatus;
use Nabilet\Modules\Backups\Services\BackupScheduleSettings;
use Nabilet\Modules\Backups\Services\EmergencyAccess;
use Nabilet\Modules\Backups\Services\YandexDiskBackupService;
use Nabilet\Modules\Backups\Services\YandexDiskSettings;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Illuminate\Http\UploadedFile;

/**
 * Ручное скачивание локальных резервных копий (админка, ТЗ §72).
 *
 * Локальные копии живут в `storage/app/backups` — ровно там, где их создаёт
 * `YandexDiskBackupService::createDatabaseBackup()`/`createFullBackup()`. Чтобы
 * файл можно было скачать, бэкап должен быть создан с `--keep-local` (иначе после
 * выгрузки на Яндекс.Диск локальный файл удаляется).
 *
 * Защита:
 *   - маршруты под `['auth:api', 'admin']` — только сотрудник с ролью admin;
 *   - имя файла строго валидируется (`basename` + строгий regex) — обход пути
 *     (`../`, абсолютный путь) невозможен;
 *   - несуществующий файл — 404 (неотличимо от отсутствующего).
 */
final class BackupController extends Controller
{
    private const DIR = 'backups';

    public function __construct(
        private readonly YandexDiskSettings $settings,
        private readonly YandexDiskBackupService $disk,
        private readonly BackupRestoreService $restore,
        private readonly BackupRestoreStatus $restoreStatus,
        private readonly EmergencyAccess $emergency,
    ) {}

    /**
     * Список локальных бэкапов (имя, размер, дата), от новых к старым.
     */
    public function index(): JsonResponse
    {
        $dir = storage_path('app/' . self::DIR);

        if (! is_dir($dir)) {
            return response()->json(['data' => []]);
        }

        $files = glob($dir . '/*') ?: [];

        $data = [];

        foreach ($files as $path) {
            if (! is_file($path)) {
                continue;
            }

            $data[] = [
                'name' => basename($path),
                'size' => filesize($path),
                'modified_at' => filemtime($path),
            ];
        }

        usort($data, static fn (array $a, array $b): int => $b['modified_at'] <=> $a['modified_at']);

        return response()->json(['data' => $data]);
    }

    /**
     * Скачивание конкретного файла.
     */
    public function download(string $file): BinaryFileResponse
    {
        $safe = $this->safeName($file);

        $full = storage_path('app/' . self::DIR . '/' . $safe);

        if (! is_file($full)) {
            throw new NotFoundError('Backup', $file);
        }

        return response()->download($full, $safe);
    }

    /** Расписание автобэкапов (частота, тип, место, хранение, шифрование, проверка, уведомления). */
    public function schedule(): JsonResponse
    {
        return response()->json(['data' => BackupScheduleSettings::forAdmin()]);
    }

    /**
     * Сохранить расписание. Планировщик читает этот же файл при каждом запуске
     * cron, поэтому изменения применяются без деплоя и правки routes/console.php.
     */
    public function saveSchedule(Request $request): JsonResponse
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'frequency' => ['required', 'string', 'in:' . implode(',', array_keys(BackupScheduleSettings::FREQUENCIES))],
            'time' => ['required', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'weekday' => ['required', 'integer', 'between:1,7'],
            'mode' => ['required', 'string', 'in:' . implode(',', BackupScheduleSettings::MODES)],
            'location' => ['required', 'string', 'in:' . implode(',', BackupScheduleSettings::LOCATIONS)],
            'keep' => ['required', 'integer', 'between:0,365'],
            'encrypt' => ['required', 'boolean'],
            'verify' => ['required', 'boolean'],
            'notify_email' => ['nullable', 'email', 'max:255'],
        ]);

        if ($data['location'] === 'yandex'
            && (string) (config('services.yandex_disk.oauth_token') ?? '') === '') {
            return response()->json(['error' => [
                'code' => 'YANDEX_NOT_CONNECTED',
                'message' => 'Для хранения на Яндекс.Диске сначала подключите Диск в этом разделе.',
                'details' => [],
            ]], 422);
        }

        $saved = BackupScheduleSettings::save($data);

        return response()->json(['data' => $saved + [
            'frequency_labels' => BackupScheduleSettings::FREQUENCIES,
            'token_configured' => (string) (config('services.yandex_disk.oauth_token') ?? '') !== '',
            'yandex_required' => $saved['location'] === 'yandex',
        ]]);
    }

    /** Состояние подключения к Диску и последнего запуска. */
    public function settings(): JsonResponse
    {
        return response()->json(['data' => $this->settings->forAdmin()]);
    }

    /** Сохранить ClientID приложения Яндекс OAuth. */
    public function saveClientId(Request $request): JsonResponse
    {
        $data = $request->validate([
            'client_id' => ['required', 'string', 'max:255'],
        ]);
        $this->settings->saveClientId((string) $data['client_id']);

        return response()->json(['data' => $this->settings->forAdmin()]);
    }

    /**
     * Принять токен из OAuth-колбэка (fragment обработал браузер).
     *
     * Токен шифруется и больше НЕ возвращается наружу — только признак
     * «подключён». Никогда не пишем его в логи и в ответ.
     */
    public function saveToken(Request $request): JsonResponse
    {
        $data = $request->validate([
            'access_token' => ['required', 'string', 'max:2048'],
            'client_id' => ['sometimes', 'nullable', 'string', 'max:255'],
            'backups_path' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        if (isset($data['client_id'])) {
            $this->settings->saveClientId((string) $data['client_id']);
        }
        if (isset($data['backups_path'])) {
            $this->settings->saveBackupsPath((string) $data['backups_path']);
        }
        $this->settings->saveToken((string) $data['access_token']);

        \Illuminate\Support\Facades\Log::channel('security')->info('Yandex Disk connected', [
            'user_id' => $request->user()?->getAuthIdentifier(),
        ]);

        return response()->json(['data' => $this->settings->forAdmin()]);
    }

    public function disconnect(): JsonResponse
    {
        $this->settings->forgetToken();

        return response()->json(['data' => $this->settings->forAdmin()]);
    }

    /** Проверить токен дешёвым запросом к API Диска. */
    public function testConnection(): JsonResponse
    {
        $result = $this->disk->testConnection();

        return response()->json(['data' => $result], $result['ok'] ? 200 : 422);
    }

    /** Резервные копии на Диске (только имена — скачивание через Диск). */
    public function remote(): JsonResponse
    {
        try {
            return response()->json(['data' => $this->disk->listRemoteBackups()]);
        } catch (\Throwable $e) {
            throw new ValidationError(['disk' => [$e->getMessage()]]);
        }
    }

    /** Скачать копию с Диска в локальное хранилище. */
    public function yandexDownload(Request $request): JsonResponse
    {
        $data = $request->validate([
            'path' => ['required', 'string', 'max:1024'],
        ]);
        $path = (string) $data['path'];

        if (! $this->settings->isConnected()) {
            throw new ValidationError(['disk' => ['Яндекс.Диск не подключён.']]);
        }

        try {
            $downloaded = $this->disk->downloadFromYandexDisk($path);
        } catch (\Throwable $e) {
            throw new ValidationError(['disk' => [$e->getMessage()]]);
        }

        \Illuminate\Support\Facades\Log::channel('security')->info('Backup downloaded from Yandex Disk', [
            'name' => $downloaded['name'],
            'size' => $downloaded['size'],
            'user_id' => $request->user()->getAuthIdentifier(),
        ]);

        return response()->json(['data' => $downloaded + ['queued' => false]]);
    }

    /**
     * Поставить бэкап в очередь. Режим db | files | full.
     *
     * Сам mysqldump НЕ запускается здесь: результат приходит в статусе
     * последнего запуска, который пишет RunBackupJob.
     */
    public function run(Request $request): JsonResponse
    {
        $data = $request->validate([
            'mode' => ['required', 'string', 'in:db,files,full'],
            'location' => ['sometimes', 'string', 'in:auto,local'],
        ]);
        $mode = (string) $data['mode'];
        $local = ($data['location'] ?? 'auto') === 'local';

        if (! $local && ! $this->settings->isConnected()) {
            throw new ValidationError(['disk' => ['Яндекс.Диск не подключён. Выберите локальную копию (location=local) или подключите Диск.']]);
        }

        RunBackupJob::dispatch($mode, (int) $request->user()->getAuthIdentifier(), $local);
        $this->settings->recordRun($mode . ($local ? '/local' : ''), 'queued', 'Задача поставлена в очередь.');

        \Illuminate\Support\Facades\Log::channel('security')->info('Backup queued', [
            'mode' => $mode,
            'local' => $local,
            'user_id' => $request->user()->getAuthIdentifier(),
        ]);

        return response()->json(['data' => [
            'queued' => true,
            'mode' => $mode,
            'location' => $local ? 'local' : 'disk',
            'message' => $local
                ? 'Локальный бэкап поставлен в очередь.'
                : 'Бэкап поставлен в очередь. Результат появится в статусе последнего запуска.',
        ]], 202);
    }

    /**
     * Импорт загруженного архива + предварительная проверка.
     *
     * Загруженный файл сохраняется в локальное хранилище и сразу проверяется
     * (`BackupRestoreService::details`): формат, целостность, тип и доступные
     * режимы восстановления возвращаются интерфейсу ДО запуска мастера.
     */
    public function import(Request $request): JsonResponse
    {
        /** @var UploadedFile|null $file */
        $file = $request->file('file');
        if ($file === null) {
            throw new ValidationError(['file' => ['Выберите файл резервной копии.']]);
        }

        $real = $file->getRealPath();
        if ($real === false) {
            throw new ValidationError(['file' => ['Не удалось прочитать загруженный файл.']]);
        }

        $imported = $this->restore->import($real, (string) $file->getClientOriginalName(), (int) $file->getSize());
        $details = $this->restore->details($imported['name']);

        \Illuminate\Support\Facades\Log::channel('security')->info('Backup archive imported', [
            'name' => $imported['name'],
            'type' => $details['type'],
            'user_id' => $request->user()->getAuthIdentifier(),
        ]);

        return response()->json(['data' => $details]);
    }

    /**
     * Шаг «Проверить» мастера восстановления.
     *
     * Возвращает дату, тип, источник, доступные режимы и итоги проверок копии
     * ДО подтверждения. `env.txt` и другие секреты из архива никогда не
     * попадают в ответ: манифест отдаётся только по белому списку полей.
     */
    public function details(string $file): JsonResponse
    {
        $details = $this->restore->details($file);
        $path = $this->restore->resolveLocalPath($file);
        $manifest = is_array($details['manifest'] ?? null) ? $details['manifest'] : [];
        $safeManifest = [];
        foreach (['created_at', 'type', 'app_version', 'schema_version', 'includes', 'excludes',
            'config_included', 'checksums'] as $key) {
            if (array_key_exists($key, $manifest)) {
                $safeManifest[$key] = $manifest[$key];
            }
        }

        return response()->json(['data' => [
            'file' => $details['file'],
            'type' => $details['type'],
            'source' => 'local',
            'created_at' => date('c', (int) filemtime($path)),
            'size' => (int) filesize($path),
            'ok' => (bool) $details['ok'],
            'targets' => $details['targets'],
            'checks' => $details['checks'],
            'manifest' => $safeManifest === [] ? null : $safeManifest,
            'warnings' => [
                'Восстановление базы затронет заказы, билеты и продажи, появившиеся после даты копии.',
                'Текущие файлы storage/app/public будут заменены файлами из копии (для режимов files и full).',
            ],
        ]]);
    }

    /**
     * Восстановление из локального бэкапа.
     *
     * Как и создание бэкапа, это тяжёлая операция: она уходит в очередь
     * (`RestoreBackupJob`), а этот запрос только валидирует архив и подтверждение
     * и возвращает 202. Результат — в `GET /admin/backups/restore-status`.
     */
    public function restore(string $file, Request $request): JsonResponse
    {
        $data = $request->validate([
            'target' => ['required', 'string', 'in:database,files,full'],
            'confirm' => ['required', 'string'],
        ]);

        if (strtoupper(trim((string) $data['confirm'])) !== BackupRestoreService::CONFIRM) {
            throw new ValidationError(['confirm' => ['Подтверждение введено неверно.']]);
        }

        // Проверяем существование и пригодность ДО постановки в очередь.
        $details = $this->restore->details($file);
        if (! $details['ok']) {
            $failed = array_filter($details['checks'], static fn (array $c): bool => ! $c['ok']);
            $reasons = array_map(static fn (array $c): string => $c['name'].': '.$c['detail'], $failed);

            throw new ValidationError(['file' => ['Копия не прошла проверку: '.implode('; ', $reasons)]]);
        }
        if (! in_array((string) $data['target'], $details['targets'], true)) {
            throw new ValidationError(['target' => ['Для этого архива недоступен режим '.$data['target'].'.']]);
        }

        // Статус и журнал начинает само задание: оно первым проверяет лок,
        // возможности хостинга и страховочную копию (до любой записи).
        RestoreBackupJob::dispatch($details['file'], (string) $data['target'], (int) $request->user()->getAuthIdentifier());

        \Illuminate\Support\Facades\Log::channel('security')->info('Restore queued', [
            'file' => $details['file'],
            'target' => $data['target'],
            'user_id' => $request->user()->getAuthIdentifier(),
        ]);

        return response()->json(['data' => [
            'queued' => true,
            'file' => $details['file'],
            'target' => $data['target'],
            'message' => 'Восстановление поставлено в очередь. Сайт будет временно на паузе.',
        ]], 202);
    }

    /** Статус последнего восстановления (результат из очереди). */
    public function restoreStatus(): JsonResponse
    {
        $data = $this->restoreStatus->read();

        return response()->json(['data' => $data]);
    }

    /** Включить/выключить аварийный интерфейс восстановления. */
    public function emergencyMode(Request $request): JsonResponse
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
        ]);
        $enabled = (bool) $data['enabled'];

        if ($enabled) {
            $issued = $this->emergency->enable();
            $notice = 'Аварийный интерфейс включён на ограниченное время. Откройте ссылку с ключом; после восстановления режим отключится сам.';
            $payload = [
                'enabled' => true,
                'url' => '/emergency-restore.php?key=' . $issued['key'],
                'expires_at' => $issued['expires_at'],
                'notice' => $notice,
            ];
        } else {
            $this->emergency->disable();
            $payload = [
                'enabled' => false,
                'url' => '/emergency-restore.php',
                'expires_at' => null,
                'notice' => 'Аварийный интерфейс отключён.',
            ];
        }

        \Illuminate\Support\Facades\Log::channel('security')->info('Emergency restore mode toggled', [
            'enabled' => $enabled,
            'expires_at' => $payload['expires_at'],
            'user_id' => $request->user()->getAuthIdentifier(),
        ]);

        return response()->json(['data' => $payload]);
    }

    /** Состояние аварийного режима (без выдачи ключа). */
    public function emergencyStatus(): JsonResponse
    {
        $expiresAt = $this->emergency->expiresAt();

        return response()->json(['data' => [
            'enabled' => $expiresAt !== null,
            'url' => '/emergency-restore.php',
            'expires_at' => $expiresAt,
        ]]);
    }

    /**
     * Допустимое имя файла: никакой навигации по директориям.
     */
    private function safeName(string $file): string
    {
        $base = basename($file);

        if ($base !== $file || preg_match('/^[A-Za-z0-9._-]+$/', $file) !== 1) {
            throw new NotFoundError('Backup', $file);
        }

        return $base;
    }
}
