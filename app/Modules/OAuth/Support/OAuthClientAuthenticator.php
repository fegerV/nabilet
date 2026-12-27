<?php

declare(strict_types=1);

namespace Nabilet\Modules\OAuth\Support;

use Illuminate\Http\Request;
use Nabilet\Core\Support\Sha256Hex;
use Nabilet\Modules\OAuth\Models\OAuthClient;

/**
 * Единая проверка аутентификации OAuth-клиента на /oauth/token и /oauth/revoke:
 * none, client_assertion (private_key_jwt), а также client_secret_post/basic
 * для ранее зарегистрированных клиентов (новым DCR-клиентам секрет не выдаётся).
 */
final class OAuthClientAuthenticator
{
    public static function clientIdFromRequest(Request $request): string
    {
        $clientId = trim((string) $request->input('client_id', ''));
        if ($clientId !== '') {
            return $clientId;
        }
        $header = (string) $request->header('Authorization', '');
        if (str_starts_with($header, 'Basic ')) {
            $decoded = base64_decode(substr($header, 6), true);
            if (is_string($decoded) && str_contains($decoded, ':')) {
                [$user] = explode(':', $decoded, 2);

                return trim((string) $user);
            }
        }

        return '';
    }

    /**
     * @return array{valid: bool, reason?: string}
     */
    public static function verify(Request $request, OAuthClient $client): array
    {
        $method = (string) $client->token_endpoint_auth_method;

        if ($method === 'none') {
            return ['valid' => true];
        }

        if ($method === OAuthClientJwtAuthentication::METHOD) {
            $assertion = trim((string) $request->input('client_assertion', ''));
            if ($assertion === '') {
                return ['valid' => false, 'reason' => 'client_assertion_missing'];
            }

            // RFC 10070: единственная аудитория client_assertion — issuer
            // сервера авторизации (базовый URL установки).
            return OAuthClientJwtAuthentication::verify(
                $client,
                $assertion,
                OAuthIssuer::issuer(),
            );
        }

        $secret = '';
        if ($method === 'client_secret_post') {
            $secret = trim((string) $request->input('client_secret', ''));
        } elseif ($method === 'client_secret_basic') {
            $header = (string) $request->header('Authorization', '');
            if (str_starts_with($header, 'Basic ')) {
                $decoded = base64_decode(substr($header, 6), true);
                if (is_string($decoded) && str_contains($decoded, ':')) {
                    [$user, $pass] = explode(':', $decoded, 2);
                    if (hash_equals((string) $user, (string) $client->client_id)) {
                        $secret = (string) $pass;
                    }
                }
            }
        } else {
            // Неподдерживаемый метод аутентификации — отклоняем.
            return ['valid' => false, 'reason' => 'unsupported_auth_method'];
        }

        if ($secret === '' || $client->client_secret_hash === null) {
            return ['valid' => false, 'reason' => 'invalid_client_secret'];
        }

        return hash_equals((string) $client->client_secret_hash, Sha256Hex::of($secret))
            ? ['valid' => true]
            : ['valid' => false, 'reason' => 'invalid_client_secret'];
    }
}
