<?php

declare(strict_types=1);

namespace Nabilet\Modules\OAuth\Support;

use Nabilet\Modules\Agent\Support\AgentCapabilities;
use Nabilet\Modules\Core\Users\Support\StaffRole;
use Nabilet\Modules\OAuth\Domain\OAuthScope;

/**
 * Единственный мост между OAuth-scope и существующей ролевой моделью.
 *
 * Привилегии не расширяются: mcp:system:read может получить только
 * системный администратор;すべて остальные — только staff-пользователь.
 * `offline_access` — не capability и в abilities токена не попадает.
 */
final class OAuthScopeService
{
    private const MAP = [
        OAuthScope::READ => AgentCapabilities::READ,
        OAuthScope::SYSTEM_READ => AgentCapabilities::SYSTEM_READ,
        OAuthScope::CONTENT_READ => AgentCapabilities::CONTENT_READ,
        OAuthScope::CONTENT_WRITE => AgentCapabilities::CONTENT_WRITE,
        OAuthScope::EVENTS_WRITE => AgentCapabilities::EVENTS_WRITE,
        OAuthScope::SCHEMAS_PUBLISH => AgentCapabilities::SCHEMAS_PUBLISH,
        OAuthScope::REFUNDS_WRITE => AgentCapabilities::REFUNDS_WRITE,
        OAuthScope::ACTIONS_CONFIRM => AgentCapabilities::ACTIONS_CONFIRM,
        OAuthScope::TESTS_READ => AgentCapabilities::TESTS_READ,
        OAuthScope::TESTS_RUN => AgentCapabilities::TESTS_RUN,
    ];

    /** @param list<string> $requested @return list<string> */
    public static function normalize(array $requested): array
    {
        $out = [];
        foreach ($requested as $scope) {
            $scope = trim((string) $scope);
            if (OAuthScope::isKnown($scope) && ! in_array($scope, $out, true)) {
                $out[] = $scope;
            }
            if (count($out) >= (int) config('oauth.max_scopes', 8)) {
                break;
            }
        }

        return $out;
    }

    /** @param list<string> $scopes @return list<string> */
    public static function capabilities(array $scopes): array
    {
        $out = [];
        foreach ($scopes as $scope) {
            $capability = self::MAP[$scope] ?? null;
            if ($capability !== null && ! in_array($capability, $out, true)) {
                $out[] = $capability;
            }
        }

        return $out;
    }

    /**
     * Потолок прав для конкретного человека. Запрошенные scope выше потолка
     * тихо не выдаются — никогда не повышаем привилегии через OAuth.
     *
     * @param list<string> $requested
     * @return list<string>
     */
    public static function allowedFor(?object $user, array $requested): array
    {
        if ($user === null || ! StaffRole::isStaff($user)) {
            return [];
        }

        $platform = StaffRole::isPlatformAdmin($user);
        $platformOnly = [
            OAuthScope::SYSTEM_READ,
            OAuthScope::TESTS_READ,
            OAuthScope::TESTS_RUN,
        ];
        $allowed = [];
        foreach (self::normalize($requested) as $scope) {
            if (in_array($scope, $platformOnly, true) && ! $platform) {
                continue;
            }
            $allowed[] = $scope;
        }

        return $allowed;
    }

    public static function scopeForCapability(string $capability): ?string
    {
        foreach (self::MAP as $scope => $mapped) {
            if ($mapped === $capability) {
                return $scope;
            }
        }

        return null;
    }

    /** @param list<string> $scopes @return list<string> */
    public static function labels(array $scopes): array
    {
        $labels = OAuthScope::labels();

        return array_map(static fn (string $s): string => $labels[$s] ?? $s, $scopes);
    }

    public static function hasRefresh(array $scopes): bool
    {
        return in_array(OAuthScope::OFFLINE_ACCESS, $scopes, true);
    }
}
