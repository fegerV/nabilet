<?php

declare(strict_types=1);

namespace Nabilet\Modules\Updater\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Согласованная точка БД перед подменой кода и миграциями.
 *
 * Подмена файлов и `migrate` не должны попадать в момент, когда идёт оплата,
 * летит вебхук или воркер держит строку. DDL в MySQL не транзакционен, поэтому
 * «потом разберёмся» здесь не работает: нужно короткое окно тишины.
 *
 * Проверка только читает БД и ничего не блокирует. Если окно не наступило,
 * обновление останавливается ДО подмены файлов: сайт продолжает работать на
 * старой версии, а администратор видит причину и повторяет попытку.
 */
final class UpdateCheckpoint
{
    /** Статусы, при которых платёж ещё может изменить заказ и билеты. */
    private const ACTIVE_PAYMENT_STATUSES = [
        'pending', 'processing', 'authorized', 'waiting_for_capture', 'confirmation', 'created',
    ];

    private const ACTIVE_REFUND_STATUSES = ['requested', 'pending', 'processing'];

    public function __construct(private readonly UpdateJournal $journal)
    {
    }

    /**
     * @return array{ok: bool, problems: list<string>, warnings: list<string>, snapshot: array<string, mixed>}
     */
    public function capture(int $updateId): array
    {
        $problems = [];
        $warnings = [];
        // 0 — режим без ожидания: окно пустое, блокирующие проверки не срабатывают,
        // но снимок состояния БД всё равно пишется в журнал.
        $window = max(0, (int) config('updates.checkpoint_quiet_minutes', 5));
        $snapshot = [
            'at' => now()->toIso8601String(),
            'quiet_window_minutes' => $window,
        ];

        try {
            DB::select('SELECT 1');
        } catch (\Throwable $e) {
            $problems[] = 'Нет соединения с БД: согласованную точку перед миграциями создать нельзя.';

            return ['ok' => false, 'problems' => $problems, 'warnings' => $warnings, 'snapshot' => $snapshot];
        }

        try {
            $snapshot['migrations_applied'] = Schema::hasTable('migrations')
                ? (int) DB::table('migrations')->count()
                : 0;

            $payments = $this->recentActive('payments', 'status', self::ACTIVE_PAYMENT_STATUSES, $window);
            $snapshot['payments_active'] = $payments;
            if ($payments > 0) {
                $problems[] = sprintf(
                    'Есть незавершённые платежи за последние %d мин (%d). Дождитесь их завершения и запустите обновление снова.',
                    $window,
                    $payments,
                );
            }

            $refunds = $this->recentActive('refunds', 'status', self::ACTIVE_REFUND_STATUSES, $window);
            $snapshot['refunds_active'] = $refunds;
            if ($refunds > 0) {
                $problems[] = sprintf('Есть незавершённые возвраты за последние %d мин (%d).', $window, $refunds);
            }

            $webhooks = $this->pendingWebhookEvents($window);
            $snapshot['webhook_events_pending'] = $webhooks;
            if ($webhooks > 0) {
                $problems[] = sprintf('Есть необработанные входящие вебхуки за последние %d мин (%d).', $window, $webhooks);
            }

            $deliveries = $this->pendingWebhookDeliveries();
            $snapshot['webhook_deliveries_pending'] = $deliveries;
            if ($deliveries > 0) {
                $warnings[] = sprintf('В очереди осталось %d исходящих вебхуков; они уйдут после обновления.', $deliveries);
            }

            $queued = $this->queuedJobs();
            $snapshot['jobs_pending'] = $queued['pending'];
            $snapshot['jobs_running'] = $queued['running'];
            if ($queued['running'] > 0) {
                $warnings[] = sprintf('Воркер выполняет %d задач. Они завершатся после обновления.', $queued['running']);
            }
        } catch (\Throwable $e) {
            report($e);
            $problems[] = 'Не удалось проверить состояние БД перед миграциями: ' . $e->getMessage();
        }

        $ok = $problems === [];
        $this->journal->record($updateId, 'db_checkpoint', [
            'status' => $ok ? 'done' : 'blocked',
            'snapshot' => $snapshot,
            'problems' => $problems,
        ]);

        return ['ok' => $ok, 'problems' => $problems, 'warnings' => $warnings, 'snapshot' => $snapshot];
    }

    /**
     * @param  list<string>  $statuses
     */
    private function recentActive(string $table, string $statusColumn, array $statuses, int $minutes): int
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $statusColumn)) {
            return 0;
        }
        $query = DB::table($table)->whereIn($statusColumn, $statuses);

        // Колонки времени в разных таблицах называются по-разному: проверяем
        // фактическую схему, а не догадываемся.
        foreach (['created_at', 'updated_at'] as $timeColumn) {
            if (Schema::hasColumn($table, $timeColumn)) {
                $query->where($timeColumn, '>=', now()->subMinutes($minutes));
                break;
            }
        }

        return (int) $query->count();
    }

    private function pendingWebhookEvents(int $minutes): int
    {
        if (! Schema::hasTable('webhook_events')) {
            return 0;
        }
        $query = DB::table('webhook_events');
        foreach (['processed_at', 'delivered_at', 'handled_at'] as $done) {
            if (Schema::hasColumn('webhook_events', $done)) {
                $query->whereNull($done);
                break;
            }
        }
        if (Schema::hasColumn('webhook_events', 'created_at')) {
            $query->where('created_at', '>=', now()->subMinutes($minutes));
        }

        return (int) $query->count();
    }

    private function pendingWebhookDeliveries(): int
    {
        if (! Schema::hasTable('webhook_deliveries')) {
            return 0;
        }
        $query = DB::table('webhook_deliveries');
        if (Schema::hasColumn('webhook_deliveries', 'delivered_at')) {
            $query->whereNull('delivered_at');
        }

        return (int) $query->count();
    }

    /** @return array{pending: int, running: int} */
    private function queuedJobs(): array
    {
        if (! Schema::hasTable('jobs')) {
            return ['pending' => 0, 'running' => 0];
        }

        return [
            'pending' => (int) DB::table('jobs')->whereNull('reserved_at')->count(),
            'running' => (int) DB::table('jobs')->whereNotNull('reserved_at')->count(),
        ];
    }
}
