<?php

declare(strict_types=1);

namespace Nabilet\Modules\OAuth\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Nabilet\Modules\Core\Users\Models\User;
use Nabilet\Modules\Core\Users\Support\StaffRole;
use Nabilet\Modules\OAuth\Domain\OAuthScope;
use Nabilet\Modules\OAuth\Domain\ResourceIdentifier;
use Nabilet\Modules\OAuth\Models\OAuthAccessToken;
use Nabilet\Modules\OAuth\Support\OAuthAuditService;
use Nabilet\Modules\OAuth\Support\OAuthAuthorizationService;
use Nabilet\Modules\OAuth\Support\OAuthClientResolver;
use Nabilet\Modules\OAuth\Support\OAuthIssuer;
use Nabilet\Modules\OAuth\Support\OAuthScopeService;
use Nabilet\Modules\OAuth\Support\OAuthTokenService;

/** POST /oauth/token — authorization_code + PKCE S256 и refresh_token rotation. */
final class OAuthTokenController extends Controller
{
    public function issue(Request $request): JsonResponse
    {
        if (! (bool) config('oauth.enabled', true)) {
            return $this->error('invalid_request', 'OAuth disabled.');
        }

        $grant = (string) $request->input('grant_type', '');
        if (! in_array($grant, ['authorization_code', 'refresh_token'], true)) {
            return $this->error('unsupported_grant_type', 'Only authorization_code and refresh_token are supported.');
        }

        $clientId = trim((string) $request->input('client_id', ''));
        $client = OAuthClientResolver::resolve($clientId);
        if ($client === null) {
            return $this->error('invalid_client', 'Unknown client.');
        }

        $resource = trim((string) $request->input('resource', ''));
        if (! ResourceIdentifier::matches($resource, OAuthIssuer::resource())) {
            return $this->error('invalid_request', 'The resource parameter must identify this MCP server.');
        }
        $audience = (string) OAuthIssuer::resource();

        if ($grant === 'authorization_code') {
            return $this->exchangeCode($request, $client, $audience);
        }

        return $this->refresh($request, $client, $audience);
    }

    private function exchangeCode(Request $request, \Nabilet\Modules\OAuth\Models\OAuthClient $client, string $audience): JsonResponse
    {
        $code = trim((string) $request->input('code', ''));
        $verifier = trim((string) $request->input('code_verifier', ''));
        $redirectUri = trim((string) $request->input('redirect_uri', ''));
        if ($code === '' || $verifier === '' || $redirectUri === '') {
            return $this->error('invalid_request', 'code, code_verifier and redirect_uri are required.');
        }

        $row = OAuthAuthorizationService::consumeCode(
            $code,
            $client,
            $redirectUri,
            $verifier,
            $audience,
        );
        if ($row === null) {
            OAuthAuditService::record('token.exchange_failed', null, (string) $client->client_id_hash, [
                'grant_type' => 'authorization_code', 'error' => 'invalid_grant',
            ], $request);

            return $this->error('invalid_grant', 'Invalid, expired or replayed authorization code.');
        }

        /** @var User|null $user */
        $user = User::query()->find((int) $row->user_id);
        if ($user === null || ! StaffRole::isStaff($user)) {
            return $this->error('invalid_grant', 'Token owner is no longer an administrator.');
        }

        $scopes = OAuthScopeService::allowedFor($user, (array) $row->scopes);
        if ($scopes === []) {
            return $this->error('invalid_scope', 'No permitted scopes requested.');
        }

        $issued = OAuthTokenService::issue(
            (string) $client->client_id_hash,
            (int) $user->id,
            $scopes,
            $audience,
        );

        $client->forceFill(['last_used_at' => now()])->save();
        OAuthAuditService::record('token.issued', (int) $user->id, (string) $client->client_id_hash, [
            'grant_type' => 'authorization_code', 'scopes' => implode(' ', $scopes), 'resource' => $audience,
        ], $request);

        return $this->noStore($issued);
    }

    private function refresh(Request $request, \Nabilet\Modules\OAuth\Models\OAuthClient $client, string $audience): JsonResponse
    {
        $refresh = trim((string) $request->input('refresh_token', ''));
        if ($refresh === '') {
            return $this->error('invalid_request', 'refresh_token is required.');
        }

        /** @var OAuthAccessToken|null $old */
        $old = OAuthAccessToken::query()
            ->where('refresh_token_hash', OAuthTokenService::hash($refresh))
            ->where('client_id_hash', (string) $client->client_id_hash)
            ->whereNull('revoked_at')
            ->first();
        if ($old === null || (string) $old->audience !== $audience
            || $old->refresh_expires_at === null || $old->refresh_expires_at->lt(now())) {
            return $this->error('invalid_grant', 'Invalid or expired refresh token.');
        }

        /** @var User|null $user */
        $user = User::query()->find((int) $old->user_id);
        if ($user === null || ! StaffRole::isStaff($user)) {
            return $this->error('invalid_grant', 'Token owner is no longer an administrator.');
        }

        // Дополнительный потолок: у человека могли отозвать м. system:read.
        $scopes = OAuthScopeService::allowedFor($user, (array) $old->scopes);
        if (! OAuthScopeService::hasRefresh($scopes)) {
            $scopes[] = OAuthScope::OFFLINE_ACCESS;
        }

        $issued = OAuthTokenService::rotate($refresh, $scopes);
        if ($issued === null) {
            return $this->error('invalid_grant', 'Refresh token was already rotated.');
        }

        OAuthAuditService::record('token.refreshed', (int) $user->id, (string) $client->client_id_hash, [
            'grant_type' => 'refresh_token', 'scopes' => implode(' ', $scopes), 'resource' => $audience,
        ], $request);

        return $this->noStore($issued);
    }

    private function error(string $error, string $description, int $status = 400): JsonResponse
    {
        return $this->noStore([
            'error' => $error,
            'error_description' => $description,
        ], $status);
    }

    /** @param array<string, mixed> $data */
    private function noStore(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->withHeaders([
            'Cache-Control' => 'no-store',
            'Pragma' => 'no-cache',
        ]);
    }
}
