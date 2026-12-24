<?php

declare(strict_types=1);

namespace Nabilet\Modules\Updater\Services;

/**
 * Состояние автоматической подтяжки обновлений (HTTPS Pull Deploy).
 *
 * Приостановка — это файл-маркер в `storage/app/updates`, а не строка в БД:
 * состояние должно переживать замену файлов и быть доступным CLI-команде до
 * любого обращения к БД (крон может стартовать при недоступной базе).
 */
final class PullState
{
    public function __construct(private readonly UpdateStorage $storage)
    {
    }

    public function pauseFile(): string
    {
        return $this->storage->root() . '/pull-paused';
    }

    public function paused(): bool
    {
        return is_file($this->pauseFile());
    }

    /** @return array{paused: bool, reason: string, paused_at: string} */
    public function describe(): array
    {
        if (! $this->paused()) {
            return ['paused' => false, 'reason' => '', 'paused_at' => ''];
        }

        $raw = (string) @file_get_contents($this->pauseFile());
        $decoded = json_decode($raw, true);

        return [
            'paused' => true,
            'reason' => is_array($decoded) ? (string) ($decoded['reason'] ?? '') : '',
            'paused_at' => is_array($decoded) ? (string) ($decoded['paused_at'] ?? '') : '',
        ];
    }

    public function pause(string $reason = ''): void
    {
        $dir = dirname($this->pauseFile());
        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new \RuntimeException('Не удалось создать каталог состояния обновлений.');
        }
        $tmp = $this->pauseFile() . '.tmp';
        file_put_contents($tmp, json_encode([
            'reason' => mb_substr($reason, 0, 500),
            'paused_at' => now()->toIso8601String(),
        ], JSON_UNESCAPED_UNICODE));
        rename($tmp, $this->pauseFile());
    }

    public function resume(): void
    {
        if (is_file($this->pauseFile())) {
            @unlink($this->pauseFile());
        }
    }
}
