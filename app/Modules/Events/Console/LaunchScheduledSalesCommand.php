<?php

declare(strict_types=1);

namespace Nabilet\Modules\Events\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Nabilet\Core\Tenancy\OrganizationContext;
use Nabilet\Modules\Sessions\Models\Session;
use Nabilet\Modules\Sessions\StateMachines\SessionStateMachine;

/**
 * Запуск запланированных продаж.
 *
 * `EventSalesService::launch()` со `scheduled_at` в будущем ставит сеансам
 * статус `scheduled` и заполняет `sales_start_at`. В момент наступления
 * этого времени продажи должны открыться автоматически — иначе запланированный
 * старт не срабатывает, а покупатель видит «продажи ещё не начались» вечно.
 *
 * Команда переводит `scheduled → on_sale` у сеансов, у которых
 * `sales_start_at <= now`. Переход идёт через машину состояний: сеанс мог
 * измениться между выборкой и записью (админ отменил его) — тогда переход
 * запрещён и запись не делается.
 *
 * Запуск — каждую минуту (см. `routes/console.php`).
 */
class LaunchScheduledSalesCommand extends Command
{
    /** @var string */
    protected $signature = 'sales:launch-scheduled
                            {--limit=500 : Сколько сеансов обработать за проход}
                            {--dry-run : Показать, что было бы изменено, но не менять}';

    /** @var string */
    protected $description = 'Открывает запланированные продажи (scheduled → on_sale), когда наступило время старта';

    public function handle(): int
    {
        return app(OrganizationContext::class)->withoutScope(function (): int {
            $dryRun = (bool) $this->option('dry-run');
            $limit = max(1, (int) $this->option('limit'));

            $candidates = Session::query()
                ->where('status', SessionStateMachine::SCHEDULED)
                ->whereNotNull('sales_start_at')
                ->where('sales_start_at', '<=', now())
                ->orderBy('id')
                ->limit($limit)
                ->get();

            if ($candidates->isEmpty()) {
                $this->line('Запланированных продаж, готовых к открытию, нет.');

                return self::SUCCESS;
            }

            $launched = 0;

            foreach ($candidates as $session) {
                if ($dryRun) {
                    $this->line(sprintf('  #%d → on_sale (dry-run)', $session->id));

                    continue;
                }

                $locked = Session::query()->lockForUpdate()->find($session->id);
                if ($locked === null) {
                    continue;
                }

                if ($locked->status !== SessionStateMachine::SCHEDULED) {
                    continue;
                }

                if ($locked->sales_start_at === null || $locked->sales_start_at->isFuture()) {
                    continue;
                }

                $machine = SessionStateMachine::make();
                if (! $machine->can($locked->status, SessionStateMachine::ON_SALE)) {
                    continue;
                }

                $locked->status = SessionStateMachine::ON_SALE;
                $locked->save();

                $launched++;
            }

            $this->info($dryRun
                ? sprintf('К открытию: %d сеансов.', $candidates->count())
                : sprintf('Открыто продаж: %d сеансов.', $launched));

            return self::SUCCESS;
        });
    }
}
