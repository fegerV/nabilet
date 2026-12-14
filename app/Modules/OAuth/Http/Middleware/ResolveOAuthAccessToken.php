<?php

declare(strict_types=1);

namespace Nabilet\Modules\OAuth\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;
use Nabilet\Modules\Core\Users\Models\User;
use Nabilet\Modules\Core\Users\Support\StaffRole;
use Nabilet\Modules\OAuth\Domain\OAuthScope;
use Nabilet\Modules\OAuth\Domain\ResourceIdentifier;
use Nabilet\Modules\OAuth\Support\OAuthIssuer;
use Nabilet\Modules\OAuth\Support\OAuthScopeService;
use Nabilet\Modules\OAuth\Support\OAuthTokenService;
use Symfony\Component\HttpFoundation\Response;

/**
 * Мост между OAuth access token и существующим MCP-стеком.
 *
 * Sanctum-токены НЕ трогаются: если Authorization не начинается с mcp_at_,
 * middleware прозрачно передаёт запрос дальше. Для OAuth-токена кладём
 * пользователя в guard `sanctum` и «текущий токен» с abilities — тогда все 43
 * инструменты и AgentCapabilities работают без изменений.
 */
final class ResolveOAuthAccessToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $header = (string) $request->header('Authorization', '');
        if (preg_match('/^Bearer\s+(.+)$/i', $header, $match) !== 1) {
            // Для CIMD-обнаружения MCP-клиент должен получить challenge с указанием
            // resource_metadata ещё ДО авторизации: без заголовка Authorization
            // отвечаем 401 с WWW-Authenticate (а не 403 от Sanctum).
            return $this->challenge('invalid_token', 'Bearer token required to access this MCP server.');
        }
        $token = trim($match[1]);
        if (! OAuthTokenService::isAccessToken($token)) {
            return $next($request);
        }

        if (! (bool) config('oauth.enabled', true)) {
            return $this->challenge('invalid_token', 'OAuth отключён на этой установке.');
        }

        $row = OAuthTokenService::resolve($token);
        if ($row === null
            || ! ResourceIdentifier::matches((string) $row->audience, OAuthIssuer::resource())) {
            return $this->challenge('invalid_token', 'Недействительный или истёкший OAuth-токен.');
        }

        /** @var User|null $user */
        $user = User::query()->find((int) $row->user_id);
        if ($user === null || ! StaffRole::isStaff($user)) {
            return $this->challenge('insufficient_scope', 'Токен выдан не администратору организации.');
        }

        // Sanctum PAT-обёртка нужна только как носитель abilities: тот же
        // AgentCapabilities::has()/tokenCan() продолжают работать без правки
        // всех 43 инструментов.
        $principal = new PersonalAccessToken([
            'abilities' => OAuthScopeService::capabilities((array) $row->scopes),
        ]);
        $user->withAccessToken($principal);
        Auth::guard('sanctum')->setUser($user);
        $request->attributes->set('oauth_access_token', $row);

        return $next($request);
    }

    private function challenge(string $error, string $description): Response
    {
        $header = sprintf(
            'Bearer resource_metadata="%s", scope="%s", error="%s", error_description="%s"',
            OAuthIssuer::protectedResourceMetadata(),
            OAuthScope::CHALLENGE,
            $error,
            str_replace('"', '', $description),
        );

        return response()->json([
            'error' => [
                'code' => $error === 'invalid_token' ? 'UNAUTHENTICATED' : 'INSUFFICIENT_SCOPE',
                'message' => $description,
                'details' => [],
            ],
        ], $error === 'invalid_token' ? 401 : 403)->withHeaders([
            'WWW-Authenticate' => $header,
        ]);
    }
}
