<?php

declare(strict_types=1);

namespace Nabilet\Modules\OAuth\Support;

use Nabilet\Core\Support\Sha256Hex;

use Illuminate\Support\Facades\DB;
use Nabilet\Modules\OAuth\Domain\Pkce;
use Nabilet\Modules\OAuth\Domain\ResourceIdentifier;
use Nabilet\Modules\OAuth\Models\OAuthAuthorizationCode;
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
        if (! str_starts_with($code, 'mcp_code_')) {
            return null;
        }

        return DB::transaction(function () use ($code, $client, $redirectUri, $codeVerifier, $resource): ?OAuthAuthorizationCode {
            /** @var OAuthAuthorizationCode|null $row */
            $row = OAuthAuthorizationCode::query()
                ->where('code_hash', self::hash($code))
                ->where('client_id_hash', (string) $client->client_id_hash)
                ->whereNull('used_at')
                ->where('expires_at', '>', now())
                ->lockForUpdate()
                ->first();

            if ($row === null) {
                return null;
            }
            if (! hash_equals((string) $row->redirect_uri, $redirectUri)) {
                return null;
            }
            if (! ResourceIdentifier::matches((string) $row->resource, $resource)) {
                return null;
            }
            if ((string) $row->code_challenge_method !== Pkce::METHOD
                || ! Pkce::verify($codeVerifier, (string) $row->code_challenge)) {
                return null;
            }

            $claimed = OAuthAuthorizationCode::query()
                ->where('id', $row->id)
                ->whereNull('used_at')
                ->update(['used_at' => now()]);
            if ($claimed !== 1) {
                return null;
            }

            return $row;
        });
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
