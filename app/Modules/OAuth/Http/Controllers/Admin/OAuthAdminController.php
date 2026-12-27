<?php

declare(strict_types=1);

namespace Nabilet\Modules\OAuth\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Nabilet\Core\Errors\NotFoundError;
use Nabilet\Modules\Core\Support\PublicId;
use Nabilet\Modules\OAuth\Domain\OAuthScope;
use Nabilet\Modules\OAuth\Domain\RedirectUri;
use Nabilet\Modules\OAuth\Models\OAuthAccessToken;
use Nabilet\Modules\OAuth\Models\OAuthAudit;
use Nabilet\Modules\OAuth\Models\OAuthClient;
use Nabilet\Modules\OAuth\Models\OAuthConsent;
use Nabilet\Modules\OAuth\Support\OAuthAuditService;
use Nabilet\Modules\OAuth\Support\OAuthAuthorizationService;
use Nabilet\Modules\OAuth\Support\OAuthClientJwtAuthentication;
use Nabilet\Modules\OAuth\Support\OAuthClientResolver;
use Nabilet\Modules\OAuth\Support\OAuthIssuer;
use Nabilet\Modules\OAuth\Support\OAuthScopeService;
use Nabilet\Modules\OAuth\Support\OAuthSettings;
use Nabilet\Modules\OAuth\Support\OAuthTokenService;

/** Админский API раздела «ИИ-агент» → OAuth. Открытых секретов в ответах нет. */
final class OAuthAdminController extends Controller
{
    public function settings(): JsonResponse
    {
        return response()->json(['data' => [
            'enabled' => (bool) config('oauth.enabled', true),
            'endpoints' => OAuthIssuer::all(),
            'ttl' => [
                'access_token_seconds' => (int) config('oauth.access_token_ttl_seconds', 900),
                'refresh_token_seconds' => (int) config('oauth.refresh_token_ttl_seconds', 14 * 86400),
                'authorization_code_seconds' => (int) config('oauth.authorization_code_ttl_seconds', 60),
            ],
            'scopes' => OAuthScopeService::labels(OAuthScope::all()),
            'features' => OAuthSettings::all(),
            // Только факты конфигурации сессий — без значения cookie и ключей.
            'session' => [
                'driver' => (string) config('session.driver'),
                'domain' => (string) (config('session.domain') ?? ''),
                'secure' => (bool) config('session.secure'),
                'same_site' => (string) config('session.same_site'),
            ],
            'checks' => [
                'mcp' => Route::has('mcp.oauth.protected-resource.nested'),
                'discovery' => Route::has('mcp.oauth.authorization-server'),
                'token' => Route::has('oauth.token'),
                'registration' => Route::has('oauth.register'),
                'revocation' => Route::has('oauth.revoke'),
                'consent' => Route::has('oauth.authorize'),
            ],
        ]]);
    }

    /** Переключатели advertise-уровня CIMD/DCR из админки. */
    public function updateSettings(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'cimd_enabled' => ['required', 'boolean'],
            'dcr_enabled' => ['required', 'boolean'],
        ]);
        OAuthSettings::set(OAuthSettings::CIMD, (bool) $validated['cimd_enabled']);
        OAuthSettings::set(OAuthSettings::DCR, (bool) $validated['dcr_enabled']);
        OAuthAuditService::record('settings.updated', (int) $request->user()->getAuthIdentifier(), null, [
            'result' => 'ok',
        ], $request);

        return response()->json(['data' => OAuthSettings::all()]);
    }

    /** Проверка CIMD-документа без токенов и секретов в ответе. */
    public function probeCimd(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'url' => ['required', 'string', 'url', 'max:512'],
        ]);
        $result = OAuthClientResolver::probe((string) $validated['url']);
        OAuthAuditService::record('cimd.probed', (int) $request->user()->getAuthIdentifier(),
            OAuthClientResolver::hash((string) $validated['url']), [
                'result' => (string) ($result['error'] ?? 'ok'),
            ], $request);

        return response()->json(['data' => $result]);
    }

    public function clients(): JsonResponse
    {
        /** @var \Illuminate\Database\Eloquent\Collection<int, OAuthClient> $clients */
        $clients = OAuthClient::query()->orderByDesc('id')->get();
        $rows = $clients->map(static fn (OAuthClient $c): array => [
            'id' => (int) $c->id,
            'public_id' => (string) $c->public_id,
            'name' => (string) $c->name,
            'type' => (string) $c->type,
            'client_id' => (string) $c->client_id,
            'redirect_uris' => (array) $c->redirect_uris,
            'grant_types' => (array) $c->grant_types,
            'token_endpoint_auth_method' => (string) $c->token_endpoint_auth_method,
            'last_used_at' => $c->last_used_at?->toIso8601String(),
            'created_at' => $c->created_at?->toIso8601String(),
        ])->all();

        return response()->json(['data' => $rows]);
    }

    public function createClient(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'redirect_uris' => ['required', 'array', 'min:1', 'max:5'],
            'redirect_uris.*' => ['required', 'string', 'max:2048'],
        ]);
        foreach ($validated['redirect_uris'] as $uri) {
            if (! RedirectUri::wellFormed((string) $uri)) {
                throw new \Nabilet\Core\Errors\ValidationError([
                    'redirect_uris' => ['Нужен HTTPS URL (или loopback HTTP) без фрагмента.'],
                ]);
            }
        }

        $clientId = 'nbc_' . bin2hex(random_bytes(24));
        $client = OAuthClient::query()->create([
            'public_id' => PublicId::generate(),
            'client_id' => $clientId,
            'client_id_hash' => OAuthClientResolver::hash($clientId),
            'name' => (string) $validated['name'],
            'type' => 'registered',
            'redirect_uris' => array_values($validated['redirect_uris']),
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
            'metadata' => ['issuer_bound' => OAuthIssuer::issuer()],
        ]);
        OAuthAuditService::record('client.created', (int) $request->user()->getAuthIdentifier(),
            (string) $client->client_id_hash, ['result' => 'ok'], $request);

        return response()->json(['data' => [
            'id' => (int) $client->id,
            'name' => (string) $client->name,
            'client_id' => $clientId,
            'redirect_uris' => (array) $client->redirect_uris,
        ]], 201);
    }

    public function deleteClient(Request $request, int $client): JsonResponse
    {
        /** @var OAuthClient|null $row */
        $row = OAuthClient::query()->find($client);
        if ($row === null) {
            throw new NotFoundError('OAuthClient');
        }
        $hash = (string) $row->client_id_hash;
        OAuthTokenService::revokeAllForClient($hash);
        OAuthConsent::query()->where('client_id_hash', $hash)->delete();
        DB::table('oauth_authorization_codes')->where('client_id_hash', $hash)->delete();
        $row->delete();
        OAuthAuditService::record('client.deleted', (int) $request->user()->getAuthIdentifier(), $hash,
            ['result' => 'ok'], $request);

        return response()->json(['data' => ['deleted' => true, 'id' => $client]]);
    }

    public function authorizations(): JsonResponse
    {
        $rows = DB::table('oauth_access_tokens')
            ->leftJoin('users', 'users.id', '=', 'oauth_access_tokens.user_id')
            ->leftJoin('oauth_clients', 'oauth_clients.client_id_hash', '=', 'oauth_access_tokens.client_id_hash')
            ->orderByDesc('oauth_access_tokens.id')
            ->get([
                'oauth_access_tokens.id', 'oauth_access_tokens.user_id',
                'oauth_access_tokens.scopes', 'oauth_access_tokens.audience',
                'oauth_access_tokens.expires_at', 'oauth_access_tokens.last_used_at',
                'oauth_access_tokens.revoked_at', 'oauth_access_tokens.created_at',
                'users.email as user_email', 'oauth_clients.name as client_name',
            ])
            ->map(static fn (object $r): array => [
                'id' => (int) $r->id,
                'user_email' => $r->user_email,
                'client_name' => $r->client_name ?: 'CIMD client',
                'scopes' => json_decode((string) $r->scopes, true) ?: [],
                'audience' => (string) $r->audience,
                'expires_at' => (string) $r->expires_at,
                'last_used_at' => $r->last_used_at,
                'status' => $r->revoked_at !== null ? 'revoked'
                    : (strtotime((string) $r->expires_at) < time() ? 'expired' : 'active'),
                'created_at' => (string) $r->created_at,
            ])->all();

        return response()->json(['data' => $rows]);
    }

    public function revokeAuthorization(Request $request, int $token): JsonResponse
    {
        /** @var OAuthAccessToken|null $row */
        $row = OAuthAccessToken::query()->find($token);
        if ($row === null) {
            throw new NotFoundError('OAuthAuthorization');
        }
        $row->forceFill(['revoked_at' => now(), 'refresh_token_hash' => null])->save();
        OAuthAuditService::record('authorization.revoked', (int) $request->user()->getAuthIdentifier(),
            (string) $row->client_id_hash, ['result' => 'ok'], $request);

        return response()->json(['data' => ['revoked' => true, 'id' => $token]]);
    }

    public function consents(): JsonResponse
    {
        $rows = DB::table('oauth_consents')
            ->leftJoin('users', 'users.id', '=', 'oauth_consents.user_id')
            ->orderByDesc('oauth_consents.id')
            ->get([
                'oauth_consents.id', 'oauth_consents.user_id', 'oauth_consents.client_id',
                'oauth_consents.scopes', 'oauth_consents.resource', 'oauth_consents.expires_at',
                'users.email as user_email',
            ])
            ->map(static fn (object $r): array => [
                'id' => (int) $r->id,
                'user_email' => $r->user_email,
                'client_id' => (string) $r->client_id,
                'scopes' => json_decode((string) $r->scopes, true) ?: [],
                'resource' => (string) $r->resource,
                'expires_at' => (string) $r->expires_at,
            ])->all();

        return response()->json(['data' => $rows]);
    }

    public function revokeConsent(Request $request, int $consent): JsonResponse
    {
        /** @var OAuthConsent|null $row */
        $row = OAuthConsent::query()->find($consent);
        if ($row === null) {
            throw new NotFoundError('OAuthConsent');
        }
        OAuthAuthorizationService::revokeConsent((int) $row->user_id, (string) $row->client_id_hash);
        OAuthAuditService::record('consent.revoked', (int) $request->user()->getAuthIdentifier(),
            (string) $row->client_id_hash, ['result' => 'ok'], $request);

        return response()->json(['data' => ['revoked' => true, 'id' => $consent]]);
    }

    public function audit(Request $request): JsonResponse
    {
        $perPage = min(100, max(10, (int) ($request->query('per_page') ?? 50)));
        $query = OAuthAudit::query()->orderByDesc('id');
        if ($request->query('event') !== null) {
            $query->where('event', (string) $request->query('event'));
        }
        $paginator = $query->paginate($perPage);

        return response()->json([
            'data' => $paginator->getCollection()->map(static fn (OAuthAudit $a): array => [
                'id' => (int) $a->id,
                'event' => (string) $a->event,
                'user_id' => $a->user_id,
                'client_id_hash' => $a->client_id_hash,
                'details' => (array) $a->details,
                'ip' => $a->ip,
                'created_at' => $a->created_at?->toIso8601String(),
            ])->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function diagnostics(): JsonResponse
    {
        $failed = (int) OAuthAudit::query()
            ->where('created_at', '>', now()->subDay())
            ->where('details', 'like', '%error%')
            ->count();

        return response()->json(['data' => [
            'endpoints' => OAuthIssuer::all(),
            'checks' => [
                'discovery_root' => Route::has('mcp.oauth.protected-resource'),
                'discovery_nested' => Route::has('mcp.oauth.protected-resource.nested'),
                'authorization_server' => Route::has('mcp.oauth.authorization-server'),
                'authorize' => Route::has('oauth.authorize'),
                'token' => Route::has('oauth.token'),
                'register' => Route::has('oauth.register'),
                'revoke' => Route::has('oauth.revoke'),
                'pkce_s256' => true,
                'iss_parameter' => true,
                'app_url' => (string) config('app.url') !== '',
                'https' => str_starts_with((string) config('app.url'), 'https://'),
                'cookies_secure' => (bool) config('session.secure'),
                'session_configured' => (string) config('session.driver') !== '',
                'migrations' => \Illuminate\Support\Facades\Schema::hasTable('oauth_authorization_requests'),
                'curl' => extension_loaded('curl'),
                'cimd' => \Nabilet\Modules\OAuth\Support\OAuthSettings::enabled(\Nabilet\Modules\OAuth\Support\OAuthSettings::CIMD),
            ],
            'self_check' => [
                'app_url' => (string) config('app.url'),
                'https' => str_starts_with((string) config('app.url'), 'https://'),
                'dns' => (function (): bool {
                    $host = (string) parse_url((string) config('app.url'), PHP_URL_HOST);
                    if ($host === '') {
                        return false;
                    }
                    if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
                        return true;
                    }
                    return checkdnsrr($host, 'A') || checkdnsrr($host, 'AAAA');
                })(),
                'curl' => extension_loaded('curl'),
                'cimd' => \Nabilet\Modules\OAuth\Support\OAuthSettings::enabled(\Nabilet\Modules\OAuth\Support\OAuthSettings::CIMD),
            ],
            'stats' => [
                'clients' => OAuthClient::query()->count(),
                'active_tokens' => OAuthAccessToken::query()->whereNull('revoked_at')
                    ->where('expires_at', '>', now())->count(),
                'expired_tokens' => OAuthAccessToken::query()->where('expires_at', '<=', now())->count(),
                'consents' => OAuthConsent::query()->count(),
                'failed_authorizations_24h' => $failed,
            ],
        ]]);
    }

    public function instructions(): JsonResponse
    {
        $endpoints = OAuthIssuer::all();
        $clientConfig = [
            'mcp' => [
                'nabilet' => [
                    'type' => 'streamable-http',
                    'url' => $endpoints['resource'],
                    'oauth' => [
                        'issuer' => $endpoints['issuer'],
                        'authorization_endpoint' => $endpoints['authorization_endpoint'],
                        'token_endpoint' => $endpoints['token_endpoint'],
                        'registration_endpoint' => $endpoints['registration_endpoint'],
                        'resource' => $endpoints['resource'],
                        'pkce' => 'S256',
                    ],
                ],
            ],
        ];

        return response()->json(['data' => [
            'endpoints' => $endpoints,
            'client_config' => $clientConfig,
            'modes' => [
                'chatgpt_oauth' => [
                    'title' => 'ChatGPT OAuth 2.1 (CIMD/DCR)',
                    'mcp_url' => $endpoints['resource'],
                    'issuer' => $endpoints['issuer'],
                    'resource' => $endpoints['resource'],
                    'authorization_endpoint' => $endpoints['authorization_endpoint'],
                    'token_endpoint' => $endpoints['token_endpoint'],
                    'registration_endpoint' => $endpoints['registration_endpoint'],
                    'scopes' => OAuthScope::all(),
                    'pkce' => 'S256',
                    'client_auth' => ['none', OAuthClientJwtAuthentication::METHOD],
                    'token_endpoint_auth_methods_supported' => ['none', OAuthClientJwtAuthentication::METHOD],
                    'instructions' => 'Add a connector with URL ' . $endpoints['resource']
                        . '. OAuth discovery, PKCE S256, resource and iss are published automatically.',
                ],
                'diagnostic_mcp' => [
                    'title' => 'Диагностический MCP (без токенов)',
                    'mcp_url' => (string) (config('app.url') . '/mcp-test'),
                    'instructions' => 'Доступен только при включённом режиме в админке; автоотключение через 60 минут.',
                ],
                'bearer_pat' => [
                    'title' => 'Bearer PAT',
                    'mcp_url' => $endpoints['resource'],
                    'instructions' => 'Existing Sanctum tokens keep working: Authorization: Bearer <agent:read token>.',
                ],
            ],
            'chatgpt' => 'Add a connector with URL ' . $endpoints['resource']
                . '. OAuth discovery, PKCE S256, resource and iss are published automatically.',
            'codex' => 'Use the MCP URL ' . $endpoints['resource']
                . ' with OAuth 2.1; the client discovers endpoints from ' . $endpoints['protected_resource_metadata'] . '.',
            'bearer' => 'Existing Sanctum tokens keep working: Authorization: Bearer <agent:read token>.',
        ]]);
    }
}
