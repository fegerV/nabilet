<?php

declare(strict_types=1);

namespace Nabilet\Modules\Backups\Services;

use Nabilet\Core\Support\Sha256Hex;

/**
 * Одноразовый доступ к аварийному интерфейсу восстановления.
 *
 * Проблема. `public_html/emergency-restore.php` работает без Laravel и потому
 * не может опираться на сессию/токен админки. Если бы он открывался по одному
 * лишь файлу-маркеру, любой, кто узнал URL, мог бы затереть медиа. Требование
 * §8 ТЗ — «защищённая авторизация через одноразовый ключ с TTL и
 * автодеактивацией». Здесь — генерация/проверка такого ключа.
 *
 * Как хранится. Плейнтекст ключа НЕ пишется на диск: в
 * `storage/framework/backups/emergency.key.json` лежит только его SHA-256
 * (через {@see Sha256Hex}) и метка `expires_at`. Ключ отдаётся администратору
 * ровно один раз — в ответе на включение режима. Так утечка файла не даёт
 * доступа, а сам ключ не оседает в логах.
 *
 * Формат файла намеренно прост (`hash`, `expires_at`, `created_at`), потому
 * что его читает автономный PHP-скрипт без Laravel. Совместимость формата
 * зафиксирована в `public_html/emergency-restore.php`.
 */
final class EmergencyAccess
{
    private const MARKER = 'framework/backups/emergency.enable';

    private const KEYFILE = 'framework/backups/emergency.key.json';

    public function markerPath(): string
    {
        return storage_path(self::MARKER);
    }

    public function keyPath(): string
    {
        return storage_path(self::KEYFILE);
    }

    /**
     * Включить режим и выпустить новый одноразовый ключ.
     *
     * Повторное включение всегда выпускает НОВЫЙ ключ: старый перестаёт
     * действовать. Возвращает `key` для показа админу (единственный раз) и
     * `expires_at` (unix timestamp).
     *
     * @return array{key: string, expires_at: int}
     */
    public function enable(?int $ttlSeconds = null): array
    {
        $ttl = $ttlSeconds ?? (int) config('nabilet.backup.emergency_ttl', 3600);
        $ttl = max(60, $ttl);

        $key = $this->generateKey();
        $now = time();
        $expiresAt = $now + $ttl;

        $this->ensureDir();

        $payload = [
            'hash' => Sha256Hex::of($key),
            'expires_at' => $expiresAt,
            'created_at' => $now,
        ];

        if (file_put_contents($this->keyPath(), json_encode($payload, JSON_THROW_ON_ERROR), LOCK_EX) === false) {
            throw new \RuntimeException('Не удалось записать ключ аварийного режима.');
        }

        if (file_put_contents($this->markerPath(), (string) $now, LOCK_EX) === false) {
            @unlink($this->keyPath());

            throw new \RuntimeException('Не удалось включить аварийный режим.');
        }

        return ['key' => $key, 'expires_at' => $expiresAt];
    }

    /** Выключить режим и уничтожить ключ. */
    public function disable(): void
    {
        @unlink($this->markerPath());
        @unlink($this->keyPath());
    }

    /** Режим включён, ключ существует и ещё не истёк. */
    public function enabled(): bool
    {
        return $this->expiresAt() !== null;
    }

    /**
     * Срок действия действующего ключа или null, если режим выключен/истёк.
     * Истёкший режим при этом выключается (автодеактивация по TTL).
     */
    public function expiresAt(): ?int
    {
        if (! is_file($this->markerPath()) || ! is_file($this->keyPath())) {
            return null;
        }

        $data = json_decode((string) file_get_contents($this->keyPath()), true);
        if (! is_array($data) || ! isset($data['hash'], $data['expires_at'])) {
            $this->disable();

            return null;
        }

        $expiresAt = (int) $data['expires_at'];
        if ($expiresAt <= time()) {
            $this->disable();

            return null;
        }

        return $expiresAt;
    }

    /** Проверить ключ: совпадает с сохранённым отпечатком и не истёк. */
    public function verify(string $key): bool
    {
        $expiresAt = $this->expiresAt();
        if ($expiresAt === null || $key === '') {
            return false;
        }

        $data = json_decode((string) file_get_contents($this->keyPath()), true);
        $hash = is_array($data) && isset($data['hash']) ? (string) $data['hash'] : '';

        return $hash !== '' && hash_equals($hash, Sha256Hex::of($key));
    }

    private function ensureDir(): void
    {
        $dir = dirname($this->markerPath());
        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new \RuntimeException('Не удалось создать каталог аварийного режима.');
        }
    }

    private function generateKey(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
    }
}
