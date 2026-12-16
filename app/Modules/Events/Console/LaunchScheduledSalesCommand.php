<?php

declare(strict_types=1);

namespace Nabilet\Modules\Events\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Nabilet\Core\Tenancy\OrganizationContext;
use Nabilet\Modules\Events\Models\Event;
use Nabilet\Modules\Events\Services\EventSalesService;
use Nabilet\Modules\Sessions\Models\Session;
use Nabilet\Modules\Sessions\StateMachines\SessionStateMachine;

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

                $result = DB::transaction(function () use ($session): bool {
                    /** @var \Illuminate\Database\Eloquent\Builder<Session> $sq */
                    $sq = Session::query();
                    $sq->lockForUpdate();
                    /** @var Session|null $locked */
                    $locked = $sq->find($session->id);
                    if ($locked === null) {
                        return false;
                    }
                    if ($locked->status !== SessionStateMachine::SCHEDULED) {
                        return false;
                    }
                    if ($locked->sales_start_at === null || $locked->sales_start_at->isFuture()) {
                        return false;
                    }

                    /** @var \Illuminate\Database\Eloquent\Builder<Event> $eq */
                    $eq = Event::query();
                    $eq->lockForUpdate();
                    /** @var Event|null $event */
                    $event = $eq->find($locked->event_id);
                    if ($event !== null && in_array((string) $event->status, ['cancelled', 'completed'], true)) {
                        $locked->status = SessionStateMachine::CLOSED;
                        $locked->save();

                        return false;
                    }

                    $readiness = app(EventSalesService::class)->readiness($event);
                    if (! $readiness['ready']) {
                        return false;
                    }

                    $machine = SessionStateMachine::make();
                    if (! $machine->can($locked->status, SessionStateMachine::ON_SALE)) {
                        return false;
                    }

                    $locked->status = SessionStateMachine::ON_SALE;
                    $locked->save();

                    return true;
                });

                if ($result) {
                    $launched++;
                }
            }

            $this->info($dryRun
                ? sprintf('К открытию: %d сеансов.', $candidates->count())
                : sprintf('Открыто продаж: %d сеансов.', $launched));

            return self::SUCCESS;
        });
    }
}
