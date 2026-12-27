<?php

declare(strict_types=1);

namespace Nabilet\Modules\OAuth\Support;

use Nabilet\Core\Support\Sha256Hex;

use Illuminate\Support\Facades\DB;
use Nabilet\Modules\OAuth\Domain\Pkce;
use Nabilet\Modules\OAuth\Domain\ResourceIdentifier;
use Nabilet\Modules\OAuth\Models\OAuthAuthorizationCode;
use Nabilet\Modules\OAuth\Models\OAuthAuthorizationRequest;
use Nabilet\Modules\OAuth\Models\OAuthClient;
use Nabilet\Modules\OAuth\Models\OAuthConsent;

/** Одноразовые authorization codes и согласия. */
final class OAuthAuthorizationService
{
    public static function hash(string $code): string
    {
        return Sha256Hex::of($code);
    }

    public static function issueCode(
        OAuthClient $client,
        int $userId,
        array $scopes,
        string $redirectUri,
        string $resource,
        string $codeChallenge,
        ?string $state,
        ?string $requestNonce = null,
    ): string {
        $code = 'mcp_code_' . bin2hex(random_bytes(32));
        OAuthAuthorizationCode::query()->create([
            'code_hash' => self::hash($code),
            'client_id_hash' => (string) $client->client_id_hash,
            'client_id' => (string) $client->client_id,
            'user_id' => $userId,
            'scopes' => array_values($scopes),
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => Pkce::METHOD,
            'redirect_uri' => $redirectUri,
            'resource' => $resource,
            'state' => $state,
            'request_nonce_hash' => $requestNonce,
            'expires_at' => now()->addSeconds((int) config('oauth.authorization_code_ttl_seconds', 60)),
            'created_at' => now(),
        ]);

        return $code;
    }

    /**
     * Атомарно погашает код. Повторный обмен того же кода вернёт null.
     */
    public static function consumeCode(
        string $code,
        OAuthClient $client,
        string $redirectUri,
        string $codeVerifier,
        string $resource,
    ): ?OAuthAuthorizationCode {
        return self::consumeCodeDetailed($code, $client, $redirectUri, $codeVerifier, $resource)['row'];
    }

    /**
     * То же погашение кода, но с безопасной причиной отказа для журнала:
     * unknown_code | code_already_used | code_expired | redirect_uri_mismatch |
     * resource_mismatch | pkce_failed. Сам код/verifier/redirect в причину не
     * попадают.
     *
     * @return array{row: OAuthAuthorizationCode|null, reason: string}
     */
    public static function consumeCodeDetailed(
        string $code,
        OAuthClient $client,
        string $redirectUri,
        string $codeVerifier,
        string $resource,
    ): array {
        if (! str_starts_with($code, 'mcp_code_')) {
            return ['row' => null, 'reason' => 'unknown_code'];
        }

        /** @var array{row: OAuthAuthorizationCode|null, reason: string} $result */
        $result = DB::transaction(function () use ($code, $client, $redirectUri, $codeVerifier, $resource): array {
            /** @var OAuthAuthorizationCode|null $row */
            $row = OAuthAuthorizationCode::query()
                ->where('code_hash', self::hash($code))
                ->where('client_id_hash', (string) $client->client_id_hash)
                ->lockForUpdate()
                ->first();

            if ($row === null) {
                return ['row' => null, 'reason' => 'unknown_code'];
            }
            if ($row->used_at !== null) {
                return ['row' => null, 'reason' => 'code_already_used'];
            }
            if ($row->expires_at === null || $row->expires_at->lte(now())) {
                return ['row' => null, 'reason' => 'code_expired'];
            }
            if (! hash_equals((string) $row->redirect_uri, $redirectUri)) {
                return ['row' => null, 'reason' => 'redirect_uri_mismatch'];
            }
            if (! ResourceIdentifier::matches((string) $row->resource, $resource)) {
                return ['row' => null, 'reason' => 'resource_mismatch'];
            }
            if ((string) $row->code_challenge_method !== Pkce::METHOD
                || ! Pkce::verify($codeVerifier, (string) $row->code_challenge)) {
                return ['row' => null, 'reason' => 'pkce_failed'];
            }

            $claimed = OAuthAuthorizationCode::query()
                ->where('id', $row->id)
                ->whereNull('used_at')
                ->update(['used_at' => now()]);
            if ($claimed !== 1) {
                return ['row' => null, 'reason' => 'code_already_used'];
            }

            return ['row' => $row, 'reason' => 'ok'];
        });

        return $result;
    }

    /**
     * Создать серверную транзакцию согласия. Идентификатор — nonce (шифруется
     * в БД). Параметры больше не зависят от PHP-сессии.
     *
     * @param  array<string, mixed>  $params
     */
    public static function createRequest(string $nonce, array $params, ?string $sessionId): OAuthAuthorizationRequest
    {
        return OAuthAuthorizationRequest::query()->create([
            'nonce_hash' => self::hash($nonce),
            'client_id_hash' => (string) $params['client_id_hash'],
            'status' => OAuthAuthorizationRequest::STATUS_PENDING,
            'redirect_uri' => (string) $params['redirect_uri'],
            'code_challenge' => (string) $params['code_challenge'],
            'code_challenge_method' => Pkce::METHOD,
            'resource' => (string) $params['resource'],
            'scopes' => (array) $params['scopes'],
            'state' => $params['state'] ?? null,
            'session_id' => $sessionId,
            'expires_at' => now()->addSeconds((int) config('oauth.authorization_request_ttl_seconds', 600)),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @return OAuthAuthorizationRequest|null */
    public static function findRequest(string $nonce): ?OAuthAuthorizationRequest
    {
        if (! preg_match('/^[a-f0-9]{32}$/', $nonce)) {
            return null;
        }
        $request = OAuthAuthorizationRequest::query()
            ->where('nonce_hash', self::hash($nonce))
            ->first();

        if ($request === null) {
            return null;
        }
        // Терминальные статусы (код выпущен/обменян/отклонён) не переводим
        // в expired: истёкший TTL ожидания не отменяет уже завершённую
        // авторизацию. Иначе повторный GET/POST после TTL писал бы ложный
        // authorize.session_lost / request_expired.
        $terminal = [
            OAuthAuthorizationRequest::STATUS_CODE_ISSUED,
            OAuthAuthorizationRequest::STATUS_EXCHANGED,
            OAuthAuthorizationRequest::STATUS_DENIED,
            OAuthAuthorizationRequest::STATUS_EXPIRED,
        ];
        if ($request->expires_at !== null
            && $request->expires_at->lte(now())
            && ! in_array($request->status, $terminal, true)) {
            $request->forceFill(['status' => OAuthAuthorizationRequest::STATUS_EXPIRED, 'updated_at' => now()])->save();
        }

        return $request;
    }

    /**
     * Зафиксировать аутентификацию и перевести pending → authenticated.
     * Допускается повторный вызов (тот же пользователь) — идемпотентно.
     */
    public static function authenticateRequest(OAuthAuthorizationRequest $request, int $userId, ?string $sessionId): void
    {
        DB::transaction(function () use ($request, $userId, $sessionId): void {
            /** @var OAuthAuthorizationRequest|null $locked */
            $locked = OAuthAuthorizationRequest::query()
                ->where('id', $request->id)
                ->lockForUpdate()
                ->first();
            if ($locked === null) {
                return;
            }
            // Просроченная транзакция не воскрешается.
            if ($locked->expires_at !== null && $locked->expires_at->lt(now())) {
                if ($locked->status !== OAuthAuthorizationRequest::STATUS_EXPIRED) {
                    $locked->forceFill([
                        'status' => OAuthAuthorizationRequest::STATUS_EXPIRED,
                        'updated_at' => now(),
                    ])->save();
                }

                return;
            }
            // Завершённые транзакции нельзя переводить обратно в authenticated.
            if (in_array($locked->status, [
                OAuthAuthorizationRequest::STATUS_CODE_ISSUED,
                OAuthAuthorizationRequest::STATUS_EXCHANGED,
                OAuthAuthorizationRequest::STATUS_DENIED,
                OAuthAuthorizationRequest::STATUS_EXPIRED,
            ], true)) {
                return;
            }
            // Защита от подмены аккаунта: если пользователь уже зафиксирован,
            // он должен совпадать.
            if ($locked->user_id !== null && (int) $locked->user_id !== $userId) {
                return;
            }
            // Идемпотентность для повторного логина того же пользователя.
            if ($locked->status === OAuthAuthorizationRequest::STATUS_AUTHENTICATED) {
                $locked->forceFill([
                    'session_id' => $sessionId,
                    'updated_at' => now(),
                ])->save();

                return;
            }
            if ($locked->status !== OAuthAuthorizationRequest::STATUS_PENDING
                && $locked->status !== OAuthAuthorizationRequest::STATUS_APPROVED) {
                return;
            }

            $locked->forceFill([
                'user_id' => $userId,
                'session_id' => $sessionId,
                'status' => OAuthAuthorizationRequest::STATUS_AUTHENTICATED,
                'authenticated_at' => now(),
                'updated_at' => now(),
            ])->save();
        });
    }

    /**
     * Атомарно одобрить транзакцию и выпустить ровно один authorization code.
     *
     * Возвращает фактический исход под блокировкой:
     *   issued       — код выпущен (code + request);
     *   already      — код уже был выпущен/обменян (request), второй не создаётся;
     *   denied       — транзакция отклонена ранее (request);
     *   expired      — TTL истёк или статус expired (request);
     *   missing      — строки нет;
     *   mismatch     — пользователь не совпадает;
     *   invalid      — статус не допускает выпуск.
     *
     * @return array{outcome: string, request: OAuthAuthorizationRequest|null, code?: string}
     */
    public static function approveAndIssueCode(
        OAuthAuthorizationRequest $request,
        OAuthClient $client,
        int $userId,
        array $scopes,
    ): array {
        return DB::transaction(function () use ($request, $client, $userId, $scopes): array {
            /** @var OAuthAuthorizationRequest|null $locked */
            $locked = OAuthAuthorizationRequest::query()
                ->where('id', $request->id)
                ->lockForUpdate()
                ->first();
            if ($locked === null) {
                return ['outcome' => 'missing', 'request' => null];
            }
            // Терминальные статусы проверяются ДО TTL: повторный POST после
            // истечения TTL всё равно отвечает «код уже выпущен», а не
            // «сессия потеряна»; второй код не создаётся.
            if ($locked->status === OAuthAuthorizationRequest::STATUS_CODE_ISSUED
                || $locked->status === OAuthAuthorizationRequest::STATUS_EXCHANGED) {
                return ['outcome' => 'already', 'request' => $locked];
            }
            if ($locked->status === OAuthAuthorizationRequest::STATUS_DENIED) {
                return ['outcome' => 'denied', 'request' => $locked];
            }
            if ($locked->status === OAuthAuthorizationRequest::STATUS_EXPIRED) {
                return ['outcome' => 'expired', 'request' => $locked];
            }
            // TTL проверяется внутри блокировки.
            if ($locked->expires_at !== null && $locked->expires_at->lte(now())) {
                $locked->forceFill([
                    'status' => OAuthAuthorizationRequest::STATUS_EXPIRED,
                    'updated_at' => now(),
                ])->save();

                return ['outcome' => 'expired', 'request' => $locked];
            }
            // Допустимые исходные статусы: authenticated (после логина) и pending
            // (согласие уже есть — код выпускается сразу, без экрана согласия).
            if (! in_array($locked->status, [
                OAuthAuthorizationRequest::STATUS_PENDING,
                OAuthAuthorizationRequest::STATUS_AUTHENTICATED,
                OAuthAuthorizationRequest::STATUS_APPROVED,
            ], true)) {
                return ['outcome' => 'invalid', 'request' => $locked];
            }
            // Транзакция может быть ещё pending при уже существующем согласии:
            // user_id тогда присваивается сейчас. Если пользователь уже
            // зафиксирован — он должен совпадать (защита от подмены аккаунта).
            if ($locked->user_id !== null && (int) $locked->user_id !== $userId) {
                return ['outcome' => 'mismatch', 'request' => $locked];
            }

            $code = self::issueCode(
                $client,
                $userId,
                $scopes,
                (string) $locked->redirect_uri,
                (string) $locked->resource,
                (string) $locked->code_challenge,
                $locked->state,
                (string) $locked->nonce_hash,
            );

            $locked->forceFill([
                'user_id' => $userId,
                'status' => OAuthAuthorizationRequest::STATUS_CODE_ISSUED,
                'approved_at' => now(),
                'code_issued_at' => now(),
                'updated_at' => now(),
            ])->save();

            return ['outcome' => 'issued', 'request' => $locked, 'code' => $code];
        });
    }

    /**
     * Атомарно отклонить транзакцию под блокировкой строки.
     *
     * Возвращает фактический исход: denied — отказ применён; already_denied,
     * code_issued, exchanged, expired — состояние уже было терминальным
     * (например, параллельный approve успел выпустить код); missing — строки нет.
     *
     * @return array{outcome: string, request: OAuthAuthorizationRequest|null}
     */
    public static function denyRequest(OAuthAuthorizationRequest $request): array
    {
        return DB::transaction(function () use ($request): array {
            /** @var OAuthAuthorizationRequest|null $locked */
            $locked = OAuthAuthorizationRequest::query()
                ->where('id', $request->id)
                ->lockForUpdate()
                ->first();
            if ($locked === null) {
                return ['outcome' => 'missing', 'request' => null];
            }
            $status = (string) $locked->status;
            if ($status === OAuthAuthorizationRequest::STATUS_CODE_ISSUED
                || $status === OAuthAuthorizationRequest::STATUS_EXCHANGED) {
                return ['outcome' => 'code_issued', 'request' => $locked];
            }
            if ($status === OAuthAuthorizationRequest::STATUS_DENIED) {
                return ['outcome' => 'already_denied', 'request' => $locked];
            }
            if ($status === OAuthAuthorizationRequest::STATUS_EXPIRED) {
                return ['outcome' => 'expired', 'request' => $locked];
            }
            // TTL проверяется внутри блокировки: просроченный pending не
            // превращается в denied и не выдаёт ложный access_denied.
            if ($locked->expires_at !== null && $locked->expires_at->lte(now())) {
                $locked->forceFill([
                    'status' => OAuthAuthorizationRequest::STATUS_EXPIRED,
                    'updated_at' => now(),
                ])->save();

                return ['outcome' => 'expired', 'request' => $locked];
            }
            $locked->forceFill([
                'status' => OAuthAuthorizationRequest::STATUS_DENIED,
                'updated_at' => now(),
            ])->save();

            return ['outcome' => 'denied', 'request' => $locked];
        });
    }

    public static function markExchanged(OAuthAuthorizationRequest $request): void
    {
        DB::transaction(function () use ($request): void {
            /** @var OAuthAuthorizationRequest|null $locked */
            $locked = OAuthAuthorizationRequest::query()
                ->where('id', $request->id)
                ->lockForUpdate()
                ->first();
            if ($locked === null) {
                return;
            }
            if ($locked->status !== OAuthAuthorizationRequest::STATUS_CODE_ISSUED) {
                return;
            }
            $locked->forceFill([
                'status' => OAuthAuthorizationRequest::STATUS_EXCHANGED,
                'exchanged_at' => now(),
                'updated_at' => now(),
            ])->save();
        });
    }

    /** Просроченные pending-транзакции → expired (вызывается при каждом authorize). */
    public static function expireStale(): void
    {
        OAuthAuthorizationRequest::query()
            ->whereIn('status', [
                OAuthAuthorizationRequest::STATUS_PENDING,
                OAuthAuthorizationRequest::STATUS_AUTHENTICATED,
                OAuthAuthorizationRequest::STATUS_APPROVED,
            ])
            ->where('expires_at', '<', now())
            ->update(['status' => OAuthAuthorizationRequest::STATUS_EXPIRED, 'updated_at' => now()]);
    }

    public static function validConsent(int $userId, string $clientIdHash): ?OAuthConsent
    {
        /** @var OAuthConsent|null $consent */
        $consent = OAuthConsent::query()
            ->where('user_id', $userId)
            ->where('client_id_hash', $clientIdHash)
            ->where('expires_at', '>', now())
            ->first();

        return $consent;
    }

    public static function saveConsent(
        int $userId,
        OAuthClient $client,
        array $scopes,
        string $resource,
    ): OAuthConsent {
        /** @var OAuthConsent $consent */
        $consent = OAuthConsent::query()->updateOrCreate(
            ['user_id' => $userId, 'client_id_hash' => (string) $client->client_id_hash],
            [
                'client_id' => (string) $client->client_id,
                'scopes' => array_values($scopes),
                'resource' => $resource,
                'expires_at' => now()->addSeconds((int) config('oauth.consent_ttl_seconds', 30 * 86400)),
            ],
        );

        return $consent;
    }

    public static function revokeConsent(int $userId, string $clientIdHash): bool
    {
        OAuthConsent::query()
            ->where('user_id', $userId)
            ->where('client_id_hash', $clientIdHash)
            ->delete();
        OAuthTokenService::revokeAllForUser($userId, $clientIdHash);

        return true;
    }
}
