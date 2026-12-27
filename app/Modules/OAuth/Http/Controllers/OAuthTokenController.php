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
use Nabilet\Core\Support\Sha256Hex;
use Nabilet\Modules\OAuth\Support\OAuthClientJwtAuthentication;
use Nabilet\Modules\OAuth\Support\OAuthTokenService;

/**
 * POST /oauth/token — authorization_code + PKCE S256 и refresh_token rotation.
 *
 * Resource на этапе обмена кода опционален (практика MCP-клиентов): audience
 * берётся из authorization code, в который ресурс был зафиксирован при
 * авторизации. Привязка токена к аудитории не ослабляется.
 */
final class OAuthTokenController extends Controller
{
    private const METHOD_PRIVATE_KEY_JWT = 'private_key_jwt';

    public function issue(Request $request): JsonResponse
    {
        $requestedGrant = (string) $request->input('grant_type', '');
        OAuthAuditService::record('token.request_received', null, null, [
            'grant_type' => $requestedGrant,
            'endpoint' => '/oauth/token',
            'method' => $request->method(),
        ], $request);

        if (! (bool) config('oauth.enabled', true)) {
            return $this->error('invalid_request', 'OAuth disabled.');
        }

        $grant = (string) $request->input('grant_type', '');
        if (! in_array($grant, ['authorization_code', 'refresh_token'], true)) {
            OAuthAuditService::record('token.exchange_failed', null, null, [
                'grant_type' => $grant, 'error' => 'unsupported_grant_type', 'reason' => 'unsupported_grant_type', 'http_status' => 400,
            ], $request);

            return $this->error('unsupported_grant_type', 'Only authorization_code and refresh_token are supported.');
        }

        $clientId = trim((string) $request->input('client_id', ''));
        if ($clientId === '') {
            $header = (string) $request->header('Authorization', '');
            if (str_starts_with($header, 'Basic ')) {
                $decoded = base64_decode(substr($header, 6), true);
                if (is_string($decoded) && str_contains($decoded, ':')) {
                    [$user] = explode(':', $decoded, 2);
                    $clientId = trim((string) $user);
                }
            }
        }
        $client = OAuthClientResolver::resolve($clientId);
        if ($client === null) {
            OAuthAuditService::record('token.exchange_failed', null, OAuthClientResolver::hash($clientId), [
                'grant_type' => $grant, 'error' => 'invalid_client', 'reason' => 'unknown_client', 'http_status' => 401,
            ], $request);

            return $this->error('invalid_client', 'Unknown client.', 401);
        }

        $auth = $this->verifyClientAuthentication($request, $client);
        if (! $auth['valid']) {
            // В журнал уходит только безопасный код этапа проверки клиента.
            // Сам client_assertion, подпись, ключи и секреты не логируются.
            OAuthAuditService::record('token.exchange_failed', null, (string) $client->client_id_hash, [
                'grant_type' => $grant,
                'error' => 'invalid_client',
                'reason' => $auth['error'] ?? 'unknown',
                'http_status' => 401,
            ], $request);

            return $this->error('invalid_client', 'Client authentication failed.', 401);
        }

        $resource = trim((string) $request->input('resource', ''));
        $audience = (string) OAuthIssuer::resource();
        if ($resource !== '') {
            if (! ResourceIdentifier::matches($resource, $audience)) {
                OAuthAuditService::record('token.exchange_failed', null, (string) $client->client_id_hash, [
                    'grant_type' => $grant, 'error' => 'invalid_resource', 'reason' => 'invalid_resource', 'http_status' => 400,
                ], $request);

                return $this->error('invalid_request', 'The resource parameter must identify this MCP server.');
            }
        }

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
            OAuthAuditService::record('token.exchange_failed', null, (string) $client->client_id_hash, [
                'grant_type' => 'authorization_code', 'error' => 'missing_params', 'reason' => 'missing_params', 'http_status' => 400,
            ], $request);

            return $this->error('invalid_request', 'code, code_verifier and redirect_uri are required.');
        }

        $consumed = OAuthAuthorizationService::consumeCodeDetailed(
            $code,
            $client,
            $redirectUri,
            $verifier,
            $audience,
        );
        $row = $consumed['row'];
        if ($row === null) {
            OAuthAuditService::record('token.exchange_failed', null, (string) $client->client_id_hash, [
                'grant_type' => 'authorization_code',
                'error' => 'invalid_grant',
                'reason' => $consumed['reason'],
                'http_status' => 400,
            ], $request);

            return $this->error('invalid_grant', 'Invalid, expired or replayed authorization code.');
        }

        OAuthAuditService::record('token.validation_passed', (int) $row->user_id, (string) $client->client_id_hash, [
            'grant_type' => 'authorization_code',
            'resource' => $audience,
            'http_status' => 200,
        ], $request);

        /** @var User|null $user */
        $user = User::query()->find((int) $row->user_id);
        if ($user === null || ! StaffRole::isStaff($user)) {
            OAuthAuditService::record('token.exchange_failed', null, (string) $client->client_id_hash, [
                'grant_type' => 'authorization_code', 'error' => 'invalid_grant', 'reason' => 'owner_not_staff', 'http_status' => 400,
            ], $request);

            return $this->error('invalid_grant', 'Token owner is no longer an administrator.');
        }

        $scopes = OAuthScopeService::allowedFor($user, (array) $row->scopes);
        if ($scopes === []) {
            OAuthAuditService::record('token.exchange_failed', (int) $row->user_id, (string) $client->client_id_hash, [
                'grant_type' => 'authorization_code', 'error' => 'invalid_scope', 'reason' => 'no_permitted_scopes', 'http_status' => 400,
            ], $request);

            return $this->error('invalid_scope', 'No permitted scopes requested.');
        }

        $issued = OAuthTokenService::issue(
            (string) $client->client_id_hash,
            (int) $user->id,
            $scopes,
            $audience,
        );

        // Отметить транзакцию согласия как обменённую (если код привязан).
        if ($row->request_nonce_hash !== null) {
            $tx = \Nabilet\Modules\OAuth\Models\OAuthAuthorizationRequest::query()
                ->where('nonce_hash', $row->request_nonce_hash)
                ->first();
            if ($tx !== null && $tx->status === \Nabilet\Modules\OAuth\Models\OAuthAuthorizationRequest::STATUS_CODE_ISSUED) {
                OAuthAuthorizationService::markExchanged($tx);
            }
        }

        $client->forceFill(['last_used_at' => now()])->save();
        OAuthAuditService::record('token.issued', (int) $user->id, (string) $client->client_id_hash, [
            'grant_type' => 'authorization_code', 'scopes' => implode(' ', $scopes), 'resource' => $audience, 'http_status' => 200,
        ], $request);

        return $this->noStore($issued);
    }

    private function refresh(Request $request, \Nabilet\Modules\OAuth\Models\OAuthClient $client, string $audience): JsonResponse
    {
        $refresh = trim((string) $request->input('refresh_token', ''));
        if ($refresh === '') {
            OAuthAuditService::record('token.exchange_failed', null, (string) $client->client_id_hash, [
                'grant_type' => 'refresh_token', 'error' => 'missing_params', 'reason' => 'missing_params', 'http_status' => 400,
            ], $request);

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
            OAuthAuditService::record('token.exchange_failed', null, (string) $client->client_id_hash, [
                'grant_type' => 'refresh_token', 'error' => 'invalid_grant', 'reason' => 'refresh_invalid_or_expired', 'http_status' => 400,
            ], $request);

            return $this->error('invalid_grant', 'Invalid or expired refresh token.');
        }

        /** @var User|null $user */
        $user = User::query()->find((int) $old->user_id);
        if ($user === null || ! StaffRole::isStaff($user)) {
            OAuthAuditService::record('token.exchange_failed', null, (string) $client->client_id_hash, [
                'grant_type' => 'refresh_token', 'error' => 'invalid_grant', 'reason' => 'owner_not_staff', 'http_status' => 400,
            ], $request);

            return $this->error('invalid_grant', 'Token owner is no longer an administrator.');
        }

        // Дополнительный потолок: у человека могли отозвать м. system:read.
        $scopes = OAuthScopeService::allowedFor($user, (array) $old->scopes);
        if (! OAuthScopeService::hasRefresh($scopes)) {
            $scopes[] = OAuthScope::OFFLINE_ACCESS;
        }

        OAuthAuditService::record('token.validation_passed', (int) $user->id, (string) $client->client_id_hash, [
            'grant_type' => 'refresh_token',
            'resource' => $audience,
            'http_status' => 200,
        ], $request);

        $issued = OAuthTokenService::rotate($refresh, $scopes);
        if ($issued === null) {
            OAuthAuditService::record('token.exchange_failed', (int) $old->user_id, (string) $client->client_id_hash, [
                'grant_type' => 'refresh_token', 'error' => 'invalid_grant', 'reason' => 'refresh_already_rotated', 'http_status' => 400,
            ], $request);

            return $this->error('invalid_grant', 'Refresh token was already rotated.');
        }

        OAuthAuditService::record('token.refreshed', (int) $user->id, (string) $client->client_id_hash, [
            'grant_type' => 'refresh_token', 'scopes' => implode(' ', $scopes), 'resource' => $audience, 'http_status' => 200,
        ], $request);

        return $this->noStore($issued);
    }

    /**
     * Проверка аутентификации клиента: none, client_assertion
     * (private_key_jwt), а также client_secret_post/basic для ранее
     * зарегистрированных клиентов (новым DCR-клиентам секрет не выдаётся).
     *
     * @return array{valid: bool, error?: string}
     */
    private function verifyClientAuthentication(Request $request, \Nabilet\Modules\OAuth\Models\OAuthClient $client): array
    {
        $method = (string) $client->token_endpoint_auth_method;

        if ($method === 'none') {
            return ['valid' => true];
        }

        if ($method === self::METHOD_PRIVATE_KEY_JWT) {
            $assertion = trim((string) $request->input('client_assertion', ''));
            if ($assertion === '') {
                return ['valid' => false, 'error' => 'client_assertion_missing'];
            }

            return OAuthClientJwtAuthentication::verify(
                $client,
                $assertion,
                rtrim((string) config('app.url', ''), '/') . '/oauth/token',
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
            return ['valid' => false, 'error' => 'unsupported_auth_method'];
        }

        if ($secret === '' || $client->client_secret_hash === null) {
            return ['valid' => false, 'error' => 'invalid_client_secret'];
        }

        return hash_equals((string) $client->client_secret_hash, Sha256Hex::of($secret))
            ? ['valid' => true]
            : ['valid' => false, 'error' => 'invalid_client_secret'];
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
