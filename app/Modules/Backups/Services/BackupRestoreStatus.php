<?php

declare(strict_types=1);

namespace Nabilet\Modules\Backups\Services;

/**
 * Долговечный статус последнего восстановления.
 *
 * Пишется заданием `RestoreBackupJob` в `storage/framework/backups/restore-status.json`
 * (вне заменяемых каталогов) атомарно: tmp + rename. Читается админским
 * контроллером для отображения результата после завершения очереди.
 */
final class BackupRestoreStatus
{
    private const FILE = 'framework/backups/restore-status.json';

    public function read(): ?array
    {
        $path = storage_path(self::FILE);
        if (! is_file($path)) {
            return null;
        }

        $data = json_decode((string) file_get_contents($path), true);

        return is_array($data) ? $data : null;
    }

    public function begin(string $file, string $target): void
    {
        $this->write([
            'state' => 'running',
            'file' => $file,
            'target' => $target,
            'started_at' => now()->toIso8601String(),
            'finished_at' => null,
            'result' => null,
            'error' => null,
        ]);
    }

    /** @param array<string, mixed> $result */
    public function finish(bool $ok, array $result): void
    {
        $current = $this->read() ?? [];
        $this->write([
            'state' => $ok ? 'done' : 'failed',
            'file' => (string) ($current['file'] ?? ''),
            'target' => (string) ($current['target'] ?? ''),
            'started_at' => (string) ($current['started_at'] ?? now()->toIso8601String()),
            'finished_at' => now()->toIso8601String(),
            'result' => $ok ? $result : null,
            'error' => $ok ? null : (string) ($result['error'] ?? 'Неизвестная ошибка'),
        ]);
    }

    /** @param array<string, mixed> $state */
    private function write(array $state): void
    {
        $path = storage_path(self::FILE);
        $dir = dirname($path);
        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            return;
        }

        $tmp = $path . '.tmp';
        file_put_contents($tmp, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
        rename($tmp, $path);
    }
}
