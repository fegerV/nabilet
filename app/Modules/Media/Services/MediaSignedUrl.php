<?php

declare(strict_types=1);

namespace Nabilet\Modules\Media\Services;

use Nabilet\Core\Support\HmacSignature;

/**
 * Подписанные URL для байтов медиа (AUD-023, pierwszy шаг миграции).
 *
 * Сейчас файлы отдаются статикой по `/storage/...`, и доступ к ним определяет
 * только знание пути. Этот класс даёт capability-адрес с TTL: сервер сам
 * решает, сколько времени ссылка действительна, а подпись не позволяет
 * подменить путь или срок. Старые `/storage/...` адреса остаются рабочими —
 * переход потребителей будет постепенным.
 */
final class MediaSignedUrl
{
    public const ROUTE = '/api/v1/media/file';

    /** @return array{path:string, expires:int, signature:string, url:string} */
    public function make(string $path, int $ttlSeconds = 3600): array
    {
        $path = $this->normalizePath($path);
        $expires = time() + max(1, $ttlSeconds);
        $payload = $path . '|' . $expires;
        // Hex-подпись владельца HMAC: сырой digest() вне QR-формата запрещён
        // архитектурной проверкой HmacSignatureCopyTest.
        $signature = HmacSignature::sign($payload, $this->secret());

        return [
            'path' => $path,
            'expires' => $expires,
            'signature' => $signature,
            'url' => self::ROUTE . '?path=' . rawurlencode($path)
                . '&expires=' . $expires
                . '&signature=' . rawurlencode($signature),
        ];
    }

    public function verify(string $path, int $expires, string $signature): bool
    {
        if ($expires < time()) {
            return false;
        }
        $expected = HmacSignature::sign($this->normalizePath($path) . '|' . $expires, $this->secret());

        return hash_equals($expected, $signature);
    }

    /** Защита от traversal и абсолютных путей: только относительный путь внутри storage. */
    public function normalizePath(string $path): string
    {
        $path = str_replace('\\', '/', trim($path));
        $path = ltrim($path, '/');
        if (str_starts_with($path, 'storage/')) {
            $path = substr($path, strlen('storage/'));
        }
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                continue;
            }
            $parts[] = $part;
        }

        return implode('/', $parts);
    }

    private function secret(): string
    {
        $key = (string) config('nabilet.media.signing_key', '');
        if ($key !== '') {
            return $key;
        }

        return (string) config('app.key', '');
    }
}
