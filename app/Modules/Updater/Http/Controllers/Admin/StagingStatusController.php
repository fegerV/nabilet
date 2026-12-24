<?php

declare(strict_types=1);

namespace Nabilet\Modules\Updater\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Nabilet\Core\Errors\ValidationError;
use Nabilet\Modules\System\Services\HealthProbe;
use Nabilet\Modules\System\Services\InstalledRelease;
use Nabilet\Modules\Updater\Models\SystemUpdate;
use Nabilet\Modules\Updater\Services\HostingReadiness;
use Nabilet\Modules\Updater\Services\PullState;
use Nabilet\Modules\Updater\Services\UpdateOrchestrator;

/**
 * Состояние HTTPS Pull Deploy для админки.
 *
 * Эндпоинт ТОЛЬКО ЧИТАЕТ. Здесь нет ни одной команды, которую можно было бы
 * выполнить на сервере: ни `exec`, ни `Artisan::call`, ни загрузки архива.
 * Единственные пишущие действия — пауза и возобновление автоматической
 * подтяжки, и оба сводятся к файлу-маркеру `PullState`.
 *
 * ПОЧЕМУ ЭТО ОТДЕЛЬНЫЙ КОНТРОЛЛЕР, А НЕ МЕТОДЫ `UpdateController`
 *   У `UpdateController` другая аудитория: он управляет РУЧНЫМ обновлением
 *   (загрузка архива, старт, отмена, откат) и каждое его действие подтверждается
 *   фразой. Здесь — наблюдение за автоматическим контуром: что установлено, что
 *   доступно, что сломалось, на паузе ли подтяжка. Смешивать их значит дать
 *   экрану наблюдения те же права, что и экрану управления.
 *
 * ПОЧЕМУ QA-РЕЗУЛЬТАТОВ ЗДЕСЬ НЕТ
 *   Модуль QA зависит от updater (`app/Modules/QA/module.json`), поэтому
 *   обратный импорт создал бы циклическую зависимость модулей. Экран staging
 *   читает `GET /admin/qa/runs` — владелец результатов остаётся один.
 */
final class StagingStatusController extends Controller
{
    public function __construct(
        private readonly UpdateOrchestrator $orchestrator,
        private readonly PullState $pullState,
        private readonly InstalledRelease $installedRelease,
        private readonly HealthProbe $probe,
    ) {
    }

    /**
     * Сводка: установленная сборка, доступное обновление, состояние последнего
     * обновления, история, ошибки и пауза автоматической подтяжки.
     *
     * `readiness=1` дополнительно выполняет проверки хостинга. Они read-only,
     * но поднимают `BackupRestoreGuard::preflight()` (поиск mysqldump, проверка
     * доступа к БД), поэтому запускаются только по явному запросу, а не при
     * каждом открытии экрана.
     */
    public function status(Request $request, HostingReadiness $readiness): JsonResponse
    {
        $identity = $this->installedRelease->identity();
        $check = $this->orchestrator->check($request->boolean('fresh'));

        /** @var SystemUpdate|null $latest */
        $latest = SystemUpdate::query()->orderByDesc('id')->first();
        $history = $this->orchestrator->history(10)['data'];

        $errors = [];
        foreach ($history as $row) {
            $error = $row['error'] ?? null;
            if (is_string($error) && trim($error) !== '') {
                $errors[] = [
                    'update_id' => (int) ($row['id'] ?? 0),
                    'status' => (string) ($row['status'] ?? ''),
                    'finished_at' => $row['finished_at'] ?? null,
                    'message' => $error,
                ];
            }
        }

        $payload = [
            'installed' => [
                'version' => $identity['version'],
                'build_number' => $identity['build_number'],
                'channel' => $identity['channel'],
                'commit_sha' => $identity['commit'],
                'build_date' => $identity['build_date'],
            ],
            'configured_channel' => (string) config('updates.channel', 'stable'),
            'pull' => [
                'enabled' => (bool) config('updates.pull_enabled', false),
                'feed_configured' => (string) config('updates.feed_url', '') !== '',
                'max_run_seconds' => (int) config('updates.pull_max_run_seconds', 50),
                'schedule' => 'every 5 minutes (nabilet:update:pull)',
            ] + $this->pullState->describe(),
            'available' => $check['available'] ?? null,
            'check_status' => (string) ($check['check_status'] ?? ''),
            'check_reason' => (string) ($check['reason'] ?? ''),
            'checked_at' => $check['checked_at'] ?? null,
            'executor_ready' => (bool) ($check['executor_ready'] ?? false),
            'executor_message' => (string) ($check['executor_message'] ?? ''),
            'update' => $latest?->toAdminArray(),
            'diagnostics' => $this->orchestrator->diagnostics(),
            'history' => $history,
            'errors' => $errors,
            'health' => [
                'status' => $this->probe->status(),
                'checks' => $this->probe->checks(),
            ],
        ];

        if ($request->boolean('readiness')) {
            $report = $readiness->check();
            $payload['readiness'] = [
                'ok' => (bool) $report['ok'],
                'problems' => $report['problems'],
                'warnings' => $report['warnings'],
                // `details` намеренно не отдаём целиком: там абсолютные пути
                // каталогов. Экрану достаточно проблем и предупреждений.
                'php_version' => (string) ($report['details']['php_version'] ?? ''),
                'free_bytes' => $report['details']['free_bytes'] ?? null,
                'required_bytes' => $report['details']['required_bytes'] ?? null,
            ];
        }

        return response()->json(['data' => $payload]);
    }

    /** Приостановить автоматическую подтяжку обновлений. */
    public function pause(Request $request): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $this->pullState->pause((string) ($data['reason'] ?? ''));

        return response()->json(['data' => $this->pullState->describe()]);
    }

    /** Возобновить автоматическую подтяжку обновлений. */
    public function resume(): JsonResponse
    {
        $this->pullState->resume();

        return response()->json(['data' => $this->pullState->describe()]);
    }

    /**
     * Ручной запуск проверки канала из админки.
     *
     * Команда `nabilet:update:pull` НЕ вызывается отсюда: она выполняется
     * планировщиком, а HTTP-запрос не должен запускать консольные команды —
     * это ровно тот «публичный запуск оболочки», который запрещён требованиями.
     * Экран показывает результат последней проверки ленты и готовность
     * хостинга; решение о постановке обновления в очередь принимает крон.
     */
    public function refresh(Request $request): JsonResponse
    {
        if (! $request->boolean('confirm')) {
            throw new ValidationError(['confirm' => ['Подтвердите обновление данных о доступных сборках.']]);
        }

        return response()->json(['data' => $this->orchestrator->check(true)]);
    }
}
