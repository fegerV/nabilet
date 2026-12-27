<?php

declare(strict_types=1);

namespace Nabilet\Modules\OAuth\Support;

use Nabilet\Core\Support\Sha256Hex;

use Illuminate\Support\Facades\DB;
use Nabilet\Modules\OAuth\Models\OAuthAccessToken;

/**
 * Выдача, проверка, ротация и отзыв OAuth-токенов.
 *
 * Открытый токен существует только в памяти запроса: в БД уходит sha256.
 * Ротация refresh token аннулирует ПРЕДЫДУЩУЮ пару и создаёт новую —
 * повторный обмен старым refresh не даёт новый доступ.
 */
final class OAuthTokenService
{
    public static function hash(string $token): string
    {
        return Sha256Hex::of($token);
    }

    public static function generate(string $prefix): string
    {
        return $prefix . bin2hex(random_bytes(32));
    }

    public static function isAccessToken(string $token): bool
    {
        return str_starts_with($token, (string) config('oauth.access_token_prefix', 'mcp_at_'));
    }

    public static function isRefreshToken(string $token): bool
    {
        return str_starts_with($token, (string) config('oauth.refresh_token_prefix', 'mcp_rt_'));
    }

    /**
     * @param  list<string>  $scopes
     * @return array{access_token: string, refresh_token: string|null, token_type: string, expires_in: int, scope: string}
     */
    public static function issue(string $clientIdHash, int $userId, array $scopes, string $audience): array
    {
        $access = self::generate((string) config('oauth.access_token_prefix', 'mcp_at_'));
        $refresh = OAuthScopeService::hasRefresh($scopes)
            ? self::generate((string) config('oauth.refresh_token_prefix', 'mcp_rt_'))
            : null;
        $ttl = (int) config('oauth.access_token_ttl_seconds', 900);
        $refreshTtl = (int) config('oauth.refresh_token_ttl_seconds', 14 * 86400);

        OAuthAccessToken::query()->create([
            'token_hash' => self::hash($access),
            'refresh_token_hash' => $refresh === null ? null : self::hash($refresh),
            'client_id_hash' => $clientIdHash,
            'user_id' => $userId,
            'scopes' => array_values(array_filter($scopes, static fn (string $s): bool => $s !== 'offline_access')),
            'audience' => $audience,
            'expires_at' => now()->addSeconds($ttl),
            'refresh_expires_at' => $refresh === null ? null : now()->addSeconds($refreshTtl),
        ]);

        return [
            'access_token' => $access,
            'refresh_token' => $refresh,
            'token_type' => 'Bearer',
            'expires_in' => $ttl,
            'scope' => implode(' ', $scopes),
        ];
    }

    /** Проверенный access token или null. */
    public static function resolve(string $token): ?OAuthAccessToken
    {
        if (! self::isAccessToken($token)) {
            return null;
        }

        /** @var OAuthAccessToken|null $row */
        $row = OAuthAccessToken::query()
            ->where('token_hash', self::hash($token))
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->first();

        if ($row === null) {
            return null;
        }

        $row->forceFill(['last_used_at' => now()])->save();

        return $row;
    }

    /**
     * Обмен refresh token на новую пару. Старый refresh аннулируется
     * в той же транзакции — replay не最高人民法院 даст новый доступ.
     *
     * @return array{access_token: string, refresh_token: string|null, token_type: string, expires_in: int, scope: string}|null
     */
    public static function rotate(string $refreshToken, ?array $scopeOverride = null): ?array
    {
        if (! self::isRefreshToken($refreshToken)) {
            return null;
        }

        return DB::transaction(function () use ($refreshToken, $scopeOverride): ?array {
            /** @var OAuthAccessToken|null $old */
            $old = OAuthAccessToken::query()
                ->where('refresh_token_hash', self::hash($refreshToken))
                ->whereNull('revoked_at')
                ->where('refresh_expires_at', '>', now())
                ->lockForUpdate()
                ->first();

            if ($old === null) {
                return null;
            }

            $scopes = $scopeOverride ?? (array) $old->scopes;
            if ($old->refresh_expires_at !== null
                && $old->refresh_expires_at->gt(now()->addMinutes(5))
                && ! in_array('offline_access', $scopes, true)) {
                $scopes[] = 'offline_access';
            }

            $issued = self::issue($old->client_id_hash, (int) $old->user_id, $scopes, (string) $old->audience);

            $old->forceFill([
                'revoked_at' => now(),
                'refresh_token_hash' => null,
            ])->save();

            return $issued;
        });
    }

    /**
     * Отзыв одного токена или всей его grant'. Если передан clientIdHash,
     * отзывается только токен, принадлежащий этому клиенту (RFC 7009).
     * Неизвестный или чужой токен — успешный no-op без раскрытия.
     */
    public static function revoke(string $token, ?string $clientIdHash = null): bool
    {
        if (self::isRefreshToken($token)) {
            $hash = self::hash($token);
        } elseif (self::isAccessToken($token)) {
            $hash = self::hash($token);
        } else {
            return false;
        }

        $query = OAuthAccessToken::query()->where(function ($q) use ($hash): void {
            $q->where('token_hash', $hash)->orWhere('refresh_token_hash', $hash);
        });
        if ($clientIdHash !== null) {
            $query->where('client_id_hash', $clientIdHash);
        }

        /** @var OAuthAccessToken|null $row */
        $row = $query->first();

        if ($row === null) {
            // RFC 7009: отзыв неизвестного токена — успешный no-op.
            return true;
        }
        $row->forceFill(['revoked_at' => now(), 'refresh_token_hash' => null])->save();

        return true;
    }

    public static function revokeAllForUser(int $userId, ?string $clientIdHash = null): int
    {
        $query = OAuthAccessToken::query()->where('user_id', $userId)->whereNull('revoked_at');
        if ($clientIdHash !== null) {
            $query->where('client_id_hash', $clientIdHash);
        }

        return $query->update(['revoked_at' => now(), 'refresh_token_hash' => null]);
    }

    public static function revokeAllForClient(string $clientIdHash): int
    {
        return OAuthAccessToken::query()
            ->where('client_id_hash', $clientIdHash)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'refresh_token_hash' => null]);
    }
}
