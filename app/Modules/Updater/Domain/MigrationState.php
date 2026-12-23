<?php

declare(strict_types=1);

namespace Nabilet\Modules\Updater\Domain;

/**
 * Состояние миграций одного обновления. Чистый домен.
 *
 * Единственный владелец правила «можно ли откатывать файлы»: DDL в MySQL не
 * транзакционен, поэтому после начавшихся миграций откат файлов опасен — код
 * окажется несовместим с уже изменённой схемой. Пока миграции не начались,
 * откат файлов безопасен.
 */
final class MigrationState
{
    public const NOT_STARTED = 'not_started';

    public const STARTED = 'started';

    public const PARTIAL = 'partial';

    public const COMPLETED = 'completed';

    public const UNCERTAIN = 'uncertain';

    /** Значения, при которых совместимость кода и БД не подтверждена. */
    public const BLOCKS_VERIFICATION = [
        self::STARTED,
        self::PARTIAL,
        self::UNCERTAIN,
    ];

    /** Приводит статус записи журнала к состоянию миграций. */
    public static function fromJournalStatus(string $status): ?string
    {
        return match ($status) {
            'started' => self::STARTED,
            'partial' => self::PARTIAL,
            'done', 'completed' => self::COMPLETED,
            'uncertain' => self::UNCERTAIN,
            default => null,
        };
    }

    public static function allowsFilesRollback(string $state): bool
    {
        return $state === self::NOT_STARTED;
    }

    public static function blocksVerification(string $state): bool
    {
        return in_array($state, self::BLOCKS_VERIFICATION, true);
    }
}
