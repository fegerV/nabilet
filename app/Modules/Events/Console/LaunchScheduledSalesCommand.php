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
                    /** @var Session|null $peek */
                    $peek = Session::query()->find($session->id);
                    if ($peek === null) {
                        return false;
                    }

                    /** @var \Illuminate\Database\Eloquent\Builder<Event> $eq */
                    $eq = Event::query();
                    $eq->lockForUpdate();
                    /** @var Event|null $event */
                    $event = $eq->find($peek->event_id);

                    /** @var Session|null $lockedSession */
                    $lockedSession = Session::query()->lockForUpdate()->find($session->id);
                    if ($lockedSession === null) {
                        return false;
                    }
                    if ($lockedSession->status !== SessionStateMachine::SCHEDULED) {
                        return false;
                    }
                    if ($lockedSession->sales_start_at === null || $lockedSession->sales_start_at->isFuture()) {
                        return false;
                    }

                    // Инвентарь блокируется третьим уровнем (Event → Session → Inventory).
                    \Nabilet\Modules\Inventory\Models\InventoryItem::query()
                        ->where('session_id', $lockedSession->id)
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get(['id']);

                    if ($event !== null && in_array((string) $event->status, ['cancelled', 'completed'], true)) {
                        $lockedSession->status = SessionStateMachine::CLOSED;
                        $lockedSession->save();

                        return false;
                    }

                    $readiness = app(EventSalesService::class)->readiness($event);
                    if (! $readiness['ready']) {
                        return false;
                    }

                    $machine = SessionStateMachine::make();
                    if (! $machine->can($lockedSession->status, SessionStateMachine::ON_SALE)) {
                        return false;
                    }

                    $lockedSession->status = SessionStateMachine::ON_SALE;
                    $lockedSession->save();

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
