<?php

declare(strict_types=1);

namespace Nabilet\Modules\OAuth\Domain;

/**
 * Scope-словарь MCP. Это НЕ новые полномочия: каждый scope — публичное имя
 * уже существующей agent-способности, с которыми сервер сравнивает токен.
 *
 * Привилегии НЕ расширяются: SCOPE_TO_CAPABILITY — жёсткая карта, а выдача
 * mcp:system:read дополнительно требует системного администратора.
 * `offline_access` — технический scope для refresh token, не capability.
 */
final class OAuthScope
{
    public const READ = 'mcp:read';
    public const SYSTEM_READ = 'mcp:system:read';
    public const CONTENT_READ = 'mcp:content:read';
    public const CONTENT_WRITE = 'mcp:content:write';
    public const EVENTS_WRITE = 'mcp:events:write';
    public const SCHEMAS_PUBLISH = 'mcp:schemas:publish';
    public const REFUNDS_WRITE = 'mcp:refunds:write';
    public const ACTIONS_CONFIRM = 'mcp:actions:confirm';
    public const TESTS_READ = 'mcp:tests:read';
    public const TESTS_RUN = 'mcp:tests:run';
    public const OFFLINE_ACCESS = 'offline_access';

    /** @return array<string, string> scope => заголовок на экране согласия */
    public static function labels(): array
    {
        return [
            self::READ => 'Чтение продаж, событий и заказов вашей организации',
            self::SYSTEM_READ => 'Глобальная системная диагностика (только системный администратор)',
            self::CONTENT_READ => 'Чтение страниц, медиа и настроек вашей организации',
            self::CONTENT_WRITE => 'Подготовка изменений контента (требует подтверждения человеком)',
            self::EVENTS_WRITE => 'Создание черновиков мероприятий',
            self::SCHEMAS_PUBLISH => 'Публикация схем залов',
            self::REFUNDS_WRITE => 'Подготовка возвратов (требует подтверждения человеком)',
            self::ACTIONS_CONFIRM => 'Исполнение подтверждённых действий',
            self::TESTS_READ => 'Чтение тестовых сценариев и результатов (только системный администратор)',
            self::TESTS_RUN => 'Запуск и отмена тестов в центре тестирования (только системный администратор)',
            self::OFFLINE_ACCESS => 'Долгосрочный доступ через refresh-токен',
        ];
    }

    /** @return list<string> */
    public static function all(): array
    {
        return array_keys(self::labels());
    }

    /** Базовый набор, который сервер просит в WWW-Authenticate. */
    public const CHALLENGE = self::READ . ' ' . self::CONTENT_READ;

    public static function isKnown(string $scope): bool
    {
        return array_key_exists($scope, self::labels());
    }

    /**
     * Парсит space-delimited scope из authorization/token запроса.
     *
     * @return list<string>
     */
    public static function parse(?string $raw): array
    {
        if ($raw === null || trim($raw) === '') {
            return [];
        }

        $out = [];
        foreach (preg_split('/\s+/', trim($raw)) ?: [] as $scope) {
            if ($scope !== '' && self::isKnown($scope) && ! in_array($scope, $out, true)) {
                $out[] = $scope;
            }
        }

        return $out;
    }

    public static function implies(string $granted, string $required): bool
    {
        return $granted === $required;
    }
}
