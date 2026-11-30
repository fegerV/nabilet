<?php

declare(strict_types=1);

namespace Nabilet\Modules\OAuth\Domain;

use Nabilet\Core\Support\Sha256Hex;

/** PKCE S256 (RFC 7636) — чистый класс без зависимостей от фреймворка. */
final class Pkce
{
    public const METHOD = 'S256';

    public static function challenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(Sha256Hex::binary($verifier)), '+/', '-_'), '=');
    }

    public static function verifierIsValid(string $verifier): bool
    {
        return preg_match('/^[A-Za-z0-9\-._~]{43,128}$/', $verifier) === 1;
    }

    public static function challengeIsValid(string $challenge): bool
    {
        return preg_match('/^[A-Za-z0-9\-_]{43}$/', $challenge) === 1;
    }

    public static function verify(string $verifier, string $challenge): bool
    {
        if (! self::verifierIsValid($verifier) || ! self::challengeIsValid($challenge)) {
            return false;
        }

        return hash_equals($challenge, self::challenge($verifier));
    }
}
