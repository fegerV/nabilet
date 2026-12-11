<?php

declare(strict_types=1);

namespace Nabilet\Modules\QA\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Nabilet\Core\Support\PublicationStatus;
use Nabilet\Modules\Backups\Services\BackupVerifier;
use Nabilet\Modules\Backups\Services\YandexDiskBackupService;
use Nabilet\Modules\QA\Support\TestScenarioRegistry;
use Nabilet\Modules\System\Services\HostChecks;
use Nabilet\Modules\Updater\Services\UpdateStorage;

/**
 * Исполнитель тестовых сценариев.
 *
 * Два режима:
 *
 *   - `diagnostics` — read-only проверки, безопасные в production;
 *   - `sandbox` — изменение данных только в изолированной БД
 *     (`config('qa.sandbox_enabled')` + соединение `qa_sandbox`).
 *
 * Каждый шаг исполняется «по-настоящему»: тесты вызывают реальные сервисы
 * приложения, а не заглушки. Реальные деньги, письма покупателям и внешние
 * коммерческие операции не выполняются.
 */
final class TestRunner
{
    /** @var (callable(): bool)|null */
    private $isCancelled = null;

    public function __construct(
        private readonly HostChecks $host,
        private readonly UpdateStorage $updates,
    ) {
    }

    /** @return array{enabled: bool, connection: string|null, separate_database: bool, fully_isolated: bool, note: string} */
    public function sandboxEnvironment(): array
    {
        $enabled = (bool) config('qa.sandbox_enabled', false);
        $sb = (string) config('database.connections.qa_sandbox.database', '');
        $prod = (string) config('database.connections.mysql.database', '');
        $separate = $sb !== '' && $prod !== '' && $sb !== $prod;
        $fullyIsolated = $enabled && $separate && ! in_array($sb, ['nabilet', 'nabilet_test_suite', 'mysql', 'information_schema'], true);

        return [
            'enabled' => $enabled,
            'connection' => $fullyIsolated ? 'qa_sandbox' : null,
            'separate_database' => $separate,
            'fully_isolated' => $fullyIsolated,
            'note' => $fullyIsolated
                ? 'Sandbox включён: тесты с изменением данных работают в отдельной БД qa_sandbox.'
                : 'Sandbox НЕ подтверждён: сценарии с изменением данных недоступны (код SANDBOX_NOT_CONFIGURED). Системная диагностика работает всегда.',
        ];
    }

    /**
     * Выполнить сценарий. `$onStep` вызывается после каждого шага.
     *
     * @param  callable(string, array<string, mixed>): void  $onStep
     * @param  (callable(): bool)|null  $isCancelled  возвращает true, если запуск отменён
     * @return array{ok: bool, scenario: string, mode: string, steps: list<array{label:string, state:string, detail:string}>, error: string|null, error_message: string|null}
     */
    public function run(string $scenarioId, callable $onStep, ?callable $isCancelled = null): array
    {
        $scenario = TestScenarioRegistry::get($scenarioId);
        if ($scenario === null) {
            return [
                'ok' => false,
                'scenario' => $scenarioId,
                'mode' => '',
                'steps' => [],
                'error' => null,
                'error_message' => 'SCENARIO_UNKNOWN: сценарий не зарегистрирован (' . $scenarioId . ').',
            ];
        }

        $mode = (string) $scenario['mode'];
        $steps = [];
        foreach ($scenario['steps'] as $label) {
            $steps[] = ['label' => $label, 'state' => 'pending', 'detail' => ''];
        }

        $fail = static function (string $message) use ($scenarioId, $mode, $steps): array {
            return [
                'ok' => false,
                'scenario' => $scenarioId,
                'mode' => $mode,
                'steps' => $steps,
                'error' => null,
                'error_message' => $message,
            ];
        };

        $this->isCancelled = $isCancelled;
        $prevDefault = (string) config('database.default', 'mysql');
        $sandboxActivated = false;

        try {
            // Подготовка sandbox выполняется ВНУТРИ защищённого блока: любое
            // исключение (включая migrate:fresh) гарантированно проходит через
            // finally, который восстанавливает исходную конфигурацию соединения.
            if ($mode === TestScenarioRegistry::MODE_SANDBOX) {
                $env = $this->sandboxEnvironment();
                if (! $env['enabled'] || $env['connection'] === null) {
                    foreach ($steps as $i => $step) {
                        $steps[$i]['state'] = 'failed';
                        $steps[$i]['detail'] = 'sandbox не настроен';
                    }

                    return $fail('SANDBOX_NOT_CONFIGURED: ' . $env['note']);
                }
                $sandboxActivated = true;
                $this->activateSandbox($scenarioId, $steps, $onStep);
            }

            $runner = match ($scenarioId) {
                'diagnostics.homepage' => fn (): array => $this->diagnosticsHomepage($steps, $onStep),
                'diagnostics.api_health' => fn (): array => $this->diagnosticsApiHealth($steps, $onStep),
                'diagnostics.database_invariants' => fn (): array => $this->diagnosticsDatabaseInvariants($steps, $onStep),
                'diagnostics.scheduler_heartbeat' => fn (): array => $this->diagnosticsScheduler($steps, $onStep),
                'diagnostics.backup_recent' => fn (): array => $this->diagnosticsBackup($steps, $onStep),
                'diagnostics.frontend_assets' => fn (): array => $this->diagnosticsAssets($steps, $onStep),
                'diagnostics.storage_writable' => fn (): array => $this->diagnosticsStorage($steps, $onStep),
                'sandbox.ticket_purchase' => fn (): array => $this->sandboxTicketPurchase($steps, $onStep),
                'sandbox.event_crud' => fn (): array => $this->sandboxEventCrud($steps, $onStep),
                'sandbox.queue_roundtrip' => fn (): array => $this->sandboxQueueRoundtrip($steps, $onStep),
                'sandbox.backup_create_verify' => fn (): array => $this->sandboxBackupCreateVerify($steps, $onStep),
                default => null,
            };

            if ($runner === null) {
                return $fail('SCENARIO_NOT_IMPLEMENTED: ' . $scenarioId);
            }

            return $runner();
        } catch (\Throwable $e) {
            if (str_contains($e->getMessage(), 'TEST_CANCELLED')) {
                return $fail('TEST_CANCELLED');
            }
            $steps[] = ['label' => 'Исключение', 'state' => 'failed', 'detail' => $e->getMessage()];

            return $fail('RUNNER_EXCEPTION: ' . $e->getMessage());
        } finally {
            $this->isCancelled = null;
            // Восстановить исходную конфигурацию соединения: sandbox-переключение
            // не должно «протекать» в оставшуюся часть процесса и воркера.
            if ($sandboxActivated) {
                config(['database.default' => $prevDefault]);
                DB::purge('qa_sandbox');
                DB::purge($prevDefault);
            }
        }
    }

    /**
     * Отрицательный признак «настоящей» изоляции sandbox: отдельное соединение
     * `qa_sandbox` с БД, отличной от production, явное включение флага и
     * недопустимость типовых/служебных имён. Без подтверждения изменяющие
     * данные сценарии запрещены.
     */
    private function assertSandboxIsolation(): void
    {
        if (! (bool) config('qa.sandbox_enabled', false)) {
            throw new \RuntimeException('SANDBOX_ISOLATION_FAILED: NABILET_QA_SANDBOX не включён.');
        }
        $connection = (string) config('database.connections.qa_sandbox.database', '');
        $production = (string) config('database.connections.mysql.database', '');
        if ($connection === '' || $production === '' || $connection === $production) {
            throw new \RuntimeException(
                'SANDBOX_ISOLATION_FAILED: соединение qa_sandbox отсутствует или совпадает с production БД.'
            );
        }
        if (in_array($connection, ['nabilet', 'nabilet_test_suite', 'mysql', 'information_schema'], true)) {
            throw new \RuntimeException('SANDBOX_ISOLATION_FAILED: недопустимое имя sandbox БД: ' . $connection);
        }
    }

    /** @param callable(string, array<string, mixed>): void $onStep */
    private function activateSandbox(string $scenarioId, array &$steps, callable $onStep): void
    {
        // Техническая изоляция: default-соединение переключается на qa_sandbox,
        // и все сервисы приложения работают с тестовой БД. Перед переключением
        // подтверждаем, что это не production-соединение.
        $this->assertSandboxIsolation();
        config(['database.default' => 'qa_sandbox']);
        DB::purge('qa_sandbox');
        $this->assertSandboxIsolation();

        $onStep($scenarioId, ['state' => 'running', 'detail' => 'migrate:fresh qa_sandbox']);
        try {
            Artisan::call('migrate:fresh', ['--database' => 'qa_sandbox', '--force' => true]);
        } catch (\Throwable $e) {
            throw new \RuntimeException('SANDBOX_PREPARE_FAILED: ' . $e->getMessage());
        }
        $onStep($scenarioId, ['state' => 'done', 'detail' => 'БД sandbox готова']);
    }

    /**
     * @param  list<array{label:string, state:string, detail:string}>  $steps
     * @return array{ok: bool, scenario: string, mode: string, steps: list<array{label:string, state:string, detail:string}>, error: string|null}
     */
    private function finish(array $steps, string $scenarioId, string $mode, ?string $error = null): array
    {
        $allOk = $error === null;
        foreach ($steps as $step) {
            // Обязательные шаги не могут оставаться pending: тест успешен только
            // когда каждый шаг дошёл до done.
            if (in_array($step['state'], ['failed', 'pending'], true)) {
                $allOk = false;
                $error = $error ?? ($step['state'] === 'pending' ? 'шаг остался pending: ' . $step['label'] : $step['detail']);
            }
        }

        return [
            'ok' => $allOk,
            'scenario' => $scenarioId,
            'mode' => $mode,
            'steps' => $steps,
            'error' => $error,
            'error_message' => $error,
        ];
    }

    /** @param callable(string, array<string, mixed>): void $onStep */
    private function step(array &$steps, int $index, string $state, string $detail = '', ?callable $onStep = null, ?string $scenarioId = null): void
    {
        if ($this->isCancelled !== null && ($this->isCancelled)()) {
            throw new \RuntimeException('TEST_CANCELLED');
        }
        $steps[$index]['state'] = $state;
        if ($detail !== '') {
            $steps[$index]['detail'] = $detail;
        }
        if ($onStep !== null && $scenarioId !== null) {
            $onStep($scenarioId, ['state' => $state, 'detail' => $detail]);
        }
    }

    /** @param list<array{label:string, state:string, detail:string}> $steps */
    private function diagnosticsHomepage(array $steps, callable $onStep): array
    {
        $this->step($steps, 0, 'running', '', $onStep, 'diagnostics.homepage');
        $response = app()->handle(Request::create('/', 'GET'));
        $ok = $response->getStatusCode() === 200 && str_contains((string) $response->getContent(), '<div id="app">');
        $this->step($steps, 0, $ok ? 'done' : 'failed', 'HTTP ' . $response->getStatusCode(), $onStep, 'diagnostics.homepage');
        $this->step($steps, 1, $ok ? 'done' : 'failed', $ok ? 'оболочка содержит #app' : 'нет #app', $onStep, 'diagnostics.homepage');

        return $this->finish($steps, 'diagnostics.homepage', TestScenarioRegistry::MODE_DIAGNOSTICS);
    }

    /** @param list<array{label:string, state:string, detail:string}> $steps */
    private function diagnosticsApiHealth(array $steps, callable $onStep): array
    {
        $this->step($steps, 0, 'running', '', $onStep, 'diagnostics.api_health');
        $response = app()->handle(Request::create('/api/v1/health', 'GET'));
        $ok = $response->getStatusCode() === 200;
        $detail = 'HTTP ' . $response->getStatusCode();
        if ($ok) {
            $payload = json_decode((string) $response->getContent(), true);
            $ok = is_array($payload) && ($payload['status'] ?? $payload['ok'] ?? '') !== '';
            $detail .= $ok ? ' JSON ok' : ' JSON без статуса';
        }
        $this->step($steps, 0, 'done', $detail, $onStep, 'diagnostics.api_health');
        $this->step($steps, 1, $ok ? 'done' : 'failed', $ok ? 'health отвечает' : 'health не отвечает', $onStep, 'diagnostics.api_health');

        return $this->finish($steps, 'diagnostics.api_health', TestScenarioRegistry::MODE_DIAGNOSTICS);
    }

    /** @param list<array{label:string, state:string, detail:string}> $steps */
    private function diagnosticsDatabaseInvariants(array $steps, callable $onStep): array
    {
        try {
            $database = (string) config('database.connections.mysql.database', '');
            $tableCount = (int) DB::table('information_schema.tables')
                ->where('table_schema', $database)
                ->where('table_type', 'BASE TABLE')
                ->count();
            $stepOk = $tableCount >= 90;
            $this->step($steps, 0, $stepOk ? 'done' : 'failed', $tableCount . ' таблиц (ожидается ≥90)', $onStep, 'diagnostics.database_invariants');

            $migrations = 0;
            try {
                $migrations = (int) DB::table('migrations')->count();
            } catch (\Throwable) {
                $migrations = 0;
            }
            $this->step($steps, 1, $migrations > 0 ? 'done' : 'failed', $migrations . ' применено', $onStep, 'diagnostics.database_invariants');

            $triggers = (int) DB::table('information_schema.triggers')
                ->where('trigger_schema', $database)
                ->count();
            $this->step($steps, 2, $triggers >= 2 ? 'done' : 'failed', $triggers . ' триггера', $onStep, 'diagnostics.database_invariants');

            return $this->finish($steps, 'diagnostics.database_invariants', TestScenarioRegistry::MODE_DIAGNOSTICS);
        } catch (\Throwable $e) {
            return $this->finish($steps, 'diagnostics.database_invariants', TestScenarioRegistry::MODE_DIAGNOSTICS, 'DB_QUERY_FAILED: ' . $e->getMessage());
        }
    }

    /** @param list<array{label:string, state:string, detail:string}> $steps */
    private function diagnosticsScheduler(array $steps, callable $onStep): array
    {
        $fresh = $this->updates->heartbeatFresh(180);
        $this->step($steps, 0, 'done', $fresh ? 'heartbeat свежий' : 'heartbeat устарел', $onStep, 'diagnostics.scheduler_heartbeat');
        $this->step($steps, 1, $fresh ? 'done' : 'failed', $fresh ? 'cron работает' : 'cron не запускался за 3 минуты', $onStep, 'diagnostics.scheduler_heartbeat');

        return $this->finish($steps, 'diagnostics.scheduler_heartbeat', TestScenarioRegistry::MODE_DIAGNOSTICS);
    }

    /** @param list<array{label:string, state:string, detail:string}> $steps */
    private function diagnosticsBackup(array $steps, callable $onStep): array
    {
        $backup = $this->host->lastBackup();
        $file = (string) ($backup['file'] ?? '');
        $ok = $file !== '';
        $this->step($steps, 0, $ok ? 'done' : 'failed', $ok ? 'копия: ' . $file : 'копий нет', $onStep, 'diagnostics.backup_recent');
        $this->step($steps, 1, $ok ? 'done' : 'failed', $ok ? 'давность: ' . ($backup['age_hours'] ?? '?') . ' ч' : '—', $onStep, 'diagnostics.backup_recent');

        return $this->finish($steps, 'diagnostics.backup_recent', TestScenarioRegistry::MODE_DIAGNOSTICS);
    }

    /** @param list<array{label:string, state:string, detail:string}> $steps */
    private function diagnosticsAssets(array $steps, callable $onStep): array
    {
        $found = [];
        foreach ([base_path('public_html/assets'), base_path('dist/assets')] as $dir) {
            if (! is_dir($dir)) {
                continue;
            }
            $js = glob($dir . '/*.js');
            $css = glob($dir . '/*.css');
            if ($js !== [] && $css !== []) {
                $found[] = basename(dirname($dir)) . '/assets (' . count($js) . ' JS, ' . count($css) . ' CSS)';
            }
        }
        $ok = $found !== [];
        $this->step($steps, 0, $ok ? 'done' : 'failed', $ok ? implode('; ', $found) : 'public_html/assets пуст или отсутствует', $onStep, 'diagnostics.frontend_assets');
        $this->step($steps, 1, $ok ? 'done' : 'failed', $ok ? 'JS и CSS присутствуют' : 'нет JS/CSS', $onStep, 'diagnostics.frontend_assets');

        return $this->finish($steps, 'diagnostics.frontend_assets', TestScenarioRegistry::MODE_DIAGNOSTICS);
    }

    /** @param list<array{label:string, state:string, detail:string}> $steps */
    private function diagnosticsStorage(array $steps, callable $onStep): array
    {
        $paths = [storage_path(), storage_path('app/public'), base_path('bootstrap/cache')];
        $check = static fn (string $path): bool => is_writable($path);
        foreach ($paths as $i => $path) {
            $this->step($steps, $i, $check($path) ? 'done' : 'failed', $path, $onStep, 'diagnostics.storage_writable');
        }

        return $this->finish($steps, 'diagnostics.storage_writable', TestScenarioRegistry::MODE_DIAGNOSTICS);
    }

    /** @param list<array{label:string, state:string, detail:string}> $steps */
    private function sandboxTicketPurchase(array $steps, callable $onStep): array
    {
        $now = now()->toDateTimeString();
        $orgId = (int) DB::table('organizations')->insertGetId([
            'public_id' => \Nabilet\Modules\Core\Support\PublicId::generate(),
            'name' => 'QA Sandbox Org',
            'slug' => 'qa-sandbox-' . bin2hex(random_bytes(4)),
            'status' => PublicationStatus::ACTIVE,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->step($steps, 0, 'done', 'organization ' . $orgId, $onStep, 'sandbox.ticket_purchase');

        $eventId = (int) DB::table('events')->insertGetId([
            'public_id' => \Nabilet\Modules\Core\Support\PublicId::generate(),
            'organization_id' => $orgId,
            'title' => 'QA Sandbox Event',
            'slug' => 'qa-event-' . bin2hex(random_bytes(4)),
            'status' => 'published',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $venueId = (int) DB::table('venues')->insertGetId([
            'public_id' => \Nabilet\Modules\Core\Support\PublicId::generate(),
            'organization_id' => $orgId,
            'name' => 'QA Venue',
            'slug' => 'qa-venue-' . bin2hex(random_bytes(4)),
            'status' => PublicationStatus::ACTIVE,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('venues')->where('id', $venueId)->update(['hall_name' => 'QA Hall']);
        $hallId = $venueId;
        $schemaVersionId = (int) DB::table('hall_schema_versions')->insertGetId([
            'public_id' => \Nabilet\Modules\Core\Support\PublicId::generate(),
            'organization_id' => $orgId,
            'hall_id' => $hallId,
            'venue_id' => $hallId,
            'version' => 1,
            'status' => 'published',
            'published_at' => $now,
            'schema_json' => json_encode(['rows' => []]),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $sessionId = (int) DB::table('sessions')->insertGetId([
            'public_id' => \Nabilet\Modules\Core\Support\PublicId::generate(),
            'organization_id' => $orgId,
            'event_id' => $eventId,
            'venue_id' => $venueId,
            'hall_id' => $hallId,
            'schema_version_id' => $schemaVersionId,
            'starts_at' => now()->addWeek()->toDateTimeString(),
            'timezone' => 'UTC',
            'status' => 'on_sale',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $zoneId = (int) DB::table('standing_zones')->insertGetId([
            'public_id' => \Nabilet\Modules\Core\Support\PublicId::generate(),
            'schema_version_id' => $schemaVersionId,
            'organization_id' => $orgId,
            'name' => 'Zone',
            'capacity' => 10,
            'price_amount' => 5_000_000,
            'currency' => 'RUB',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $inventoryId = (int) DB::table('inventory_items')->insertGetId([
            'public_id' => \Nabilet\Modules\Core\Support\PublicId::generate(),
            'organization_id' => $orgId,
            'session_id' => $sessionId,
            'type' => 'standing',
            'standing_zone_id' => $zoneId,
            'price_amount' => 5_000_000,
            'currency' => 'RUB',
            'capacity' => 10,
            'available_quantity' => 10,
            'status' => 'available',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->step($steps, 1, 'done', 'лава сценария на месте', $onStep, 'sandbox.ticket_purchase');

        try {
            $orders = app(\Nabilet\Modules\Orders\Services\OrderService::class);
            $order = $orders->createOrder([
                'organization_id' => $orgId,
                'customer_email' => 'qa-sandbox@example.test',
                'items' => [['inventory_item_id' => $inventoryId, 'quantity' => 1]],
            ]);
            $orders->markAwaitingPayment($order);
            $orders->markPaid($order->fresh());
            $this->step($steps, 2, 'done', 'order ' . $order->id, $onStep, 'sandbox.ticket_purchase');
            $this->step($steps, 3, 'done', 'оплата через коммерческий путь (без внешнего списания)', $onStep, 'sandbox.ticket_purchase');
        } catch (\Throwable $e) {
            return $this->finish($steps, 'sandbox.ticket_purchase', TestScenarioRegistry::MODE_SANDBOX, 'ORDER_FLOW_FAILED: ' . $e->getMessage());
        }

        try {
            $tickets = app(\Nabilet\Modules\Tickets\Services\TicketService::class)->issueTicketsForOrder($order->fresh());
            $this->assertCount(1, $tickets);
            $ticket = $tickets[0];
            $this->step($steps, 4, 'done', 'ticket ' . $ticket->ticket_number, $onStep, 'sandbox.ticket_purchase');
        } catch (\Throwable $e) {
            return $this->finish($steps, 'sandbox.ticket_purchase', TestScenarioRegistry::MODE_SANDBOX, 'TICKET_ISSUE_FAILED: ' . $e->getMessage());
        }

        $qrOk = false;
        try {
            $qrOk = app(\Nabilet\Modules\Tickets\Services\QrSignerFactory::class)->make()
                ->verify((string) $ticket->qr_payload) !== null;
        } catch (\Throwable) {
            $qrOk = false;
        }
        $this->step($steps, 5, $qrOk ? 'done' : 'failed', $qrOk ? 'подпись QR подтверждена' : 'подпись QR не подтвердилась', $onStep, 'sandbox.ticket_purchase');

        $scan = app(\Nabilet\Modules\Tickets\Services\TicketScanService::class)->scan(
            (int) $ticket->id,
            $sessionId,
            $orgId,
            null,
            (string) $ticket->qr_payload,
            'qa-scan-' . bin2hex(random_bytes(4)),
            new \DateTimeImmutable(),
        );
        $firstOk = (bool) $scan['success'];
        $this->step($steps, 6, $firstOk ? 'done' : 'failed', $firstOk ? 'проход зафиксирован' : ($scan['reason'] ?? 'проход отклонён'), $onStep, 'sandbox.ticket_purchase');

        $second = app(\Nabilet\Modules\Tickets\Services\TicketScanService::class)->scan(
            (int) $ticket->id,
            $sessionId,
            $orgId,
            null,
            (string) $ticket->qr_payload,
            'qa-scan-' . bin2hex(random_bytes(4)),
            new \DateTimeImmutable(),
        );
        $secondOk = $second['success'] === false || ($second['replay'] ?? false) === true;
        $this->step($steps, 7, $secondOk ? 'done' : 'failed', $secondOk ? 'повторный скан блокирован' : ($second['reason'] ?? 'повтор допущен'), $onStep, 'sandbox.ticket_purchase');

        return $this->finish($steps, 'sandbox.ticket_purchase', TestScenarioRegistry::MODE_SANDBOX);
    }

    /** @param list<array{label:string, state:string, detail:string}> $steps */
    private function sandboxEventCrud(array $steps, callable $onStep): array
    {
        try {
            $orgId = (int) DB::table('organizations')->insertGetId([
                'public_id' => \Nabilet\Modules\Core\Support\PublicId::generate(),
                'name' => 'QA Event Org',
                'slug' => 'qa-event-org-' . bin2hex(random_bytes(4)),
                'status' => PublicationStatus::ACTIVE,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->step($steps, 0, 'done', 'organization ' . $orgId, $onStep, 'sandbox.event_crud');

            $eventId = (int) DB::table('events')->insertGetId([
                'public_id' => \Nabilet\Modules\Core\Support\PublicId::generate(),
                'organization_id' => $orgId,
                'title' => 'QA CRUD Event',
                'slug' => 'qa-crud-' . bin2hex(random_bytes(4)),
                'status' => 'draft',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->step($steps, 1, 'done', 'event ' . $eventId, $onStep, 'sandbox.event_crud');

            $row = DB::table('events')->where('id', $eventId)->first();
            $ok = $row !== null && (string) $row->title === 'QA CRUD Event';
            $this->step($steps, 2, $ok ? 'done' : 'failed', $ok ? 'мероприятие читается' : 'мероприятие не читается', $onStep, 'sandbox.event_crud');

            return $this->finish($steps, 'sandbox.event_crud', TestScenarioRegistry::MODE_SANDBOX);
        } catch (\Throwable $e) {
            return $this->finish($steps, 'sandbox.event_crud', TestScenarioRegistry::MODE_SANDBOX, 'EVENT_CRUD_FAILED: ' . $e->getMessage());
        }
    }

    /** @param list<array{label:string, state:string, detail:string}> $steps */
    private function sandboxQueueRoundtrip(array $steps, callable $onStep): array
    {
        $probe = storage_path('framework/qa/probe-' . bin2hex(random_bytes(6)) . '.txt');
        \Illuminate\Support\Facades\Queue::push(new \Nabilet\Modules\QA\Jobs\QueueProbeJob($probe));
        $this->step($steps, 0, 'done', 'задача поставлена', $onStep, 'sandbox.queue_roundtrip');

        $executed = false;
        try {
            Artisan::call('queue:work', ['--once' => true, '--stop-when-empty' => true, '--max-time' => 15]);
            $executed = is_file($probe);
        } catch (\Throwable) {
            $executed = false;
        }
        @unlink($probe);
        $this->step($steps, 1, $executed ? 'done' : 'failed', $executed ? 'задача исполнена воркером' : 'воркер не исполнил задачу', $onStep, 'sandbox.queue_roundtrip');

        return $this->finish($steps, 'sandbox.queue_roundtrip', TestScenarioRegistry::MODE_SANDBOX);
    }

    /** @param list<array{label:string, state:string, detail:string}> $steps */
    private function sandboxBackupCreateVerify(array $steps, callable $onStep): array
    {
        try {
            $backup = app(YandexDiskBackupService::class)->createFullBackupLocal(false);
            $this->step($steps, 0, 'done', 'копия ' . $backup['name'], $onStep, 'sandbox.backup_create_verify');

            $verifier = new BackupVerifier((string) config('nabilet.backup.encryption_key', ''));
            $verified = $verifier->verify($backup['path']);
            $this->step($steps, 1, $verified['ok'] ? 'done' : 'failed', $verified['ok'] ? 'копия проверена' : 'копия не прошла проверку', $onStep, 'sandbox.backup_create_verify');
            @unlink($backup['path']);

            return $this->finish($steps, 'sandbox.backup_create_verify', TestScenarioRegistry::MODE_SANDBOX);
        } catch (\Throwable $e) {
            return $this->finish($steps, 'sandbox.backup_create_verify', TestScenarioRegistry::MODE_SANDBOX, 'BACKUP_FLOW_FAILED: ' . $e->getMessage());
        }
    }

    private function assertCount(int $expected, array $actual): void
    {
        if (count($actual) !== $expected) {
            throw new \RuntimeException('Ожидалось ' . $expected . ', получено ' . count($actual));
        }
    }
}
