<?php

declare(strict_types=1);

namespace Nabilet\Modules\OAuth\Support;

use Illuminate\Support\Facades\DB;

/**
 * Переключатели CIMD/DCR, меняемые из админки без правки .env.
 * Значение в БД перекрывает дефолт config/oauth.php; неизвестные ключи
 * игнорируются — админка не может включить произвольную фичу OAuth.
 */
final class OAuthSettings
{
    public const CIMD = 'cimd_enabled';
    public const DCR = 'dcr_enabled';

    private const DEFAULTS = [
        self::CIMD => 'oauth.cimd_enabled',
        self::DCR => 'oauth.dcr_enabled',
    ];

    public static function enabled(string $key): bool
    {
        $configKey = self::DEFAULTS[$key] ?? null;
        if ($configKey === null) {
            return false;
        }

        $stored = DB::table('oauth_settings')->where('key', $key)->value('value');

        return $stored === null
            ? (bool) config($configKey, true)
            : filter_var($stored, FILTER_VALIDATE_BOOL);
    }

    /** @return array<string, bool> */
    public static function all(): array
    {
        return [
            self::CIMD => self::enabled(self::CIMD),
            self::DCR => self::enabled(self::DCR),
        ];
    }

    public static function set(string $key, bool $enabled): void
    {
        if (! isset(self::DEFAULTS[$key])) {
            return;
        }
        DB::table('oauth_settings')->updateOrInsert(
            ['key' => $key],
            ['value' => $enabled ? '1' : '0', 'updated_at' => now()],
        );
    }
}
