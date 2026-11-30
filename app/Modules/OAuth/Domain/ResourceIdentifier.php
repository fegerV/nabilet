<?php

declare(strict_types=1);

namespace Nabilet\Modules\OAuth\Domain;

/**
 * Канонический идентификатор ресурса (RFC 8707 / RFC 9728).
 *
 * Ожидаемый 값 строится из APP_URL — ни одного захардкоженного домена.
 * При сравнении допускаем регистр схемы/хоста и отсутствие завершающего
 * слеша (RFC 3986 §6.2.2), но НЕ нормализуем iss — там сравнение строгое.
 */
final class ResourceIdentifier
{
    public static function canonical(string $uri): ?string
    {
        $parts = parse_url($uri);
        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])
            || ! in_array(strtolower((string) $parts['scheme']), ['http', 'https'], true)
            || isset($parts['fragment'])) {
            return null;
        }

        $scheme = strtolower((string) $parts['scheme']);
        $host = strtolower((string) $parts['host']);
        $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
        $path = (string) ($parts['path'] ?? '');
        if ($path !== '' && $path !== '/') {
            $path = '/' . trim($path, '/');
        } else {
            $path = '';
        }

        return $scheme . '://' . $host . $port . $path;
    }

    public static function matches(string $provided, string $expected): bool
    {
        $a = self::canonical($provided);
        $b = self::canonical($expected);

        return $a !== null && $b !== null && hash_equals($b, $a);
    }
}
