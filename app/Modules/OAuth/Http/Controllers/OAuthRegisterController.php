<?php

declare(strict_types=1);

namespace Nabilet\Modules\OAuth\Http\Controllers;

use Nabilet\Core\Support\Sha256Hex;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Nabilet\Modules\Core\Support\PublicId;
use Nabilet\Modules\OAuth\Domain\RedirectUri;
use Nabilet\Modules\OAuth\Models\OAuthClient;
use Nabilet\Modules\OAuth\Support\OAuthAuditService;
use Nabilet\Modules\OAuth\Support\OAuthClientResolver;

/**
 * POST /oauth/register — Dynamic Client Registration (RFC 7591).
 *
 * DCR в MCP 2026-07-28 объявлен deprecated, но оставлен для обратной
 * совместимости; приоритет у CIMD. Выданный client_id привязан к ЭТОМУ
 * authorization server (issuer) и не работает на другой установке.
 */
final class OAuthRegisterController extends Controller
{
    public function register(Request $request): JsonResponse
    {
        if (! (bool) config('oauth.enabled', true)) {
            return response()->json(['error' => 'invalid_request', 'error_description' => 'OAuth disabled.'], 400);
        }
        if (! \Nabilet\Modules\OAuth\Support\OAuthSettings::enabled(\Nabilet\Modules\OAuth\Support\OAuthSettings::DCR)) {
            return $this->error('invalid_request', 'Dynamic client registration is disabled on this server.');
        }

        $redirectUris = $request->input('redirect_uris');
        if (! is_array($redirectUris) || $redirectUris === []
            || count($redirectUris) > (int) config('oauth.max_redirect_uris', 5)) {
            return $this->error('invalid_client_metadata', 'redirect_uris must be a non-empty array (max 5).');
        }
        foreach ($redirectUris as $uri) {
            if (! is_string($uri) || ! RedirectUri::wellFormed($uri)) {
                return $this->error('invalid_redirect_uri', 'Redirect URI must be HTTPS (or loopback HTTP) and have no fragment.');
            }
        }

        $authMethod = (string) $request->input('token_endpoint_auth_method', 'none');
        if (! in_array($authMethod, ['none', 'client_secret_post', 'client_secret_basic'], true)) {
            return $this->error('invalid_client_metadata', 'Unsupported token_endpoint_auth_method.');
        }

        $grantTypes = $request->input('grant_types', ['authorization_code', 'refresh_token']);
        if (! is_array($grantTypes) || ! in_array('authorization_code', $grantTypes, true)) {
            return $this->error('invalid_client_metadata', 'grant_types must include authorization_code.');
        }

        $clientId = 'nbc_' . bin2hex(random_bytes(24));
        $secret = $authMethod === 'none' ? null : 'nbs_' . bin2hex(random_bytes(32));

        $client = OAuthClient::query()->create([
            'public_id' => PublicId::generate(),
            'client_id' => $clientId,
            'client_id_hash' => OAuthClientResolver::hash($clientId),
            'client_secret_hash' => $secret === null ? null : Sha256Hex::of($secret),
            'name' => mb_substr((string) ($request->input('client_name') ?: 'MCP client'), 0, 255),
            'type' => 'dynamic',
            'redirect_uris' => array_values(array_map('strval', $redirectUris)),
            'grant_types' => array_values(array_map('strval', $grantTypes)),
            'response_types' => (array) ($request->input('response_types', ['code'])),
            'token_endpoint_auth_method' => $authMethod,
            'metadata' => [
                'application_type' => (string) $request->input('application_type', 'web'),
                'issuer_bound' => (string) \Nabilet\Modules\OAuth\Support\OAuthIssuer::issuer(),
            ],
        ]);

        OAuthAuditService::record('client.registered', null, (string) $client->client_id_hash, [
            'grant_type' => 'dynamic_registration', 'result' => 'ok',
        ], $request);

        $payload = [
            'client_id' => $clientId,
            'client_id_issued_at' => $client->created_at->getTimestamp(),
            'client_name' => (string) $client->name,
            'redirect_uris' => $client->redirect_uris,
            'grant_types' => $client->grant_types,
            'response_types' => $client->response_types,
            'token_endpoint_auth_method' => $authMethod,
            'application_type' => (string) $request->input('application_type', 'web'),
        ];
        if ($secret !== null) {
            // Открытый секрет показывается ОДИН раз, в БД только хэш.
            $payload['client_secret'] = $secret;
        }

        return response()->json($payload, 201)->withHeaders(['Cache-Control' => 'no-store']);
    }

    private function error(string $error, string $description): JsonResponse
    {
        return response()->json([
            'error' => $error,
            'error_description' => $description,
        ], 400)->withHeaders(['Cache-Control' => 'no-store']);
    }
}
