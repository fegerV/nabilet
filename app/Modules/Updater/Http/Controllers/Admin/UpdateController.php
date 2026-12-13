<?php

declare(strict_types=1);

namespace Nabilet\Modules\Updater\Http\Controllers\Admin;

use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Foundation\Http\MaintenanceModeBypassCookie;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Nabilet\Core\Errors\ConflictError;
use Nabilet\Core\Errors\ValidationError;
use Nabilet\Modules\Updater\Domain\ReleaseManifest;
use Nabilet\Modules\Updater\Models\SystemUpdate;
use Nabilet\Modules\Updater\Services\ManifestVerifier;
use Nabilet\Modules\Updater\Services\ReleasePackageInspector;
use Nabilet\Modules\Updater\Services\UpdateOrchestrator;
use Nabilet\Modules\Updater\Services\UpdateStorage;

/**
 * Управление обновлением системы из админки.
 *
 * Контроллер сознательно тонкий: вся работа живёт в `UpdateOrchestrator` и
 * выполняется шагами вне долгого HTTP-запроса. Здесь только проверка пакета,
 * создание записи и чтение статуса.
 *
 * Ручной ввод версии, SHA-256 и фразы подтверждения убран: администратор
 * выбирает ОДИН ZIP, версия и совместимость берутся из подписанного
 * `manifest.json` внутри пакета. Осознанное подтверждение — диалог в UI;
 * на сервере остаются авторизация, CSRF и аудит.
 */
final class UpdateController extends Controller
{
    public function __construct(
        private readonly UpdateOrchestrator $orchestrator,
        private readonly UpdateStorage $storage,
        private readonly ReleasePackageInspector $inspector,
        private readonly ManifestVerifier $verifier,
    ) {
    }

    public function check(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->orchestrator->check($request->boolean('fresh'))]);
    }

    /**
     * Загрузка самодостаточного ZIP-пакета.
     *
     * Сервер сам открывает архив, читает и проверяет манифест, сверяет хэши
     * всех файлов, подпись, платформу и совместимость. Ничего из этих данных
     * клиент не сообщает и не может подменить.
     */
    public function upload(Request $request): JsonResponse
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'max:65536'],
        ]);

        /** @var \Illuminate\Http\UploadedFile $file */
        $file = $data['file'];
        if (strtolower((string) $file->getClientOriginalExtension()) !== 'zip') {
            throw new ValidationError(['file' => ['Нужен ZIP-архив обновления.']]);
        }
        $real = $file->getRealPath();
        if ($real === false) {
            throw new ValidationError(['file' => ['Не удалось прочитать загруженный файл.']]);
        }

        $package = $this->inspector->inspect($real, true);
        if ($package['type'] !== 'update' || ! $package['manifest'] instanceof ReleaseManifest) {
            throw new ValidationError(['file' => [$package['reason'] ?? 'Архив не является пакетом обновления Nabilet.']]);
        }

        $manifest = $package['manifest'];
        $this->verifier->verify($manifest);
        if (! $manifest->appliesTo((string) config('nabilet.version', '0.0.0'))) {
            throw new ValidationError(['file' => ['Релиз не применим к установленной версии.']]);
        }
        if ((int) $package['size'] > (int) config('updates.max_bytes', 64 * 1024 * 1024)) {
            throw new ValidationError(['file' => ['Архив обновления слишком большой.']]);
        }

        $checksum = (string) $package['sha256'];
        $this->storage->ensureDirectories(0);

        $name = $checksum . '.zip';
        $target = $this->storage->uploads() . '/' . $name;
        if (! is_file($target)) {
            $file->move($this->storage->uploads(), $name);
        }
        if (! is_file($target) || (int) filesize($target) !== (int) $package['size']) {
            @unlink($target);

            throw new ValidationError(['file' => ['Не удалось сохранить загруженный архив без изменений.']]);
        }

        $stored = $this->storage->uploads() . '/' . $checksum . '.manifest.json';
        if (file_put_contents($stored, (string) $package['manifest_raw'], LOCK_EX) === false) {
            throw new ValidationError(['file' => ['Не удалось сохранить манифест пакета.']]);
        }
        $this->storage->writeUploadMeta($checksum, [
            'sha256' => $checksum,
            'size' => (int) $package['size'],
            'unpacked' => (int) $package['unpacked'],
            'entries' => (int) $package['entries'],
            'version' => $manifest->version,
            'commit_sha' => $manifest->commit,
            'files_verified' => (bool) $package['files_verified'],
            'uploaded_at' => now()->toIso8601String(),
        ]);

        return response()->json(['data' => [
            'file' => $name,
            'checksum' => $checksum,
            'size' => (int) $package['size'],
            'version' => $manifest->version,
            'released_at' => $manifest->releasedAt,
            'channel' => $manifest->channel,
            'changes' => $manifest->changes,
            'from_versions' => $manifest->fromVersions,
            'commit_sha' => $manifest->commit,
            'signed' => $manifest->signature !== '',
            'files_verified' => (bool) $package['files_verified'],
            'package_type' => 'update',
        ]]);
    }

    public function start(Request $request): JsonResponse
    {
        $data = $request->validate([
            'source' => ['required', 'string', 'in:feed,upload'],
            'version' => ['required_if:source,feed', 'nullable', 'string', 'max:50', 'regex:/^\d+\.\d+\.\d+/'],
            'file' => ['required_if:source,upload', 'nullable', 'string', 'max:255'],
        ]);

        $update = $this->orchestrator->start([
            'version' => isset($data['version']) ? (string) $data['version'] : null,
            'source' => (string) $data['source'],
            'file' => isset($data['file']) ? (string) $data['file'] : null,
        ], (int) $request->user()?->getAuthIdentifier());

        $response = response()->json(['data' => [
            'update_id' => (int) $update->id,
            'status' => (string) $update->status,
            'target_version' => (string) $update->to_version,
            'message' => 'Обновление поставлено в очередь планировщика.',
        ]], 202);

        // Браузер администратора получает maintenance-доступ, иначе через
        // несколько секунд страница статуса исчезнет за 503 и прогресс
        // будет невозможно увидеть до самого конца обновления.
        $secret = $this->storage->readMaintenanceSecret((int) $update->id);
        if ($secret !== null) {
            $cookie = MaintenanceModeBypassCookie::create($secret);
            $response->headers->setCookie($cookie);
        }

        return $response;
    }

    public function status(): JsonResponse
    {
        /** @var SystemUpdate|null $update */
        $update = SystemUpdate::query()->orderByDesc('id')->first();

        if ($update === null) {
            return response()->json(['data' => [
                'status' => 'idle',
                'status_label' => 'Обновления не выполнялись',
                'can_rollback' => false,
            ]]);
        }

        $data = $update->toAdminArray();
        $data['maintenance'] = app(MaintenanceMode::class)->active();
        $data['steps'] = $this->orchestrator->stepProgress($update);
        $data['timings'] = $this->orchestrator->stageTimings($update);
        // Фактический commit установленного кода: без него «обновлено» нельзя
        // сверить с релизом, который собирали в CI.
        $data['installed_commit'] = app(\Nabilet\Modules\System\Services\InstalledRelease::class)->identity()['commit'];

        return response()->json(['data' => $data]);
    }

    /**
     * Ограниченный web-driven runner: один короткий шаг за запрос.
     *
     * Не заменяет cron и не выполняет скачивание/распаковку в HTTP — только
     * установку уже подготовленных файлов, миграции и проверку. Повторные
     * вызовы защищены блокировкой оркестратора и минимальным интервалом.
     */
    public function advance(): JsonResponse
    {
        if (! (bool) config('updates.web_runner_enabled', true)) {
            throw new ConflictError('Web-runner обновления отключён.', 'UPDATE_RUNNER_DISABLED');
        }
        // Шаг выполняется в HTTP-запросе, но не должен зависеть от его жизни:
        // закрытый браузер не отменяет подмену файлов, а таймаут PHP не должен
        // убивать миграцию на середине DDL.
        @ignore_user_abort(true);
        @set_time_limit(max(30, (int) config('updates.web_runner_time_limit', 55)));

        $interval = max(1, (int) config('updates.web_runner_min_interval', 2));
        $key = 'updates:web-runner:' . (int) (SystemUpdate::query()->max('id'));
        if (! Cache::add($key, 1, $interval)) {
            return $this->status();
        }

        $result = $this->orchestrator->advance();
        $response = $this->status();
        $payload = $response->getData(true);
        $payload['runner'] = $result;

        return response()->json($payload);
    }

    public function cancel(): JsonResponse
    {
        /** @var SystemUpdate|null $update */
        $update = SystemUpdate::query()->orderByDesc('id')->first();
        if ($update === null) {
            return $this->envelope('UPDATE_NOT_FOUND', 'Активного обновления нет.', 404);
        }

        $this->orchestrator->cancel((int) $update->id);

        return response()->json(['data' => ['success' => true]]);
    }

    public function rollback(Request $request): JsonResponse
    {
        $data = $request->validate([
            'confirm_phrase' => ['required', 'string', 'max:32'],
        ]);
        if (strtoupper(trim((string) $data['confirm_phrase'])) !== 'ROLLBACK') {
            return $this->envelope('CONFIRMATION_REQUIRED', 'Для отката введите ROLLBACK.', 422);
        }

        /** @var SystemUpdate|null $update */
        $update = SystemUpdate::query()->orderByDesc('id')->first();
        if ($update === null) {
            return $this->envelope('UPDATE_NOT_FOUND', 'Обновлений не было.', 404);
        }

        $result = $this->orchestrator->requestRollback((int) $update->id);

        return response()->json(['data' => [
            'update_id' => (int) $result->id,
            'status' => (string) $result->status,
        ]], 202);
    }

    public function history(): JsonResponse
    {
        return response()->json($this->orchestrator->history());
    }

    private function envelope(string $code, string $message, int $status): JsonResponse
    {
        return response()->json([
            'error' => [
                'code' => $code,
                'message' => $message,
                'details' => [],
            ],
        ], $status);
    }
}
