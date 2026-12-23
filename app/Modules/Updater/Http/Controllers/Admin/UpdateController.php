<?php

declare(strict_types=1);

namespace Nabilet\Modules\Updater\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Nabilet\Core\Errors\ValidationError;
use Nabilet\Modules\System\Services\InstalledRelease;
use Nabilet\Modules\Updater\Domain\ReleaseManifest;
use Nabilet\Modules\Updater\Models\SystemUpdate;
use Nabilet\Modules\Updater\Services\ArchiveDownloader;
use Nabilet\Modules\Updater\Services\ManifestVerifier;
use Nabilet\Modules\Updater\Services\UpdateOrchestrator;
use Nabilet\Modules\Updater\Services\UpdateStorage;

/**
 * Управление обновлением системы из админки.
 *
 * Контроллер сознательно тонкий: вся работа живёт в `UpdateOrchestrator` и
 * выполняется тиками крона, а не внутри HTTP-запроса. Здесь только валидация,
 * подтверждающая фраза, создание записи и чтение статуса.
 */
final class UpdateController extends Controller
{
    public function __construct(
        private readonly UpdateOrchestrator $orchestrator,
        private readonly UpdateStorage $storage,
        private readonly ArchiveDownloader $downloader,
        private readonly ManifestVerifier $verifier,
    ) {
    }

    public function check(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->orchestrator->check($request->boolean('fresh'))]);
    }

    /**
     * Ручная загрузка архива: fallback для установок без ленты обновлений.
     * Хэш проверяется здесь же, чтобы битый файл не попал в рабочий каталог.
     */
    public function upload(Request $request): JsonResponse
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'max:65536'],
            'checksum' => ['required_without:manifest', 'nullable', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/i'],
            'manifest' => ['nullable', 'file', 'max:64'],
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

        $manifest = null;
        $manifestRaw = '';
        /** @var \Illuminate\Http\UploadedFile|null $manifestFile */
        $manifestFile = $data['manifest'] ?? null;
        if ($manifestFile !== null) {
            if (strtolower((string) $manifestFile->getClientOriginalExtension()) !== 'json') {
                throw new ValidationError(['manifest' => ['Манифест должен быть JSON-файлом.']]);
            }
            $manifestRaw = (string) file_get_contents((string) $manifestFile->getRealPath());
            $decoded = json_decode($manifestRaw, true);
            if (! is_array($decoded)) {
                throw new ValidationError(['manifest' => ['Манифест не является корректным JSON.']]);
            }
            try {
                $manifest = ReleaseManifest::fromArray($decoded);
            } catch (\InvalidArgumentException $e) {
                throw new ValidationError(['manifest' => [$e->getMessage()]]);
            }
            // Подпись и совместимость проверяются до сохранения файла.
            $this->verifier->verify($manifest);
            if (! app(InstalledRelease::class)->accepts($manifest)) {
                throw new ValidationError(['manifest' => ['Релиз не применим к установленной сборке.']]);
            }
        }

        $checksum = $manifest?->sha256 ?? strtolower((string) ($data['checksum'] ?? ''));
        if ($manifest !== null && isset($data['checksum'])
            && ! hash_equals($checksum, strtolower((string) $data['checksum']))) {
            throw new ValidationError(['checksum' => ['SHA-256 не совпадает с манифестом.']]);
        }

        $this->downloader->verifyHash($real, $checksum);
        if ($manifest !== null) {
            $size = (int) filesize($real);
            if ($size !== $manifest->sizeBytes) {
                throw new ValidationError(['file' => ['Размер архива не совпадает с манифестом.']]);
            }
        }

        $this->storage->ensureDirectories(0);

        $name = $checksum . '.zip';
        $target = $this->storage->uploads() . '/' . $name;
        if (! is_file($target)) {
            $file->move($this->storage->uploads(), $name);
        }
        if (! is_file($target)) {
            throw new ValidationError(['file' => ['Не удалось сохранить загруженный архив.']]);
        }

        if ($manifest !== null) {
            $stored = $this->storage->uploads() . '/' . $checksum . '.manifest.json';
            if (file_put_contents($stored, $manifestRaw) === false) {
                throw new ValidationError(['manifest' => ['Не удалось сохранить манифест.']]);
            }
        }

        return response()->json(['data' => [
            'file' => $name,
            'checksum' => $checksum,
            'size' => (int) filesize($target),
            'version' => $manifest?->version,
            'commit_sha' => $manifest?->commit,
            'signed' => $manifest !== null,
        ]]);
    }

    public function start(Request $request): JsonResponse
    {
        $data = $request->validate([
            'version' => ['required', 'string', 'max:50', 'regex:/^\d+\.\d+\.\d+/'],
            'confirm_phrase' => ['required', 'string', 'max:32'],
            'source' => ['required', 'string', 'in:feed,upload'],
            'file' => ['required_if:source,upload', 'nullable', 'string', 'max:255'],
            'checksum' => ['required_if:source,upload', 'nullable', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/i'],
        ]);

        if (strtoupper(trim((string) $data['confirm_phrase'])) !== 'UPDATE') {
            return $this->envelope('CONFIRMATION_REQUIRED', 'Для обновления введите UPDATE.', 422);
        }

        $update = $this->orchestrator->start([
            'version' => (string) $data['version'],
            'source' => (string) $data['source'],
            'file' => isset($data['file']) ? (string) $data['file'] : null,
            'checksum' => isset($data['checksum']) ? (string) $data['checksum'] : null,
        ], (int) $request->user()?->getAuthIdentifier());

        return response()->json(['data' => [
            'update_id' => (int) $update->id,
            'status' => (string) $update->status,
            'message' => 'Обновление поставлено в очередь планировщика.',
        ]], 202);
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

        return response()->json(['data' => $update->toAdminArray()]);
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
