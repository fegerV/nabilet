<?php

declare(strict_types=1);

namespace Nabilet\Modules\OAuth\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Contracts\View\View;
use Illuminate\Routing\Controller;
use Nabilet\Core\Support\Sha256Hex;
use Nabilet\Modules\Core\Users\Models\User;
use Nabilet\Modules\Core\Users\Services\UserService;
use Nabilet\Modules\Core\Users\Support\StaffRole;
use Nabilet\Modules\OAuth\Domain\OAuthScope;
use Nabilet\Modules\OAuth\Domain\Pkce;
use Nabilet\Modules\OAuth\Domain\RedirectUri;
use Nabilet\Modules\OAuth\Domain\ResourceIdentifier;
use Nabilet\Modules\OAuth\Models\OAuthAuthorizationRequest;
use Nabilet\Modules\OAuth\Models\OAuthClient;
use Nabilet\Modules\OAuth\Support\OAuthAuditService;
use Nabilet\Modules\OAuth\Support\OAuthAuthorizationService;
use Nabilet\Modules\OAuth\Support\OAuthClientResolver;
use Nabilet\Modules\OAuth\Support\OAuthIssuer;
use Nabilet\Modules\OAuth\Support\OAuthScopeService;

/**
 * GET /oauth/authorize и POST /oauth/authorize — экран входа и согласия.
 *
 * Параметры запроса хранятся в СЕРВЕРНОЙ транзакции (`oauth_authorization_requests`),
 * а не в PHP-сессии: повторный GET/POST с тем же nonce (двойной клик,
 * обновление страницы, ретрай клиента) больше не теряет контекст.
 *
 * Статусы транзакции: pending → authenticated → code_issued → exchanged/denied/expired.
 * Код выпускается атомарно ровно один раз на транзакцию.
 */
final class OAuthAuthorizeController extends Controller
{
    private const ATTR_COOP = 'security.cross_origin_opener_policy';
    private const ATTR_FORM_ACTION = 'security.form_action_origins';

    public function __construct(private readonly UserService $users) {}

    public function show(Request $request): \Illuminate\Http\Response|RedirectResponse
    {
        $this->prepareBrowserFlow($request);

        if (! (bool) config('oauth.enabled', true)) {
            return $this->errorPage('OAuth отключён на этой установке.');
        }

        OAuthAuthorizationService::expireStale();

        $nonce = trim((string) $request->query('nonce', ''));
        if ($nonce !== '') {
            $tx = OAuthAuthorizationService::findRequest($nonce);
            if ($tx === null || $tx->status === OAuthAuthorizationRequest::STATUS_EXPIRED) {
                return $this->lostRequest($request, $nonce, $tx);
            }
            if (in_array($tx->status, [
                OAuthAuthorizationRequest::STATUS_CODE_ISSUED,
                OAuthAuthorizationRequest::STATUS_EXCHANGED,
                OAuthAuthorizationRequest::STATUS_DENIED,
            ], true)) {
                return $this->completedPage($tx);
            }
            $params = self::paramsFromRequest($tx);
        } else {
            $params = $this->validateRequest($request);
            if ($params instanceof \Illuminate\Http\Response) {
                return $params;
            }
            $nonce = bin2hex(random_bytes(16));
            $tx = OAuthAuthorizationService::createRequest($nonce, $params, $request->session()->getId());
            OAuthAuditService::record('authorize.started', null, (string) $params['client_id_hash'], [
                'transaction_id' => self::transactionId($nonce),
                'scopes' => implode(' ', $params['scopes']),
                'resource' => $params['resource'],
            ], $request);
        }

        /** @var OAuthClient $client */
        $client = OAuthClient::query()->where('client_id_hash', $tx->client_id_hash)->firstOrFail();

        // Chrome проверяет `form-action` исходной страницы и на redirect
        // после отправки формы. После входа с уже сохранённым согласием
        // цепочка такая: POST /oauth/authorize/login → 303 → GET
        // /oauth/authorize?nonce → 303 → callback клиента. Origin обязан быть
        // разрешён уже на странице входа, иначе Chrome блокирует переход и
        // кнопка «Входим…» остаётся навсегда. Разрешаем ровно проверенный
        // origin redirect_uri этого клиента (redirect_uri сверен выше), не
        // ослабляя остальные страницы и не трогая глобальный CSP.
        $origin = self::originOf((string) $tx->redirect_uri);
        if ($origin !== null) {
            $request->attributes->set(self::ATTR_FORM_ACTION, [$origin]);
        }

        $subject = $this->subject($request, $nonce);

        if ($subject === null) {
            return $this->page(view('oauth::login', [
                'nonce' => $nonce,
                'client' => $client,
                'scopes' => OAuthScopeService::labels($tx->scopes),
            ]));
        }

        $consent = OAuthAuthorizationService::validConsent((int) $subject->id, (string) $client->client_id_hash);
        $already = $consent !== null
            && array_diff((array) $tx->scopes, (array) $consent->scopes) === []
            && ResourceIdentifier::matches((string) $consent->resource, (string) $tx->resource);

        if ($already) {
            return $this->issueAndRedirect($request, $client, $subject, $tx);
        }

        // Chrome проверяет `form-action` исходной страницы и на redirect
        // после отправки формы (см. show()). Origin уже выставлен для всей
        // страницы согласия.
        OAuthAuditService::record('authorize.consent_shown', (int) $subject->id, (string) $client->client_id_hash, [
            'transaction_id' => self::transactionId($nonce),
        ], $request);

        return $this->page(view('oauth::authorize', [
            'nonce' => $nonce,
            'client' => $client,
            'scopes' => OAuthScopeService::labels($tx->scopes),
            'resource' => $tx->resource,
        ]));
    }

    public function login(Request $request): \Illuminate\Http\Response|RedirectResponse
    {
        $this->prepareBrowserFlow($request);

        $nonce = (string) $request->input('nonce', '');
        $tx = OAuthAuthorizationService::findRequest($nonce);
        if ($tx === null || $tx->status === OAuthAuthorizationRequest::STATUS_EXPIRED) {
            return $this->lostRequest($request, $nonce, $tx);
        }
        if (in_array($tx->status, [
            OAuthAuthorizationRequest::STATUS_CODE_ISSUED,
            OAuthAuthorizationRequest::STATUS_EXCHANGED,
            OAuthAuthorizationRequest::STATUS_DENIED,
        ], true)) {
            return $this->completedPage($tx);
        }

        $credentials = \Illuminate\Support\Facades\Validator::make($request->only(['email', 'password']), [
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
        ]);
        if ($credentials->fails()) {
            OAuthAuditService::record('authorize.login_failed', null, $tx->client_id_hash, [
                'error' => 'invalid_request',
                'transaction_id' => self::transactionId($nonce),
            ], $request);

            return $this->redirectNoStore($this->authorizeUrl($nonce))
                ->with('oauth_error', 'Укажите e-mail и пароль администратора.');
        }
        /** @var array{email:string, password:string} $validated */
        $validated = $credentials->validated();

        $user = $this->users->authenticate((string) $validated['email'], (string) $validated['password']);
        if ($user === null || ! StaffRole::isStaff($user)) {
            OAuthAuditService::record('authorize.login_failed', null, $tx->client_id_hash, [
                'error' => 'invalid_credentials',
                'transaction_id' => self::transactionId($nonce),
            ], $request);

            // Явный адрес с nonce вместо back(): Referer может отсутствовать
            // (попап/приватный режим), и тогда пользователь терял контекст
            // авторизации вместо повторного показа формы входа.
            return $this->redirectNoStore($this->authorizeUrl($nonce))
                ->with('oauth_error', 'Неверные данные или у пользователя нет прав администратора.');
        }

        $request->session()->regenerate();
        $request->session()->put('oauth.subject_user_id', (int) $user->id);
        $request->session()->put('oauth.subject_nonce', $nonce);
        OAuthAuthorizationService::authenticateRequest($tx, (int) $user->id, $request->session()->getId());
        OAuthAuditService::record('authorize.login', (int) $user->id, $tx->client_id_hash, [
            'result' => 'ok',
            'transaction_id' => self::transactionId($nonce),
        ], $request);

        return $this->redirectNoStore($this->authorizeUrl($nonce));
    }

    private function authorizeUrl(string $nonce): string
    {
        return rtrim((string) config('app.url', ''), '/') . '/oauth/authorize?nonce=' . urlencode($nonce);
    }

    public function decide(Request $request): \Illuminate\Http\Response|RedirectResponse
    {
        $this->prepareBrowserFlow($request);

        $nonce = (string) $request->input('nonce', '');
        $tx = OAuthAuthorizationService::findRequest($nonce);
        if ($tx === null || $tx->status === OAuthAuthorizationRequest::STATUS_EXPIRED) {
            return $this->lostRequest($request, $nonce, $tx);
        }

        $client = OAuthClient::query()->where('client_id_hash', $tx->client_id_hash)->firstOrFail();

        // Завершённую авторизацию повторный POST не разрушает и не меняет:
        // код не выдаётся второй раз, deny не перезаписывает решение.
        // Проверка ДО сессии: повторная отправка формы (двойной клик, кнопка
        // «Назад», ретрай) не должна уводить на callback с ложной ошибкой
        // login_required, даже если PHP-сессия уже потеряна.
        if (in_array($tx->status, [
            OAuthAuthorizationRequest::STATUS_CODE_ISSUED,
            OAuthAuthorizationRequest::STATUS_EXCHANGED,
        ], true)) {
            if ($request->input('decision') === 'approve') {
                OAuthAuditService::record('authorize.repeated', $tx->user_id !== null ? (int) $tx->user_id : null, (string) $client->client_id_hash, [
                    'result' => 'already_issued',
                    'transaction_id' => self::transactionId($nonce),
                ], $request);
            }

            return $this->completedPage($tx);
        }
        if ($tx->status === OAuthAuthorizationRequest::STATUS_DENIED) {
            return $this->completedPage($tx);
        }

        $subject = $this->subject($request, $nonce);
        if ($subject === null) {
            return $this->redirectError(self::paramsFromRequest($tx), 'login_required', 'Authentication required.');
        }

        if ($request->input('decision') !== 'approve') {
            $result = OAuthAuthorizationService::denyRequest($tx);
            $outcome = $result['outcome'];
            if ($outcome === 'denied') {
                OAuthAuditService::record('authorize.denied', (int) $subject->id, (string) $client->client_id_hash, [
                    'result' => 'access_denied',
                    'transaction_id' => self::transactionId($nonce),
                ], $request);

                return $this->redirectError(self::paramsFromRequest($tx), 'access_denied', 'Access denied by the user.');
            }
            if ($outcome === 'expired') {
                return $this->lostRequest($request, $nonce, $result['request']);
            }
            if ($outcome === 'missing' || $result['request'] === null) {
                return $this->lostRequest($request, $nonce, null);
            }
            // Параллельный approve уже выпустил код или транзакция уже
            // завершена: нельзя отправлять клиенту ложный access_denied.
            return $this->completedPage($result['request']);
        }

        // Повторная проверка потолка прав на шаге подтверждения.
        $scopes = OAuthScopeService::allowedFor($subject, (array) $tx->scopes);
        if ($scopes === []) {
            return $this->redirectError(self::paramsFromRequest($tx), 'invalid_scope', 'No permitted scopes.');
        }

        $issued = OAuthAuthorizationService::approveAndIssueCode($tx, $client, (int) $subject->id, $scopes);
        if ($issued['outcome'] !== 'issued') {
            return $this->approvalFailure($request, $nonce, $issued['outcome'], $issued['request']);
        }

        OAuthAuthorizationService::saveConsent((int) $subject->id, $client, $scopes, (string) $tx->resource);
        OAuthAuditService::record('authorize.approved', (int) $subject->id, (string) $client->client_id_hash, [
            'scopes' => implode(' ', $scopes), 'resource' => $tx->resource, 'result' => 'ok',
            'transaction_id' => self::transactionId($nonce),
        ], $request);
        OAuthAuditService::record('authorize.code_issued', (int) $subject->id, (string) $client->client_id_hash, [
            'transaction_id' => self::transactionId($nonce),
        ], $request);

        return $this->redirectWithCode($request, $client, $subject, $tx, (string) $issued['code']);
    }

    /**
     * Ответ на фактический исход approveAndIssueCode: expired, denied, missing,
     * already (code_issued/exchanged) различаются и не дают ложных сообщений.
     */
    private function approvalFailure(
        Request $request,
        string $nonce,
        string $outcome,
        ?OAuthAuthorizationRequest $tx,
    ): \Illuminate\Http\Response {
        if ($outcome === 'expired') {
            return $this->lostRequest($request, $nonce, $tx);
        }
        if ($outcome === 'missing') {
            return $this->lostRequest($request, $nonce, null);
        }
        if ($outcome === 'denied' && $tx !== null) {
            return $this->completedPage($tx);
        }
        if ($outcome === 'already' && $tx !== null) {
            OAuthAuditService::record('authorize.repeated', $tx->user_id !== null ? (int) $tx->user_id : null, (string) $tx->client_id_hash, [
                'result' => 'already_issued',
                'transaction_id' => self::transactionId($nonce),
            ], $request);

            return $this->completedPage($tx);
        }

        return $this->errorPage('Состояние запроса авторизации изменилось. Начните подключение заново.');
    }

    /** @return array<string, mixed>|\Illuminate\Http\Response */
    private function validateRequest(Request $request): array|\Illuminate\Http\Response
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
        OAuthAuditService::record('authorize.client_resolved', null, (string) $client->client_id_hash, [
            'result' => 'ok',
        ], $request);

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
            'state' => $request->query('state') === null ? null : (string) $request->query('state'),
        ];
    }

    private function issueAndRedirect(Request $request, OAuthClient $client, User $subject, OAuthAuthorizationRequest $tx): \Illuminate\Http\Response|RedirectResponse
    {
        $scopes = (array) $tx->scopes;
        $issued = OAuthAuthorizationService::approveAndIssueCode($tx, $client, (int) $subject->id, $scopes);
        $nonce = self::currentNonce($request);
        if ($issued['outcome'] !== 'issued') {
            return $this->approvalFailure($request, $nonce, $issued['outcome'], $issued['request']);
        }
        OAuthAuditService::record('authorize.approved', (int) $subject->id, (string) $client->client_id_hash, [
            'scopes' => implode(' ', $scopes), 'resource' => $tx->resource, 'result' => 'ok',
            'transaction_id' => self::transactionId($nonce),
        ], $request);
        OAuthAuditService::record('authorize.code_issued', (int) $subject->id, (string) $client->client_id_hash, [
            'transaction_id' => self::transactionId($nonce),
        ], $request);

        return $this->redirectWithCode($request, $client, $subject, $tx, (string) $issued['code']);
    }

    private function redirectWithCode(Request $request, OAuthClient $client, User $subject, OAuthAuthorizationRequest $tx, string $code): RedirectResponse
    {
        $redirect = $this->redirectNoStore($this->withQuery((string) $tx->redirect_uri, [
            'code' => $code,
            'state' => $tx->state,
            'iss' => OAuthIssuer::issuer(),
        ]));
        OAuthAuditService::record('authorize.redirect_sent', (int) $subject->id, (string) $client->client_id_hash, [
            'transaction_id' => self::transactionId(self::currentNonce($request)),
        ], $request);

        return $redirect;
    }

    private static function currentNonce(Request $request): string
    {
        return (string) ($request->input('nonce') ?: $request->query('nonce', ''));
    }

    /** @param array<string, mixed> $params */
    private function redirectError(array $params, string $error, string $description): RedirectResponse
    {
        return $this->redirectNoStore($this->withQuery((string) $params['redirect_uri'], [
            'error' => $error,
            'error_description' => $description,
            'state' => $params['state'],
            'iss' => OAuthIssuer::issuer(),
        ]));
    }

    /**
     * POST-ответы OAuth уводят браузер на callback методом 303 See Other
     * (RFC 9700): следующий запрос всегда GET, тело формы не переигрывается,
     * ответ не кешируется промежуточными прокси.
     */
    private function redirectNoStore(string $url): RedirectResponse
    {
        return redirect()->away($url, 303)->withHeaders([
            'Cache-Control' => 'no-store',
            'Pragma' => 'no-cache',
        ]);
    }

    /**
     * OAuth-страницы открываются из окна MCP-клиента: не разрываем opener
     * (иначе popup-поток ChatGPT теряет связь с родительским окном).
     */
    private function prepareBrowserFlow(Request $request): void
    {
        $request->attributes->set(self::ATTR_COOP, 'unsafe-none');
    }

    /** Origin из уже проверенного redirect_uri: scheme://host[:port]. */
    private static function originOf(string $uri): ?string
    {
        $parts = parse_url($uri);
        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }
        $scheme = strtolower((string) $parts['scheme']);
        $host = strtolower((string) $parts['host']);
        if (str_contains($host, ':') && ! str_starts_with($host, '[')) {
            $host = '[' . $host . ']';
        }

        return $scheme . '://' . $host . (isset($parts['port']) ? ':' . (int) $parts['port'] : '');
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

    /** @return array<string, mixed> */
    private static function paramsFromRequest(OAuthAuthorizationRequest $tx): array
    {
        return [
            'client_id_hash' => (string) $tx->client_id_hash,
            'redirect_uri' => (string) $tx->redirect_uri,
            'code_challenge' => (string) $tx->code_challenge,
            'resource' => (string) $tx->resource,
            'scopes' => (array) $tx->scopes,
            'state' => $tx->state,
        ];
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

    /**
     * Потерянная/истёкшая транзакция: различаем отсутствие pending-запроса
     * (pending_request_missing) и истёкший TTL (request_expired), сохраняя
     * контекст клиента/пользователя для аудита.
     */
    private function lostRequest(Request $request, string $nonce, ?OAuthAuthorizationRequest $tx): \Illuminate\Http\Response
    {
        if ($tx !== null && $tx->status === OAuthAuthorizationRequest::STATUS_EXPIRED) {
            OAuthAuditService::record('authorize.session_lost', $tx->user_id !== null ? (int) $tx->user_id : null, $tx->client_id_hash, [
                'error' => 'request_expired',
                'transaction_id' => self::transactionId($nonce),
            ], $request);

            return $this->errorPage('Время ожидания подтверждения истекло. Начните подключение заново из вашего MCP-клиента.');
        }

        OAuthAuditService::record('authorize.session_lost', null, null, [
            'error' => 'pending_request_missing',
            'transaction_id' => self::transactionId($nonce),
        ], $request);

        return $this->errorPage('Сессия авторизации истекла или потеряна. Начните подключение заново из вашего MCP-клиента.');
    }

    /**
     * Страница для уже завершённой транзакции: без редиректа с ложной
     * OAuth-ошибкой и без повторной выдачи кода.
     */
    private function completedPage(OAuthAuthorizationRequest $tx): \Illuminate\Http\Response
    {
        $denied = $tx->status === OAuthAuthorizationRequest::STATUS_DENIED;

        return $this->errorPage(
            $denied
                ? 'Доступ отклонён. Вернитесь в ChatGPT и повторите подключение.'
                : 'Запрос авторизации уже обработан. Вернитесь в ChatGPT и продолжите подключение.',
            $denied ? 'Доступ отклонён' : 'Подключение уже завершено',
            'Если ChatGPT не завершил подключение, запустите его заново из ChatGPT — это создаст новую авторизацию.',
        );
    }

    private function errorPage(string $message, ?string $title = null, ?string $hint = null): \Illuminate\Http\Response
    {
        return $this->page(view('oauth::error', [
            'message' => $message,
            'title' => $title ?? 'Авторизация невозможна',
            'hint' => $hint,
            'iss' => OAuthIssuer::issuer(),
        ]));
    }

    /** Страницы согласия не должны кешироваться ни прокси, ни браузером. */
    private function page(View $view): \Illuminate\Http\Response
    {
        return response($view)->withHeaders([
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
            'Pragma' => 'no-cache',
        ]);
    }

    /**
     * Единый безопасный идентификатор транзакции для журнала: не префикс
     * сырого nonce, а короткий хэш. По нему нельзя восстановить nonce, но
     * можно связать события одной попытки.
     */
    private static function transactionId(string $nonce): string
    {
        return $nonce === '' ? '' : substr(Sha256Hex::of($nonce), 0, 16);
    }
}




