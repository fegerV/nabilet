<?php

declare(strict_types=1);

namespace Nabilet\Modules\Updater\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Согласованная точка БД перед подменой кода и миграциями.
 *
 * Подмена файлов и `migrate` не должны попадать в момент, когда идёт оплата,
 * летит вебхук или воркер держит строку. Проверка «только чтение» эту гонку не
 * закрывает: между проверкой и `rename()` успевает прийти новый заказ.
 *
 * Поэтому точка состоит из трёх шагов:
 *   1. Отметка в `storage/` останавливает НОВЫЕ операции записи
 *      (`EnforceUpdateQuiesce`), оставаясь прозрачной для вебхуков и админки.
 *   2. Ожидание завершения выполняющихся фоновых задач.
 *   3. Страховой снимок БД в консистентной транзакции, привязанный к update_id.
 *
 * Если окно не наступило, обновление останавливается ДО подмены файлов, а
 * отметка снимается: сайт продолжает работать на старой версии.
 */
final class UpdateCheckpoint
{
    /** Статусы, при которых платёж ещё может изменить заказ и билеты. */
    private const ACTIVE_PAYMENT_STATUSES = [
        'pending', 'processing', 'authorized', 'waiting_for_capture', 'confirmation', 'created',
    ];

    private const ACTIVE_REFUND_STATUSES = ['requested', 'pending', 'processing'];

    public function __construct(
        private readonly UpdateJournal $journal,
        private readonly DbSnapshot $snapshot,
    ) {
    }

    /**
     * @return array{ok: bool, problems: list<string>, warnings: list<string>, snapshot: array<string, mixed>}
     */
    public function capture(int $updateId): array
    {
        $problems = [];
        $warnings = [];
        $window = max(0, (int) config('updates.checkpoint_quiet_minutes', 5));
        $snapshot = [
            'at' => now()->toIso8601String(),
            'quiet_window_minutes' => $window,
            'update_id' => $updateId,
        ];

        try {
            DB::select('SELECT 1');
        } catch (\Throwable $e) {
            $problems[] = 'Нет соединения с БД: согласованную точку перед миграциями создать нельзя.';

            return ['ok' => false, 'problems' => $problems, 'warnings' => $warnings, 'snapshot' => $snapshot];
        }

        // 1. Останавливаем новые записи ДО проверки, иначе проверка снова гонка.
        $this->openGate($updateId);
        $snapshot['gate_opened_at'] = now()->toIso8601String();
        $snapshot['gate_expires_at'] = date(DATE_ATOM, $this->gateExpiresAt());

        try {
            // 2. Даём выполняющимся задачам завершиться.
            $waited = $this->waitForRunningJobs();
            $snapshot['waited_seconds'] = $waited;

            $snapshot['migrations_applied'] = Schema::hasTable('migrations')
                ? (int) DB::table('migrations')->count()
                : 0;

            // Незавершённый платёж блокирует обновление независимо от возраста:
            // именно он может дописать билет или вернуть деньги во время DDL.
            $payments = $this->activeByStatus('payments', 'status', self::ACTIVE_PAYMENT_STATUSES);
            $snapshot['payments_active'] = $payments;
            if ($payments > 0) {
                $problems[] = sprintf(
                    'Есть незавершённые платежи (%d). Завершите или отмените их и запустите обновление снова.',
                    $payments,
                );
            }

            $refunds = $this->activeByStatus('refunds', 'status', self::ACTIVE_REFUND_STATUSES);
            $snapshot['refunds_active'] = $refunds;
            if ($refunds > 0) {
                $problems[] = sprintf('Есть незавершённые возвраты (%d).', $refunds);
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
                $warnings[] = sprintf('Воркер так и не освободил %d задач; снимок БД снят без ожидания.', $queued['running']);
            }

            // 3. Страховой снимок снимается только после остановки записей.
            if ($problems === [] && (bool) config('updates.db_snapshot_after_quiesce', true)) {
                $dump = $this->snapshot->capture($updateId);
                $snapshot['db_snapshot'] = [
                    'ok' => $dump['ok'],
                    'file' => $dump['relative'],
                    'sha256' => $dump['sha256'],
                    'bytes' => $dump['bytes'],
                    'tables' => $dump['tables'],
                    'update_id' => $updateId,
                ];
                if (! $dump['ok']) {
                    $problems[] = 'Не удалось создать страховой снимок БД: ' . $dump['error_message'];
                }
            }
        } catch (\Throwable $e) {
            report($e);
            $problems[] = 'Не удалось проверить состояние БД перед миграциями: ' . $e->getMessage();
        }

        $ok = $problems === [];
        if (! $ok) {
            // Окно не наступило — продажи должны продолжиться сразу.
            $this->releaseGate();
        }

        $this->journal->record($updateId, 'db_checkpoint', [
            'status' => $ok ? 'done' : 'blocked',
            'snapshot' => $snapshot,
            'problems' => $problems,
        ]);

        return ['ok' => $ok, 'problems' => $problems, 'warnings' => $warnings, 'snapshot' => $snapshot];
    }

    /** Новые коммерческие записи сейчас остановлены? */
    public function gateActive(): bool
    {
        $state = $this->readGate();
        if ($state === null) {
            return false;
        }

        $expires = (int) ($state['expires_at'] ?? 0);
        if ($expires > 0 && time() >= $expires) {
            // Отметка самоистекает: упавший процесс не блокирует продажи.
            @unlink($this->gateFile());

            return false;
        }

        return true;
    }

    public function releaseGate(): void
    {
        $path = $this->gateFile();
        if (is_file($path)) {
            @unlink($path);
        }
    }

    private function openGate(int $updateId): void
    {
        $dir = dirname($this->gateFile());
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new \RuntimeException('Не удалось создать каталог отметки обновления.');
        }

        $tmp = $this->gateFile() . '.tmp';
        file_put_contents($tmp, json_encode([
            'update_id' => $updateId,
            'opened_at' => time(),
            'expires_at' => $this->gateExpiresAt(),
        ], JSON_UNESCAPED_UNICODE), LOCK_EX);
        rename($tmp, $this->gateFile());
    }

    private function gateExpiresAt(): int
    {
        $minutes = max(1, (int) config('updates.quiesce_max_minutes', 20));

        return now()->addMinutes($minutes)->getTimestamp();
    }

    /** @return array<string, mixed>|null */
    private function readGate(): ?array
    {
        $path = $this->gateFile();
        if (! is_file($path)) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($path), true);

        return is_array($data) ? $data : null;
    }

    private function gateFile(): string
    {
        return storage_path('framework/updates/quiesce.json');
    }

    /** Ждём, пока воркеры отпустят выполняющиеся задачи (не дольше лимита). */
    private function waitForRunningJobs(): int
    {
        $limit = max(0, (int) config('updates.checkpoint_wait_seconds', 20));
        $started = time();
        while (true) {
            $running = $this->queuedJobs()['running'];
            if ($running === 0 || (time() - $started) >= $limit) {
                return time() - $started;
            }
            usleep(500_000);
        }
    }

    /**
     * @param  list<string>  $statuses
     */
    private function activeByStatus(string $table, string $statusColumn, array $statuses): int
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $statusColumn)) {
            return 0;
        }

        return (int) DB::table($table)->whereIn($statusColumn, $statuses)->count();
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
