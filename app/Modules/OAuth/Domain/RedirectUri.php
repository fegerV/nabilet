<?php

declare(strict_types=1);

namespace Nabilet\Modules\OAuth\Domain;

/**
 * Проверка redirect_uri OAuth 2.1: точное совпадение, без подстановок.
 *
 * Исключение — loopback-клиенты (-desktop CLI): RFC 8252 разрешает
 * http://localhost и http://127.0.0.1/[::1] с динамическим портом.
 * Для них разрешаем только loopback-хост и только path '/callback'-подобный
 * префикс, заданный клиентом при регистрации (точное совпадение всё равно
 * проверяется вызывающей стороной).
 */
final class RedirectUri
{
    public static function wellFormed(string $uri): bool
    {
        $parts = parse_url($uri);
        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])
            || isset($parts['fragment'])) {
            return false;
        }

        $scheme = strtolower((string) $parts['scheme']);
        $host = strtolower((string) $parts['host']);
        if ($scheme === 'https') {
            return true;
        }

        return $scheme === 'http' && self::isLoopback($host);
    }

    public static function isLoopback(string $host): bool
    {
        return in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]'], true);
    }

    /** @param list<string> $registered */
    public static function isRegistered(string $uri, array $registered): bool
    {
        foreach ($registered as $allowed) {
            if (hash_equals((string) $allowed, $uri)) {
                return true;
            }
        }

        return false;
    }
}
