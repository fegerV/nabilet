<?php

declare(strict_types=1);

namespace Nabilet\Modules\OAuth\Support;

/**
 * Все публичные адреса OAuth строятся из APP_URL установки.
 * Ни одного фиксированного домена — архив работает на любом сайте.
 */
final class OAuthIssuer
{
    public static function base(): string
    {
        return rtrim((string) config('app.url', ''), '/');
    }

    public static function issuer(): string
    {
        return self::base();
    }

    public static function resource(): string
    {
        return self::base() . '/mcp';
    }

    public static function authorizationEndpoint(): string
    {
        return self::base() . '/oauth/authorize';
    }

    public static function tokenEndpoint(): string
    {
        return self::base() . '/oauth/token';
    }

    public static function registerEndpoint(): string
    {
        return self::base() . '/oauth/register';
    }

    public static function revokeEndpoint(): string
    {
        return self::base() . '/oauth/revoke';
    }

    public static function protectedResourceMetadata(): string
    {
        return self::base() . '/.well-known/oauth-protected-resource';
    }

    public static function authorizationServerMetadata(): string
    {
        return self::base() . '/.well-known/oauth-authorization-server';
    }

    /** @return array<string, string> */
    public static function all(): array
    {
        return [
            'issuer' => self::issuer(),
            'resource' => self::resource(),
            'authorization_endpoint' => self::authorizationEndpoint(),
            'token_endpoint' => self::tokenEndpoint(),
            'registration_endpoint' => self::registerEndpoint(),
            'revocation_endpoint' => self::revokeEndpoint(),
            'protected_resource_metadata' => self::protectedResourceMetadata(),
            'authorization_server_metadata' => self::authorizationServerMetadata(),
        ];
    }
}
