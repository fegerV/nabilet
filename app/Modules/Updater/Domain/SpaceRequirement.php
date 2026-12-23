<?php

declare(strict_types=1);

namespace Nabilet\Modules\Updater\Domain;

/**
 * Сколько свободного места нужно для безопасного обновления.
 *
 * Единственный владелец правила «zip + staging + бэкап»: раньше множитель 3 был
 * зашит в `UpdatePreflight`, и любая новая проверка копировала бы его молча.
 * На виртуальном хостинге с дисковой квотой это правило критично: нехватка
 * места посреди распаковки оставляет сайт в режиме обслуживания.
 */
final class SpaceRequirement
{
    /** Архив + распакованный staging + резервная копия. */
    public const FACTOR = 3;

    public static function requiredBytes(int $archiveBytes, int $factor = self::FACTOR): int
    {
        return max(0, $archiveBytes) * max(1, $factor);
    }

    public static function isEnough(int $freeBytes, int $archiveBytes, int $factor = self::FACTOR): bool
    {
        return $freeBytes >= self::requiredBytes($archiveBytes, $factor);
    }

    public static function describe(int $archiveBytes, int $factor = self::FACTOR): string
    {
        return sprintf('Нужно не менее %.1f МБ свободного места (zip + staging + бэкап).', round(self::requiredBytes($archiveBytes, $factor) / 1024 / 1024, 1));
    }
}
