<?php

declare(strict_types=1);

namespace Nabilet\Modules\Agent\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Nabilet\Core\Errors\AuthError;
use Nabilet\Core\Errors\NotFoundError;
use Nabilet\Core\Errors\ValidationError;
use Nabilet\Core\Support\Paging;
use Nabilet\Modules\Agent\Mcp\NabiletAgentServer;
use Nabilet\Modules\Agent\Mcp\Tools\ContentTool;
use Nabilet\Modules\Agent\Mcp\Tools\DiagnosticsTool;
use Nabilet\Modules\Agent\Models\AgentAction;
use Nabilet\Modules\Agent\Services\AgentActionService;
use Nabilet\Modules\Agent\Services\AgentDiagnostics;
use Nabilet\Modules\Agent\Support\AgentCapabilities;
use Nabilet\Modules\Agent\Support\AgentScope;
use Nabilet\Modules\Agent\Support\AgentSettings;
use Nabilet\Modules\Core\Users\Support\StaffRole;
use Nabilet\Modules\Core\Users\Models\User;
use Nabilet\Modules\OAuth\Http\Controllers\OAuthMetadataController;
use Nabilet\Modules\OAuth\Support\OAuthClientJwtAuthentication;
use Nabilet\Modules\OAuth\Support\OAuthIssuer;
use Nabilet\Modules\OAuth\Support\OAuthSettings;

/**
 * Управление ИИ-агентом из админки — без SSH и artisan на шаред-хостинге.
 *
 * Токены выдаются здесь же, где их отзывают: plaintext показывается ровно
 * один раз в ответе create/rotate, в списке — только имя, способности и даты.
 * Write-действия агента попадают в очередь ожидания и исполняются только
 * после явного одобрения человеком (денежные — с отдельной фразой REFUND).
 */
final class AgentAdminController extends Controller
{
    public function __construct(
        private readonly AgentActionService $actions,
        private readonly AgentDiagnostics $diagnostics,
    ) {}

    public function tokens(Request $request): JsonResponse
    {
        $scope = AgentScope::resolve($request->user());
        if ($scope === null) {
            return response()->json(['data' => []]);
        }

        $userIds = DB::table('user_organization')
            ->whereIn('organization_id', $scope->organizationIds)
            ->pluck('user_id')
            ->all();

        $tokens = DB::table('personal_access_tokens')
            ->whereIn('tokenable_id', $userIds)
            ->where('tokenable_type', User::class)
            ->where('abilities', 'like', '%agent:%')
            ->orderByDesc('id')
            ->get()
            ->map(fn (object $t): array => [
                'id' => (int) $t->id,
                'name' => (string) $t->name,
                'abilities' => json_decode((string) $t->abilities, true) ?: [],
                'created_at' => $t->created_at,
                'last_used_at' => $t->last_used_at,
                'expires_at' => $t->expires_at,
            ])
            ->all();

        return response()->json(['data' => $tokens]);
    }

    /**
     * Данные для раздела «Подключение»: адрес MCP, конфиг клиента и реестр
     * инструментов. Состав берётся из самого сервера через reflection — вторая
     * ручная копия списка инструментов неизбежно разошлась бы с реестром.
     */
    public function connection(Request $request): JsonResponse
    {
        $property = new \ReflectionProperty(NabiletAgentServer::class, 'tools');
        /** @var array<int, class-string> $classes */
        $classes = $property->getDefaultValue();
        $groups = ['core' => [], 'diagnostics' => [], 'content' => []];

        foreach ($classes as $class) {
            if (! is_string($class) || ! class_exists($class)) {
                continue;
            }
            $instance = new $class();
            $group = is_subclass_of($class, DiagnosticsTool::class)
                ? 'diagnostics'
                : (is_subclass_of($class, ContentTool::class) ? 'content' : 'core');
            $groups[$group][] = [
                'name' => $instance->name(),
                'description' => $instance->description(),
                'read_only' => (new \ReflectionClass($class))->getAttributes(IsReadOnly::class) !== [],
            ];
        }

        $routeRegistered = true;
        try {
            Route::getRoutes()->match(Request::create('/mcp', 'POST'));
        } catch (\Throwable) {
            $routeRegistered = false;
        }

        $activeTokens = 0;
        $scope = AgentScope::resolve($request->user());
        if ($scope !== null) {
            $userIds = DB::table('user_organization')
                ->whereIn('organization_id', $scope->organizationIds)
                ->pluck('user_id')
                ->all();
            $activeTokens = (int) DB::table('personal_access_tokens')
                ->whereIn('tokenable_id', $userIds)
                ->where('tokenable_type', User::class)
                ->where('abilities', 'like', '%agent:read%')
                ->where(function ($query): void {
                    $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
                })
                ->count();
        }

        $hasOAuth = $this->oauthAvailable();
        $mcpAuthMethods = $this->mcpAuthMethods($hasOAuth, $activeTokens);
        $hasPat = $activeTokens > 0;

        // OAuth 2.1 не требует персонального Bearer-токена: подключение
        // считается возможным, как только зарегистрирован /mcp и доступен
        // OAuth (или выпущен PAT для клиентов, которые умеют только Bearer).
        $ok = $routeRegistered && ($hasOAuth || $hasPat);

        return response()->json(['data' => [
            'endpoint' => url('/mcp'),
            'transport' => 'Streamable HTTP',
            'auth_methods' => $mcpAuthMethods,
            'auth_header' => $hasOAuth
                ? 'Authorization: Bearer <OAuth 2.1 access token или персональный токен>'
                : 'Authorization: Bearer <персональный токен>',
            'oauth' => [
                'available' => $hasOAuth,
                'issuer' => OAuthIssuer::issuer(),
                'resource' => OAuthIssuer::resource(),
                'protected_resource_metadata' => OAuthIssuer::protectedResourceMetadata(),
                'authorization_server_metadata' => OAuthIssuer::authorizationServerMetadata(),
                'authorization_endpoint' => OAuthIssuer::authorizationEndpoint(),
                'token_endpoint' => OAuthIssuer::tokenEndpoint(),
                'client_auth_methods' => ['none', OAuthClientJwtAuthentication::METHOD],
                'pkce' => 'S256',
            ],
            'steps' => $this->connectionSteps($routeRegistered, $hasOAuth, $activeTokens),
            'capabilities' => AgentCapabilities::labels(),
            'groups' => $groups,
            'client_config' => [
                'mcp' => [
                    'nabilet' => [
                        'type' => 'remote',
                        'url' => url('/mcp'),
                        'headers' => ['Authorization' => 'Bearer <OAuth 2.1 access token или персональный токен>'],
                        'enabled' => true,
                    ],
                ],
            ],
            'rate_limit' => '60 запросов/мин на токен',
            'checks' => [
                'route_registered' => $routeRegistered,
                'active_tokens' => $activeTokens,
                'oauth_available' => $hasOAuth,
                'discovery_routes' => $this->discoveryRoutesPresent(),
                'metadata_valid' => $hasOAuth && $this->oauthMetadataLooksValid(),
                'ok' => $ok,
                'message' => $this->connectionMessage($ok, $routeRegistered, $hasOAuth, $hasPat),
            ],
            'docs' => 'docs/MCP-INTEGRATION.md',
        ]]);
    }

    /**
     * Кнопка «Проверить готовность MCP»: локальная проверка маршрутов,
     * метаданных, схемы БД и состояния подключённых приложений. Никаких
     * внешних HTTP-запросов и секретов — результат детерминирован и безопасен.
     */
    public function readiness(): JsonResponse
    {
        $data = $this->readinessData();

        return response()->json(['data' => $data]);
    }

    /**
     * Компактный обзор для главной страницы: подключённые приложения
     * (активные OAuth-токены организаций пользователя) и последняя попытка
     * авторизации. Без токенов, кодов, state и секретов.
     */
    public function oauthOverview(Request $request): JsonResponse
    {
        $scope = AgentScope::resolve($request->user());
        $userIds = [];
        if ($scope !== null) {
            $userIds = DB::table('user_organization')
                ->whereIn('organization_id', $scope->organizationIds)
                ->pluck('user_id')
                ->all();
        }

        $apps = [];
        try {
            if ($userIds !== []) {
                $rows = DB::table('oauth_access_tokens')
                    ->leftJoin('users', 'users.id', '=', 'oauth_access_tokens.user_id')
                    ->leftJoin('oauth_clients', 'oauth_clients.client_id_hash', '=', 'oauth_access_tokens.client_id_hash')
                    ->whereIn('oauth_access_tokens.user_id', $userIds)
                    ->whereNull('oauth_access_tokens.revoked_at')
                    ->where('oauth_access_tokens.expires_at', '>', now())
                    ->orderByDesc('oauth_access_tokens.id')
                    ->limit(100)
                    ->get([
                        'oauth_access_tokens.id',
                        'oauth_access_tokens.client_id_hash',
                        'oauth_access_tokens.user_id',
                        'oauth_access_tokens.scopes',
                        'oauth_access_tokens.audience',
                        'oauth_access_tokens.expires_at',
                        'oauth_access_tokens.last_used_at',
                        'oauth_access_tokens.created_at',
                        'users.email as user_email',
                        'oauth_clients.name as client_name',
                        'oauth_clients.type as client_type',
                    ]);
                // Одно приложение + один пользователь = одна строка: повторные
                // подключения и ротации refresh-токена не плодят дубли.
                $seen = [];
                foreach ($rows as $r) {
                    $key = (string) $r->client_id_hash . '|' . (int) $r->user_id;
                    if (isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key] = true;
                    $apps[] = [
                        'id' => (int) $r->id,
                        'client_name' => $r->client_name ?: 'OAuth-приложение',
                        'client_type' => $r->client_type ?: null,
                        'user_email' => $r->user_email,
                        'scopes' => json_decode((string) $r->scopes, true) ?: [],
                        'audience' => (string) $r->audience,
                        'expires_at' => (string) $r->expires_at,
                        'last_used_at' => $r->last_used_at,
                        'created_at' => (string) $r->created_at,
                        // Не литерал словаря публикации: здесь это состояние
                        // подключения приложения, а не статус каталога.
                        'status' => 'connected',
                    ];
                }
            }
        } catch (\Throwable) {
            $apps = [];
        }

        $attempts = [];
        try {
            $rows = DB::table('oauth_audit')
                ->where(function ($query): void {
                    $query->where('event', 'like', 'authorize.%')
                        ->orWhere('event', 'like', 'token.%')
                        ->orWhere('event', 'like', 'cimd.%')
                        ->orWhere('event', 'like', 'client.%');
                })
                ->orderByDesc('id')
                ->limit(10)
                ->get(['id', 'event', 'client_id_hash', 'details', 'created_at']);
            foreach ($rows as $row) {
                $details = is_string($row->details) ? (json_decode($row->details, true) ?: []) : (is_array($row->details) ? $row->details : []);
                $safe = [];
                foreach (['error', 'reason', 'result', 'grant_type', 'scopes', 'resource', 'transaction_id', 'request_id', 'http_status'] as $key) {
                    if (isset($details[$key]) && is_scalar($details[$key])) {
                        $safe[$key] = (string) $details[$key];
                    }
                }
                $clientName = null;
                if (is_string($row->client_id_hash) && $row->client_id_hash !== '') {
                    try {
                        $clientName = DB::table('oauth_clients')
                            ->where('client_id_hash', $row->client_id_hash)
                            ->value('name');
                    } catch (\Throwable) {
                        $clientName = null;
                    }
                }
                $attempts[] = [
                    'id' => (int) $row->id,
                    'event' => (string) $row->event,
                    'client_name' => is_string($clientName) && $clientName !== '' ? $clientName : null,
                    'details' => $safe,
                    'created_at' => (string) $row->created_at,
                ];
            }
        } catch (\Throwable) {
            $attempts = [];
        }

        $lastAttempt = $this->diagnostics->lastAuthorizationAttempt();
        $routeRegistered = $this->mcpRouteRegistered();
        $hasOAuth = $this->oauthAvailable();
        $activeTokens = count($apps);

        $toolsVerified = $this->hasVerifiedMcpAccess();
        $lastToolCallAt = null;
        try {
            $lastToolCallAt = DB::table('oauth_audit')
                ->where('event', 'mcp.tools_call')
                ->orderByDesc('id')
                ->value('created_at');
        } catch (\Throwable) {
            $lastToolCallAt = null;
        }

        return response()->json(['data' => [
            'connected_apps' => $apps,
            'connected_apps_count' => $activeTokens,
            // Подключение = выдан и активен OAuth-токен. Работоспособность
            // MCP-инструментов — отдельный, более поздний статус: без успешного
            // tools/call подключение ещё не доказано.
            'mcp_status' => [
                'connected' => $activeTokens > 0,
                'tools_verified' => $toolsVerified,
                'last_tool_call_at' => $lastToolCallAt !== null ? (string) $lastToolCallAt : null,
            ],
            'last_authorization_attempt' => $lastAttempt,
            'recent_attempts' => $attempts,
            'steps' => $this->connectionSteps($routeRegistered, $hasOAuth, $activeTokens),
        ]]);
    }

    /**
     * Экспорт обезличенного диагностического отчёта (JSON).
     */
    public function diagnosticReport(): JsonResponse
    {
        $report = $this->diagnostics->systemDiagnosticReport();
        $report['agent_connection'] = [
            'endpoint' => url('/mcp'),
            'readiness' => $this->readinessData(),
            'oauth_overview' => [
                'last_authorization_attempt' => $this->diagnostics->lastAuthorizationAttempt(),
            ],
        ];

        return response()->json(['data' => $report]);
    }

    /**
     * @return array<string, mixed>
     */
    private function readinessData(): array
    {
        $routeRegistered = $this->mcpRouteRegistered();
        $oauthRoute = $this->mcpRouteUsesOAuth();
        $discoveryRoutes = $this->discoveryRoutesPresent();
        $metadata = $this->oauthMetadataSafe();
        $as = $metadata['authorization_server'];
        $pr = $metadata['protected_resource'];
        $appUrl = rtrim((string) config('app.url', ''), '/');
        $https = str_starts_with($appUrl, 'https://');

        $prValid = ($pr['resource'] ?? null) === OAuthIssuer::resource()
            && in_array(OAuthIssuer::issuer(), (array) ($pr['authorization_servers'] ?? []), true);
        $methods = (array) ($as['token_endpoint_auth_methods_supported'] ?? []);
        $asValid = ($as['issuer'] ?? null) === OAuthIssuer::issuer()
            && ($as['authorization_endpoint'] ?? null) === OAuthIssuer::authorizationEndpoint()
            && ($as['token_endpoint'] ?? null) === OAuthIssuer::tokenEndpoint()
            && ($as['code_challenge_methods_supported'] ?? null) === ['S256']
            && in_array('none', $methods, true)
            && in_array(OAuthClientJwtAuthentication::METHOD, $methods, true)
            && ($as['authorization_response_iss_parameter_supported'] ?? false) === true;

        $tables = $this->oauthTablesPresent();
        $features = ['cimd_enabled' => false, 'dcr_enabled' => false];
        try {
            $features = OAuthSettings::all();
        } catch (\Throwable) {
            // Таблица настроек недоступна — фича не подтверждена.
        }
        $registration = (bool) ($features['cimd_enabled'] ?? false) || (bool) ($features['dcr_enabled'] ?? false);

        $activeTokens = $this->activeOAuthTokenCount();
        $routeOk = $routeRegistered;
        $oauthEnabled = (bool) config('oauth.enabled', true);

        $checks = [
            [
                'key' => 'mcp_route',
                'label' => 'Маршрут /mcp зарегистрирован',
                'ok' => $routeOk,
                'detail' => $routeRegistered ? 'POST /mcp принимает Streamable HTTP.' : 'Маршрут /mcp не найден.',
            ],
            [
                'key' => 'mcp_oauth_guard',
                'label' => 'MCP защищён OAuth-проверкой токена',
                'ok' => $oauthRoute,
                'detail' => $oauthRoute
                    ? 'На /mcp подключены ResolveOAuthAccessToken и auth:sanctum.'
                    : 'На /mcp не найдена цепочка OAuth/Sanctum middleware.',
            ],
            [
                'key' => 'oauth_enabled',
                'label' => 'OAuth 2.1 включён',
                'ok' => $oauthEnabled,
                'detail' => $oauthEnabled ? 'config(oauth.enabled) = true.' : 'OAuth отключён в конфигурации.',
            ],
            [
                'key' => 'discovery_routes',
                'label' => 'Discovery-маршруты опубликованы',
                'ok' => $discoveryRoutes,
                'detail' => $discoveryRoutes
                    ? 'Protected Resource Metadata и Authorization Server Metadata доступны.'
                    : 'Не хватает маршрутов .well-known/oauth-*.',
            ],
            [
                'key' => 'protected_resource_metadata',
                'label' => 'Protected Resource Metadata корректен',
                'ok' => $prValid,
                'detail' => $prValid
                    ? 'resource = /mcp, authorization_servers = issuer.'
                    : 'resource или authorization_servers не совпадают с APP_URL.',
            ],
            [
                'key' => 'authorization_server_metadata',
                'label' => 'Authorization Server Metadata корректен',
                'ok' => $asValid,
                'detail' => $asValid
                    ? 'PKCE S256, none + private_key_jwt, iss в ответе.'
                    : 'Метаданные не совпадают с ожидаемыми (issuer, PKCE, методы аутентификации).',
            ],
            [
                'key' => 'https',
                'label' => 'APP_URL использует HTTPS',
                'ok' => $https,
                'detail' => $https ? 'HTTPS включён.' : 'APP_URL должен начинаться с https://.',
            ],
            [
                'key' => 'oauth_tables',
                'label' => 'Таблицы OAuth применены',
                'ok' => $tables,
                'detail' => $tables ? 'Таблицы OAuth и журнал доступны.' : 'Не хватает таблиц OAuth — выполните миграции.',
            ],
            [
                'key' => 'client_registration',
                'label' => 'Регистрация клиентов доступна (CIMD или DCR)',
                'ok' => $registration,
                'detail' => $registration
                    ? 'CIMD: ' . (! empty($features['cimd_enabled']) ? 'да' : 'нет') . ', DCR: ' . (! empty($features['dcr_enabled']) ? 'да' : 'нет') . '.'
                    : 'Оба способа регистрации клиентов выключены.',
            ],
        ];

        $requiredOk = true;
        foreach ($checks as $check) {
            if (! $check['ok']) {
                $requiredOk = false;
                break;
            }
        }

        return [
            'ok' => $requiredOk,
            'checked_at' => now()->toIso8601String(),
            'checks' => $checks,
            'steps' => $this->connectionSteps($routeRegistered, $oauthEnabled && $discoveryRoutes, $activeTokens),
            'summary' => [
                'connected_apps' => $activeTokens,
                'last_authorization_attempt' => $this->diagnostics->lastAuthorizationAttempt(),
            ],
            'message' => $requiredOk
                ? 'Сервер готов принимать подключения: метаданные опубликованы, OAuth 2.1 настроен. Добавьте URL ' . url('/mcp') . ' в ChatGPT и подтвердите доступ в браузере.'
                : 'Сервер настроен не полностью: исправьте пункты с ошибкой ниже.',
        ];
    }

    /**
     * Шкала этапов подключения для главной страницы.
     *
     * @return list<array{key: string, label: string, description: string, done: bool}>
     */
    private function connectionSteps(bool $routeRegistered, bool $hasOAuth, int $activeTokens): array
    {
        $oauthReady = $routeRegistered && $hasOAuth && $this->discoveryRoutesPresent() && $this->oauthMetadataLooksValid();
        $verified = $this->hasVerifiedMcpAccess();

        return [
            [
                'key' => 'endpoint',
                'label' => 'MCP-сервер доступен',
                'description' => $routeRegistered ? 'Маршрут /mcp зарегистрирован.' : 'Маршрут /mcp не зарегистрирован.',
                'done' => $routeRegistered,
            ],
            [
                'key' => 'oauth',
                'label' => 'OAuth 2.1 опубликован',
                'description' => $oauthReady
                    ? 'Discovery, PKCE S256 и private_key_jwt доступны.'
                    : 'Проверьте discovery-маршруты и метаданные OAuth.',
                'done' => $oauthReady,
            ],
            [
                'key' => 'client',
                'label' => 'MCP-приложение авторизовано',
                'description' => $activeTokens > 0
                    ? 'Активных подключений: ' . $activeTokens . '.'
                    : 'Добавьте MCP URL в ChatGPT и подтвердите доступ в браузере.',
                'done' => $activeTokens > 0,
            ],
            [
                'key' => 'verified',
                'label' => 'MCP-инструменты проверены',
                'description' => $verified
                    ? 'Есть успешный вызов MCP-инструмента (tools/call).'
                    : 'После подключения попросите ChatGPT выполнить инструмент только для чтения — статус обновится сам.',
                'done' => $verified,
            ],
        ];
    }

    private function activeOAuthTokenCount(): int
    {
        try {
            return (int) DB::table('oauth_access_tokens')
                ->whereNull('revoked_at')
                ->where('expires_at', '>', now())
                ->count();
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Инструменты реально работают только после успешного MCP tools/call
     * (не после initialize или выдачи токена). Пока вызова не было — статус
     * «ожидает проверки», подключение при этом остаётся подключением.
     */
    private function hasVerifiedMcpAccess(): bool
    {
        try {
            return DB::table('oauth_audit')
                ->where('event', 'mcp.tools_call')
                ->exists();
        } catch (\Throwable) {
            return false;
        }
    }

    private function mcpRouteRegistered(): bool
    {
        try {
            Route::getRoutes()->match(Request::create('/mcp', 'POST'));

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function mcpRouteUsesOAuth(): bool
    {
        try {
            $route = Route::getRoutes()->match(Request::create('/mcp', 'POST'));
            $middleware = implode(',', $route->gatherMiddleware());

            return str_contains($middleware, 'ResolveOAuthAccessToken')
                && (str_contains($middleware, 'auth:sanctum') || str_contains($middleware, 'EnsureAgentAbility'));
        } catch (\Throwable) {
            return false;
        }
    }

    private function discoveryRoutesPresent(): bool
    {
        return Route::has('mcp.oauth.protected-resource')
            && Route::has('mcp.oauth.protected-resource.nested')
            && Route::has('mcp.oauth.authorization-server');
    }

    private function oauthAvailable(): bool
    {
        return (bool) config('oauth.enabled', true)
            && $this->discoveryRoutesPresent()
            && Route::has('oauth.authorize')
            && Route::has('oauth.token');
    }

    /**
     * @return array{authorization_server: array<string, mixed>, protected_resource: array<string, mixed>}
     */
    private function oauthMetadataSafe(): array
    {
        try {
            $controller = new OAuthMetadataController();

            return [
                'authorization_server' => (array) $controller->authorizationServer()->getData(true),
                'protected_resource' => (array) $controller->protectedResource()->getData(true),
            ];
        } catch (\Throwable) {
            return ['authorization_server' => [], 'protected_resource' => []];
        }
    }

    private function oauthMetadataLooksValid(): bool
    {
        $metadata = $this->oauthMetadataSafe();
        $as = $metadata['authorization_server'];
        $pr = $metadata['protected_resource'];
        $methods = (array) ($as['token_endpoint_auth_methods_supported'] ?? []);

        return ($pr['resource'] ?? null) === OAuthIssuer::resource()
            && in_array(OAuthIssuer::issuer(), (array) ($pr['authorization_servers'] ?? []), true)
            && ($as['issuer'] ?? null) === OAuthIssuer::issuer()
            && ($as['authorization_endpoint'] ?? null) === OAuthIssuer::authorizationEndpoint()
            && ($as['token_endpoint'] ?? null) === OAuthIssuer::tokenEndpoint()
            && ($as['code_challenge_methods_supported'] ?? null) === ['S256']
            && in_array('none', $methods, true)
            && in_array(OAuthClientJwtAuthentication::METHOD, $methods, true);
    }

    private function oauthTablesPresent(): bool
    {
        try {
            foreach ([
                'oauth_clients',
                'oauth_authorization_requests',
                'oauth_authorization_codes',
                'oauth_access_tokens',
                'oauth_consents',
                'oauth_audit',
            ] as $table) {
                if (! \Illuminate\Support\Facades\Schema::hasTable($table)) {
                    return false;
                }
            }

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Состояние диагностического MCP-режима и данные вкладки
     * «Подключение через API-токен».
     */
    public function connectionExtras(Request $request): JsonResponse
    {
        $enabled = AgentSettings::diagnosticMcpEnabled();
        $enabledAt = DB::table('agent_settings')
            ->where('key', AgentSettings::DIAGNOSTIC_MCP_ENABLED_AT)
            ->value('value');

        return response()->json(['data' => [
            'diagnostic_mcp' => [
                'enabled' => $enabled,
                'enabled_at' => $enabledAt,
                'auto_disable_after_minutes' => 60,
                'endpoint' => url('/mcp-test'),
                'tools' => ['ping', 'get_server_time', 'get_mcp_protocol_version'],
            ],
            'rest_api' => [
                'endpoint' => url('/api/v1/agent'),
                'openapi_url' => url('/api/v1/agent/openapi.json'),
                'auth' => 'Authorization: Bearer <персональный токен>',
                'rate_limit' => (string) config('agent.rest_api_rate_limit', 60) . ' запросов/мин на токен',
            ],
        ]]);
    }

    public function setDiagnostic(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
        ]);

        AgentSettings::set(AgentSettings::DIAGNOSTIC_MCP_ENABLED, (bool) $validated['enabled']);

        return response()->json(['data' => [
            'enabled' => AgentSettings::diagnosticMcpEnabled(),
        ]]);
    }

    public function issueToken(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'abilities' => ['required', 'array', 'min:1', 'max:8'],
            'abilities.*' => ['string', 'max:64'],
            'expires_in_days' => ['nullable', 'integer', 'min:1', 'max:365'],
        ]);

        $owner = $this->resolveOwner($request, $validated['email'] ?? null);
        $scope = AgentScope::resolve($request->user());
        if ($scope === null) {
            throw new ValidationError(['email' => ['Нет организации для выпуска токена.']]);
        }

        // Полномочия назначаются ЯВНО: agent:read больше не добавляется молча.
        // Иначе токен «только для диагностики» получил бы доступ к заказам.
        $abilities = array_values(array_unique($validated['abilities']));
        foreach ($abilities as $ability) {
            if (! AgentCapabilities::isKnown($ability)) {
                throw new ValidationError(['abilities' => ['Неизвестная способность: ' . $ability]]);
            }
        }

        $this->guardSystemRead($request->user(), $abilities, $owner);

        // Срок действия необязателен (обратная совместимость), но если задан —
        // Sanctum сам перестаёт принимать токен после expires_at. Для QA-токенов
        // с agent:tests:read/run это ограничивает окно доступа staging.
        $expiresAt = isset($validated['expires_in_days'])
            ? now()->addDays((int) $validated['expires_in_days'])
            : null;
        $token = $owner->createToken((string) $validated['name'], $abilities, $expiresAt);

        return response()->json(['data' => [
            'id' => (int) $token->accessToken->id,
            'name' => (string) $validated['name'],
            'abilities' => $abilities,
            'expires_at' => $expiresAt?->toIso8601String(),
            'token' => $token->plainTextToken,
        ]], 201);
    }

    /**
     * Способы аутентификации, реально поддерживаемые /mcp.
     *
     * Определяются по локальным маршрутам и конфигурации, без HTTP-запроса
     * к самому себе: на шаред-хостинге обращение к собственному .well-known
     * падало/резалось прокси, и раздел показывал только bearer_pat.
     *
     * @return list<string>
     */
    private function mcpAuthMethods(bool $hasOAuth, int $activeTokens): array
    {
        $methods = [];
        if ($hasOAuth) {
            $methods[] = 'oauth2';
        }
        $methods[] = 'bearer_pat';
        if ($activeTokens > 0) {
            $methods[] = 'pat_active';
        }

        return $methods;
    }

    private function connectionMessage(bool $ok, bool $routeRegistered, bool $hasOAuth, bool $hasPat): string
    {
        if ($ok) {
            $auth = $hasOAuth ? 'OAuth 2.1 (ChatGPT подключается без персонального токена)' : '';
            if ($hasPat && $auth !== '') {
                $auth .= ' или персональный Bearer-токен';
            } elseif ($hasPat) {
                $auth = 'персональный Bearer-токен';
            }

            return 'Маршрут /mcp доступен' . ($auth !== '' ? ', подключение возможно через ' . $auth : '') . '.';
        }

        if (! $routeRegistered) {
            return 'Маршрут /mcp не зарегистрирован: проверьте маршруты приложения.';
        }

        if ($hasOAuth) {
            return 'OAuth 2.1 доступен, но маршрут /mcp недоступен. Проверьте сервис.';
        }

        return 'OAuth 2.1 недоступен: проверьте discovery-маршруты и config(oauth.enabled).';
    }

    /**
     * Глобальная диагностика — не «ещё одна способность админки».
     *
     * Её может выдать только системный администратор и только системному
     * администратору. Иначе обычный админ организации создаст токен с
     * agent:system:read «на вырост»: как только его e-mail добавят в
     * NABILET_PLATFORM_ADMINS, старый токен молча получит доступ к логам,
     * бэкапам и глобальным настройкам всех арендаторов.
     *
     * @param list<string> $abilities
     */
    private function guardSystemRead(?\Illuminate\Contracts\Auth\Authenticatable $actor, array $abilities, User $owner): void
    {
        $platformOnly = [
            AgentCapabilities::SYSTEM_READ,
            AgentCapabilities::TESTS_READ,
            AgentCapabilities::TESTS_RUN,
        ];
        if (array_intersect($platformOnly, $abilities) === []) {
            return;
        }
        if (! StaffRole::isPlatformAdmin($actor) || ! StaffRole::isPlatformAdmin($owner)) {
            throw AuthError::forbidden(implode(', ', array_intersect($platformOnly, $abilities)));
        }
    }

    public function revokeToken(Request $request, int $token): JsonResponse
    {
        $row = $this->findToken($request, $token);
        DB::table('personal_access_tokens')->where('id', $token)->delete();

        return response()->json(['data' => ['revoked' => $row->name, 'id' => $token]]);
    }

    public function rotateToken(Request $request, int $token): JsonResponse
    {
        $row = $this->findToken($request, $token);
        $abilities = json_decode((string) $row->abilities, true) ?: [AgentCapabilities::READ];

        $owner = User::query()->findOrFail((int) $row->tokenable_id);
        $this->guardSystemRead($request->user(), $abilities, $owner);
        DB::table('personal_access_tokens')->where('id', $token)->delete();
        $issued = $owner->createToken((string) $row->name, $abilities);

        return response()->json(['data' => [
            'id' => (int) $issued->accessToken->id,
            'name' => (string) $row->name,
            'abilities' => $abilities,
            'token' => $issued->plainTextToken,
        ]]);
    }

    public function pendingActions(Request $request): JsonResponse
    {
        $scope = AgentScope::resolve($request->user());
        if ($scope === null) {
            return response()->json(['data' => [], 'meta' => ['total' => 0]]);
        }

        $perPage = Paging::limit((int) $request->query('per_page', '50'), 50, 100);
        $query = AgentAction::query()
            ->whereIn('organization_id', $scope->organizationIds)
            ->orderByDesc('id');

        if ($request->query('status') !== null) {
            $query->where('status', (string) $request->query('status'));
        } else {
            $query->whereIn('status', [
                AgentAction::STATUS_PENDING,
                AgentAction::STATUS_APPROVED,
                AgentAction::STATUS_EXECUTED,
                AgentAction::STATUS_FAILED,
                AgentAction::STATUS_REJECTED,
            ]);
        }

        $page = $query->paginate($perPage);

        return response()->json([
            'data' => $page->items(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function approve(Request $request, int $action): JsonResponse
    {
        $validated = $request->validate([
            'confirm_phrase' => ['nullable', 'string', 'max:32'],
        ]);

        $this->actions->approve($this->findAction($request, $action), $request->user(), $validated['confirm_phrase'] ?? null);

        return response()->json(['data' => ['status' => AgentAction::STATUS_APPROVED]]);
    }

    public function reject(Request $request, int $action): JsonResponse
    {
        $this->actions->reject($this->findAction($request, $action), $request->user());

        return response()->json(['data' => ['status' => AgentAction::STATUS_REJECTED]]);
    }

    private function findAction(Request $request, int $id): AgentAction
    {
        $scope = AgentScope::resolve($request->user());
        $action = AgentAction::query()->find($id);
        if ($action === null || $scope === null
            || ! in_array((int) $action->organization_id, $scope->organizationIds, true)) {
            throw new NotFoundError('AgentAction', (string) $id);
        }

        return $action;
    }

    private function findToken(Request $request, int $id): object
    {
        $scope = AgentScope::resolve($request->user());
        if ($scope === null) {
            throw new NotFoundError('PersonalAccessToken', (string) $id);
        }
        $userIds = DB::table('user_organization')
            ->whereIn('organization_id', $scope->organizationIds)
            ->pluck('user_id')
            ->all();

        $row = DB::table('personal_access_tokens')
            ->where('id', $id)
            ->whereIn('tokenable_id', $userIds)
            ->where('tokenable_type', User::class)
            ->where('abilities', 'like', '%agent:%')
            ->first();

        if ($row === null) {
            throw new NotFoundError('PersonalAccessToken', (string) $id);
        }

        return $row;
    }

    private function resolveOwner(Request $request, ?string $email): User
    {
        if ($email === null) {
            return User::query()->findOrFail((int) $request->user()->getAuthIdentifier());
        }
        $scope = AgentScope::resolve($request->user());
        $owner = User::query()->where('email', $email)->first();
        if ($owner === null || $scope === null
            || ! DB::table('user_organization')
                ->where('user_id', $owner->id)
                ->whereIn('organization_id', $scope->organizationIds)
                ->exists()) {
            throw new ValidationError(['email' => ['Пользователь не найден в ваших организациях.']]);
        }

        return $owner;
    }
}
