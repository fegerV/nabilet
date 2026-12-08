<?php

declare(strict_types=1);

namespace Nabilet\Modules\OAuth\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Contracts\View\View;
use Illuminate\Routing\Controller;
use Nabilet\Modules\Core\Users\Models\User;
use Nabilet\Modules\Core\Users\Services\UserService;
use Nabilet\Modules\Core\Users\Support\StaffRole;
use Nabilet\Modules\OAuth\Domain\OAuthScope;
use Nabilet\Modules\OAuth\Domain\Pkce;
use Nabilet\Modules\OAuth\Domain\RedirectUri;
use Nabilet\Modules\OAuth\Domain\ResourceIdentifier;
use Nabilet\Modules\OAuth\Models\OAuthClient;
use Nabilet\Modules\OAuth\Support\OAuthAuditService;
use Nabilet\Modules\OAuth\Support\OAuthAuthorizationService;
use Nabilet\Modules\OAuth\Support\OAuthClientResolver;
use Nabilet\Modules\OAuth\Support\OAuthIssuer;
use Nabilet\Modules\OAuth\Support\OAuthScopeService;

/**
 * GET /oauth/authorize и POST /oauth/authorize — экран входа и согласия.
 *
 * У админки нет cookie-сессии: SPA хранит Bearer-токен в localStorage. Поэтому
 * OAuth-авторизация использует отдельный, узкий web-session маркер subject —
 * он НЕ авторизует админку и живёт только внутри этого потока согласия.
 */
final class OAuthAuthorizeController extends Controller
{
    public function __construct(private readonly UserService $users) {}

    public function show(Request $request): View|RedirectResponse
    {
        if (! (bool) config('oauth.enabled', true)) {
            return $this->errorPage('OAuth отключён на этой установке.');
        }

        $nonce = trim((string) $request->query('nonce', ''));
        if ($nonce !== '') {
            $params = $this->pending($nonce);
            if ($params === null) {
                // nonce есть, а сохранённого запроса нет: это потерянная сессия,
                // а НЕ «неизвестный клиент». Повторная валидация параметров
                // после логина давала именно это неверное сообщение.
                OAuthAuditService::record('authorize.session_lost', null, null, [
                    'error' => 'pending_request_missing',
                ], $request);

                return $this->errorPage(
                    'Сессия авторизации истекла или потеряна. Начните подключение заново из ChatGPT.',
                );
            }
        } else {
            $params = $this->validateRequest($request);
            if ($params instanceof View) {
                return $params;
            }
            $nonce = bin2hex(random_bytes(16));
            $request->session()->put('oauth.pending.' . $nonce, $params);
        }

        /** @var OAuthClient $client */
        $client = OAuthClient::query()->where('client_id_hash', $params['client_id_hash'])->firstOrFail();
        $subject = $this->subject($request, $nonce);

        if ($subject === null) {
            return view('oauth::login', [
                'nonce' => $nonce,
                'client' => $client,
                'scopes' => OAuthScopeService::labels($params['scopes']),
            ]);
        }

        $consent = OAuthAuthorizationService::validConsent((int) $subject->id, (string) $client->client_id_hash);
        $already = $consent !== null
            && array_diff($params['scopes'], (array) $consent->scopes) === []
            && ResourceIdentifier::matches((string) $consent->resource, $params['resource']);

        if ($already) {
            return $this->issueAndRedirect($request, $client, $subject, $params);
        }

        return view('oauth::authorize', [
            'nonce' => $nonce,
            'client' => $client,
            'scopes' => OAuthScopeService::labels($params['scopes']),
            'resource' => $params['resource'],
        ]);
    }

    public function login(Request $request): View|RedirectResponse
    {
        $nonce = (string) $request->input('nonce', '');
        $params = $this->pending($nonce);
        if ($params === null) {
            return $this->expiredRequest($request);
        }

        $credentials = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
        ]);

        $user = $this->users->authenticate((string) $credentials['email'], (string) $credentials['password']);
        if ($user === null || ! StaffRole::isStaff($user)) {
            OAuthAuditService::record('authorize.login_failed', null, $params['client_id_hash'], [
                'error' => 'invalid_credentials',
            ], $request);

            return back()->with('oauth_error', 'Неверные данные или у пользователя нет прав администратора.');
        }

        $request->session()->regenerate();
        $request->session()->put('oauth.subject_user_id', (int) $user->id);
        $request->session()->put('oauth.subject_nonce', $nonce);
        OAuthAuditService::record('authorize.login', (int) $user->id, $params['client_id_hash'], [
            'result' => 'ok',
        ], $request);

        return redirect('/oauth/authorize?nonce=' . urlencode($nonce));
    }

    public function decide(Request $request): View|RedirectResponse
    {
        $nonce = (string) $request->input('nonce', '');
        $params = $this->pending($nonce);
        if ($params === null) {
            return $this->expiredRequest($request);
        }
        $request->session()->forget('oauth.pending.' . $nonce);

        $subject = $this->subject($request, $nonce);
        $client = OAuthClient::query()->where('client_id_hash', $params['client_id_hash'])->firstOrFail();
        if ($subject === null) {
            return $this->redirectError($params, 'login_required', 'Authentication required.');
        }

        if ($request->input('decision') !== 'approve') {
            OAuthAuditService::record('authorize.denied', (int) $subject->id, (string) $client->client_id_hash, [
                'result' => 'access_denied',
            ], $request);

            return $this->redirectError($params, 'access_denied', 'Access denied by the user.');
        }

        // Повторная проверка потолка прав на шаге подтверждения.
        $scopes = OAuthScopeService::allowedFor($subject, $params['scopes']);
        if ($scopes === []) {
            return $this->redirectError($params, 'invalid_scope', 'No permitted scopes.');
        }
        OAuthAuthorizationService::saveConsent((int) $subject->id, $client, $scopes, $params['resource']);
        OAuthAuditService::record('authorize.approved', (int) $subject->id, (string) $client->client_id_hash, [
            'scopes' => implode(' ', $scopes), 'resource' => $params['resource'], 'result' => 'ok',
        ], $request);

        return $this->issueAndRedirect($request, $client, $subject, array_merge($params, ['scopes' => $scopes]));
    }

    /** @return array<string, mixed>|View */
    private function validateRequest(Request $request): array|View
    {
        $clientId = trim((string) $request->query('client_id', ''));
        if ($clientId === '') {
            OAuthAuditService::record('authorize.client_failed', null, null, [
                'error' => 'missing_client_id',
            ], $request);

            return $this->errorPage('Не указан client_id.');
        }
        $client = OAuthClientResolver::resolve($clientId);
        if ($client === null) {
            OAuthAuditService::record('authorize.client_failed', null, OAuthClientResolver::hash($clientId), [
                'error' => 'unknown_client',
            ], $request);

            return $this->errorPage('Неизвестный OAuth-клиент.');
        }

        $redirectUri = trim((string) $request->query('redirect_uri', ''));
        if (! RedirectUri::wellFormed($redirectUri)
            || ! RedirectUri::isRegistered($redirectUri, (array) $client->redirect_uris)) {
            OAuthAuditService::record('authorize.invalid_redirect', null, (string) $client->client_id_hash, [
                'error' => 'invalid_redirect_uri',
            ], $request);

            return $this->errorPage('Недопустимый redirect_uri для этого клиента.');
        }

        if ((string) $request->query('response_type', '') !== 'code') {
            OAuthAuditService::record('authorize.invalid_request', null, (string) $client->client_id_hash, [
                'error' => 'unsupported_response_type',
            ], $request);

            return $this->errorPage('Поддерживается только response_type=code.');
        }

        $challenge = trim((string) $request->query('code_challenge', ''));
        if ((string) $request->query('code_challenge_method', '') !== Pkce::METHOD
            || ! Pkce::challengeIsValid($challenge)) {
            OAuthAuditService::record('authorize.invalid_request', null, (string) $client->client_id_hash, [
                'error' => 'pkce_s256_required',
            ], $request);

            return $this->errorPage('Требуется PKCE S256 с корректным code_challenge.');
        }

        $resource = trim((string) $request->query('resource', ''));
        if (! ResourceIdentifier::matches($resource, OAuthIssuer::resource())) {
            OAuthAuditService::record('authorize.invalid_request', null, (string) $client->client_id_hash, [
                'error' => 'invalid_resource',
            ], $request);

            return $this->errorPage('Некорректный параметр resource.');
        }

        $scopes = OAuthScope::parse((string) $request->query('scope', OAuthScope::CHALLENGE));
        if ($scopes === []) {
            OAuthAuditService::record('authorize.invalid_request', null, (string) $client->client_id_hash, [
                'error' => 'invalid_scope',
            ], $request);

            return $this->errorPage('Не запрошено ни одного известного scope.');
        }

        return [
            'client_id_hash' => (string) $client->client_id_hash,
            'redirect_uri' => $redirectUri,
            'code_challenge' => $challenge,
            'resource' => (string) OAuthIssuer::resource(),
            'scopes' => $scopes,
            'state' => $request->query('state') === null ? null : mb_substr((string) $request->query('state'), 0, 512),
        ];
    }

    /** @param array<string, mixed> $params */
    private function issueAndRedirect(Request $request, OAuthClient $client, User $subject, array $params): RedirectResponse
    {
        $code = OAuthAuthorizationService::issueCode(
            $client,
            (int) $subject->id,
            (array) $params['scopes'],
            (string) $params['redirect_uri'],
            (string) $params['resource'],
            (string) $params['code_challenge'],
            $params['state'] === null ? null : (string) $params['state'],
        );
        $request->session()->forget('oauth.pending.' . (string) $request->input('nonce', ''));

        return redirect($this->withQuery((string) $params['redirect_uri'], [
            'code' => $code,
            'state' => $params['state'],
            'iss' => OAuthIssuer::issuer(),
        ]));
    }

    /** @param array<string, mixed> $params */
    private function redirectError(array $params, string $error, string $description): RedirectResponse
    {
        return redirect($this->withQuery((string) $params['redirect_uri'], [
            'error' => $error,
            'error_description' => $description,
            'state' => $params['state'],
            'iss' => OAuthIssuer::issuer(),
        ]));
    }

    /**
     * @param  array<string, string|null>  $query
     */
    private function withQuery(string $uri, array $query): string
    {
        $parts = parse_url($uri);
        $existing = [];
        if (is_array($parts) && isset($parts['query'])) {
            parse_str((string) $parts['query'], $existing);
        }
        foreach ($query as $key => $value) {
            if ($value !== null) {
                $existing[$key] = $value;
            }
        }
        $queryString = http_build_query($existing, '', '&', PHP_QUERY_RFC3986);

        if (! is_array($parts)) {
            return $uri . '?' . $queryString;
        }
        $base = (isset($parts['scheme']) ? (string) $parts['scheme'] . '://' : '')
            . (string) ($parts['host'] ?? '')
            . (isset($parts['port']) ? ':' . (int) $parts['port'] : '')
            . (string) ($parts['path'] ?? '');

        return $base . '?' . $queryString . (isset($parts['fragment']) ? '#' . $parts['fragment'] : '');
    }

    /** @return array<string, mixed>|null */
    private function pending(string $nonce): ?array
    {
        if ($nonce === '' || preg_match('/^[a-f0-9]{32}$/', $nonce) !== 1) {
            return null;
        }
        $value = request()->session()->get('oauth.pending.' . $nonce);

        return is_array($value) ? $value : null;
    }

    private function subject(Request $request, string $nonce): ?User
    {
        $id = $request->session()->get('oauth.subject_user_id');
        if ($request->session()->get('oauth.subject_nonce') !== $nonce || ! is_numeric($id)) {
            return null;
        }

        /** @var User|null $user */
        $user = User::query()->find((int) $id);

        return $user !== null && StaffRole::isStaff($user) ? $user : null;
    }

    private function expiredRequest(Request $request): View
    {
        OAuthAuditService::record('authorize.session_lost', null, null, [
            'error' => 'pending_request_missing',
        ], $request);

        return $this->errorPage('Сессия авторизации истекла или потеряна. Начните подключение заново из вашего MCP-клиента.');
    }

    private function errorPage(string $message): View
    {
        // RFC 9207: iss должен присутствовать и в error-ответах. Когда
        // redirect_uri непригоден (неизвестный клиент/подмена), безопасно
        // показывать страницу — но iss всё равно объявляем явно.
        return view('oauth::error', [
            'message' => $message,
            'iss' => OAuthIssuer::issuer(),
        ]);
    }
}
