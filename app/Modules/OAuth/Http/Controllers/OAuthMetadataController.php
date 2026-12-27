<?php

declare(strict_types=1);

namespace Nabilet\Modules\OAuth\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Nabilet\Modules\OAuth\Domain\OAuthScope;
use Nabilet\Modules\OAuth\Support\OAuthClientJwtAuthentication;
use Nabilet\Modules\OAuth\Support\OAuthIssuer;
use Nabilet\Modules\OAuth\Support\OAuthSettings;

/**
 * RFC 9728 Protected Resource Metadata и RFC 8414 Authorization Server Metadata.
 * Все URL строятся из APP_URL — без привязки к конкретному домену.
 */
final class OAuthMetadataController extends Controller
{
    public function protectedResource(): JsonResponse
    {
        return response()->json([
            'resource' => OAuthIssuer::resource(),
            'authorization_servers' => [OAuthIssuer::issuer()],
            'scopes_supported' => OAuthScope::all(),
            'bearer_methods_supported' => ['header'],
            'resource_documentation' => rtrim((string) config('app.url', ''), '/') . '/docs/MCP-INTEGRATION.md',
            'resource_policy_uri' => rtrim((string) config('app.url', ''), '/') . '/docs/MCP-INTEGRATION.md',
        ])->withHeaders(['Cache-Control' => 'public, max-age=3600']);
    }

    public function authorizationServer(): JsonResponse
    {
        // Реклама механизмов регистрации включается только когда они реально
        // работают на этой установке. Если CIMD сломан — убираем advertise и
        // клиенты идут через DCR, не получая «Неизвестный OAuth-клиент».
        $metadata = [
            'issuer' => OAuthIssuer::issuer(),
            'authorization_endpoint' => OAuthIssuer::authorizationEndpoint(),
            'token_endpoint' => OAuthIssuer::tokenEndpoint(),
            'revocation_endpoint' => OAuthIssuer::revokeEndpoint(),
            'authorization_response_iss_parameter_supported' => true,
            'code_challenge_methods_supported' => ['S256'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'response_types_supported' => ['code'],
            'token_endpoint_auth_methods_supported' => ['none', OAuthClientJwtAuthentication::METHOD],
            'token_endpoint_auth_signing_alg_values_supported' => ['RS256'],
            'scopes_supported' => OAuthScope::all(),
            'revocation_endpoint_auth_methods_supported' => ['none', OAuthClientJwtAuthentication::METHOD],
            'revocation_endpoint_auth_signing_alg_values_supported' => ['RS256'],
        ];
        if (OAuthSettings::enabled(OAuthSettings::CIMD)) {
            $metadata['client_id_metadata_document_supported'] = true;
        }
        if (OAuthSettings::enabled(OAuthSettings::DCR)) {
            $metadata['registration_endpoint'] = OAuthIssuer::registerEndpoint();
        }

        return response()->json($metadata)->withHeaders(['Cache-Control' => 'public, max-age=60']);
    }
}
