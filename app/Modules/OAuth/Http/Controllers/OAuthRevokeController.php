<?php

declare(strict_types=1);

namespace Nabilet\Modules\OAuth\Http\Controllers;

use Nabilet\Core\Support\Sha256Hex;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Nabilet\Modules\OAuth\Support\OAuthAuditService;
use Nabilet\Modules\OAuth\Support\OAuthTokenService;

/** POST /oauth/revoke — RFC 7009: отзыв access/refresh токена. */
final class OAuthRevokeController extends Controller
{
    public function revoke(Request $request): JsonResponse
    {
        $token = trim((string) $request->input('token', ''));
        if ($token === '') {
            return response()->json([
                'error' => 'invalid_request',
                'error_description' => 'token is required.',
            ], 400)->withHeaders(['Cache-Control' => 'no-store']);
        }

        $clientId = trim((string) $request->input('client_id', ''));
        $revoked = OAuthTokenService::revoke($token);
        OAuthAuditService::record('token.revoked', null, $clientId === '' ? null : Sha256Hex::of($clientId), [
            'grant_type' => 'revocation', 'result' => $revoked ? 'ok' : 'noop',
        ], $request);

        // RFC 7009: всегда 200, даже для неизвестного токена.
        return response()->json([], 200)->withHeaders(['Cache-Control' => 'no-store']);
    }
}
