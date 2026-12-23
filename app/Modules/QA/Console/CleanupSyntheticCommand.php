<?php

declare(strict_types=1);

namespace Nabilet\Modules\QA\Console;

use Illuminate\Console\Command;
use Nabilet\Modules\QA\Services\SyntheticDataCleaner;

/**
 * Удаление синтетических данных staging-QA (включая остатки после аварийного
 * завершения тестов: kill раннера, таймаут, отмена workflow).
 *
 * Команда — тонкая оболочка над `SyntheticDataCleaner`: правила выбора
 * кандидатов и порядок удаления по графу FK живут в сервисе, потому что тот же
 * набор правил нужен админскому API (очистка без SSH на виртуальном хостинге).
 * Копия тела метода здесь была бы вторым владельцем и разошлась бы молча.
 *
 * Безопасность (fail-closed) обеспечивает сервис: production запрещён, кандидаты
 * — только организации `QA Staging <10+ цифр>` / `QA Staging qa-probe-<10+ цифр>`,
 * удаление идёт в одной транзакции.
 */
final class CleanupSyntheticCommand extends Command
{
    protected $signature = 'nabilet:qa:cleanup-synthetic
        {--stamp= : Удалить только синтетические данные с этим штампом}
        {--older-than-hours=24 : Минимальный возраст данных для автоматической уборки (часы)}
        {--dry-run : Показать кандидатов, не удалять}';

    protected $description = 'Удалить только синтетические организации staging-QA и их дочерние записи';

    public function handle(SyntheticDataCleaner $cleaner): int
    {
        if (app()->environment('production')) {
            $this->error('Refusing to clean synthetic QA data on production.');

            return 1;
        }

        $stamp = trim((string) $this->option('stamp'));
        if ($stamp !== '' && ! SyntheticDataCleaner::stampIsValid($stamp)) {
            $this->error('Некорректный --stamp: ожидаются 10+ цифр или qa-probe-<цифры>.');

            return 2;
        }

        $hours = max(1, (int) $this->option('older-than-hours'));
        $dryRun = (bool) $this->option('dry-run');

        $targets = $cleaner->candidates($stamp, $hours);

        $deleted = [];
        if ($dryRun) {
            foreach ($targets as $org) {
                $deleted[] = $org + ['dry_run' => true];
            }
        } else {
            $deleted = $cleaner->delete($targets);
        }

        $this->line((string) json_encode([
            'command' => 'nabilet:qa:cleanup-synthetic',
            'stamp' => $stamp,
            'older_than_hours' => $hours,
            'dry_run' => $dryRun,
            'candidates' => count($targets),
            'deleted' => $deleted,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return 0;
    }
}
