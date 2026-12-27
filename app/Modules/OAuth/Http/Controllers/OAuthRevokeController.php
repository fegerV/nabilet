<?php

declare(strict_types=1);

namespace Nabilet\Modules\OAuth\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Nabilet\Modules\OAuth\Support\OAuthAuditService;
use Nabilet\Modules\OAuth\Support\OAuthClientAuthenticator;
use Nabilet\Modules\OAuth\Support\OAuthClientResolver;
use Nabilet\Modules\OAuth\Support\OAuthTokenService;

/**
 * POST /oauth/revoke — RFC 7009: отзыв access/refresh токена.
 *
 * Клиент обязан подтвердить свою подлинность (client_secret/private_key_jwt)
 * или, для публичного клиента, передать client_id. Отзывается только токен,
 * выданный этому клиенту; чужой или неизвестный токен даёт 200 no-op.
 */
final class OAuthRevokeController extends Controller
{
    public function revoke(Request $request): JsonResponse
    {
        $token = trim((string) $request->input('token', ''));
        if ($token === '') {
            return $this->error('invalid_request', 'token is required.');
        }

        $clientId = OAuthClientAuthenticator::clientIdFromRequest($request);
        $client = $clientId === '' ? null : OAuthClientResolver::resolve($clientId);
        if ($client === null) {
            OAuthAuditService::record('token.revoked', null, $clientId === '' ? null : OAuthClientResolver::hash($clientId), [
                'grant_type' => 'revocation',
                'result' => 'invalid_client',
                'error' => 'unknown_client',
                'http_status' => 401,
            ], $request);

            return $this->error('invalid_client', 'Client authentication failed.', 401);
        }

        $auth = OAuthClientAuthenticator::verify($request, $client);
        if (! $auth['valid']) {
            OAuthAuditService::record('token.revoked', null, (string) $client->client_id_hash, [
                'grant_type' => 'revocation',
                'result' => 'invalid_client',
                'error' => $auth['reason'] ?? 'unknown',
                'http_status' => 401,
            ], $request);

            return $this->error('invalid_client', 'Client authentication failed.', 401);
        }

        $revoked = OAuthTokenService::revoke($token, (string) $client->client_id_hash);
        OAuthAuditService::record('token.revoked', null, (string) $client->client_id_hash, [
            'grant_type' => 'revocation',
            'result' => $revoked ? 'ok' : 'noop',
        ], $request);

        // RFC 7009: всегда 200, даже для неизвестного или чужого токена.
        return response()->json([], 200)->withHeaders(['Cache-Control' => 'no-store']);
    }

    private function error(string $error, string $description, int $status = 400): JsonResponse
    {
        return response()->json([
            'error' => $error,
            'error_description' => $description,
        ], $status)->withHeaders(['Cache-Control' => 'no-store']);
    }
}
