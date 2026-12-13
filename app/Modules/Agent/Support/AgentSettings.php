<?php

declare(strict_types=1);

namespace Nabilet\Modules\Agent\Support;

use Illuminate\Support\Facades\DB;

/**
 * Переключатели ИИ-агента, меняемые из админки без правки .env.
 *
 * Значение в БД перекрывает дефолт config/agent.php; неизвестные ключи
 * игнорируются. Диагностический MCP-режим автоматически отключается через
 * 60 минут после включения (защита от того, чтобы публичный endpoint без
 * аутентификации висел вечно).
 */
final class AgentSettings
{
    public const DIAGNOSTIC_MCP_ENABLED = 'diagnostic_mcp_enabled';
    public const DIAGNOSTIC_MCP_ENABLED_AT = 'diagnostic_mcp_enabled_at';

    private const AUTO_DISABLE_MINUTES = 60;

    private const DEFAULTS = [
        self::DIAGNOSTIC_MCP_ENABLED => 'agent.diagnostic_mcp_enabled',
    ];

    public static function diagnosticMcpEnabled(): bool
    {
        $stored = DB::table('agent_settings')->where('key', self::DIAGNOSTIC_MCP_ENABLED)->value('value');
        if ($stored === null) {
            return (bool) config('agent.diagnostic_mcp_enabled', false);
        }

        $enabled = filter_var($stored, FILTER_VALIDATE_BOOL);
        if (! $enabled) {
            return false;
        }

        // Автоотключение: если прошло больше 60 минут с момента включения —
        // снимаем флаг и считаем режим выключенным.
        $enabledAt = DB::table('agent_settings')->where('key', self::DIAGNOSTIC_MCP_ENABLED_AT)->value('value');
        if ($enabledAt !== null) {
            $ts = strtotime((string) $enabledAt);
            if ($ts !== false && time() - $ts > self::AUTO_DISABLE_MINUTES * 60) {
                self::set(self::DIAGNOSTIC_MCP_ENABLED, false);
                return false;
            }
        }

        return true;
    }

    public static function set(string $key, bool $enabled): void
    {
        if (! isset(self::DEFAULTS[$key])) {
            return;
        }
        DB::table('agent_settings')->updateOrInsert(
            ['key' => $key],
            ['value' => $enabled ? '1' : '0', 'updated_at' => now()],
        );

        if ($key === self::DIAGNOSTIC_MCP_ENABLED) {
            DB::table('agent_settings')->updateOrInsert(
                ['key' => self::DIAGNOSTIC_MCP_ENABLED_AT],
                ['value' => $enabled ? now()->toDateTimeString() : '', 'updated_at' => now()],
            );
        }
    }
}
