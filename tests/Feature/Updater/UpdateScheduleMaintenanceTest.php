<?php

declare(strict_types=1);

namespace Tests\Feature\Updater;

use Carbon\Carbon;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Nabilet\Modules\Updater\Services\UpdateApplier;
use Nabilet\Modules\Updater\Services\UpdateJournal;
use Nabilet\Modules\Updater\Services\UpdateOrchestrator;
use Nabilet\Modules\Updater\Services\UpdateStorage;
use Tests\TestCase;

/**
 * Регрессия Pull Deploy на Timeweb (сборка 51659821520, commit c79f5096f296):
 * `applying` включает режим обслуживания до замены файлов, а Laravel не
 * запускает события расписания без `evenInMaintenanceMode()`. Тик переставал
 * выполняться, запись навсегда оставалась в `migrating`/`swap_done`, сайт — 503.
 *
 * Здесь полный сценарий и восстановление после прерывания проверяются через
 * реальный `schedule:run` и загруженные из `routes/console.php` события, а не
 * прямыми вызовами `update:tick`. Исполнение события подменено на in-process
 * вызов `Kernel::call('nabilet:update:tick')` (реальный Symfony Process не видит
 * `Http::fake()` и подмену корня сайта); фильтр maintenance, withoutOverlapping
 * и весь оркестратор при этом настоящие.
 */
final class UpdateScheduleMaintenanceTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $createdPaths = [];

    /** @var list<int> */
    private array $updateIds = [];

    /** @var list<string> */
    private array $fixtureRoots = [];

    private bool $installLockExisted = false;

    private bool $recoveryScriptExisted = false;

    private bool $heartbeatExisted = false;

    private ?string $probeMigration = null;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow();
        app(MaintenanceMode::class)->deactivate();

        $storage = app(UpdateStorage::class);
        $this->installLockExisted = is_file(storage_path('install.lock'));
        $this->recoveryScriptExisted = is_file($storage->recoveryScript());
        $this->heartbeatExisted = is_file($storage->heartbeatFile());

        $this->app->instance(Schedule::class, $this->inProcessSchedule());
        Facade::clearResolvedInstance(Schedule::class);
        // RefreshDatabase мог прогреть консольное ядро до подмены Schedule;
        // загружаем определения расписания в наш экземпляр (exec дедуплицирует).
        require base_path('routes/console.php');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        app(MaintenanceMode::class)->deactivate();

        $storage = app(UpdateStorage::class);
        @unlink(storage_path('app/updates/local-backup.json'));
        @unlink(storage_path('framework/testing/update-probe-ran'));
        foreach ($this->createdPaths as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        foreach ($this->updateIds as $id) {
            $storage->deleteTree($storage->base($id));
        }
        foreach ($this->fixtureRoots as $root) {
            $storage->deleteTree($root);
        }
        if ($this->probeMigration !== null) {
            if (is_file($this->probeMigration)) {
                @unlink($this->probeMigration);
            }
            $name = basename($this->probeMigration, '.php');
            try {
                DB::table('migrations')->where('migration', $name)->delete();
            } catch (\Throwable) {
                // Транзакция RefreshDatabase может быть уже откатана.
            }
            $this->probeMigration = null;
        }
        if (! $this->installLockExisted) {
            @unlink(storage_path('install.lock'));
        }
        if (! $this->recoveryScriptExisted) {
            $script = $storage->recoveryScript();
            if (is_file($script)) {
                @unlink($script);
            }
            $dir = dirname($script);
            if (is_dir($dir) && count(scandir($dir) ?: []) <= 2) {
                @rmdir($dir);
            }
        }
        if (! $this->heartbeatExisted) {
            @unlink($storage->heartbeatFile());
        }

        parent::tearDown();
    }

    public function test_update_tick_runs_in_maintenance_and_keeps_overlap_protection(): void
    {
        app(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        $tick = null;
        foreach (app(Schedule::class)->events() as $event) {
            if (str_contains((string) $event->command, 'nabilet:update:tick')) {
                $tick = $event;
                break;
            }
        }

        $this->assertNotNull($tick, 'Событие nabilet:update:tick должно быть в расписании');
        $this->assertTrue($tick->runsInMaintenanceMode());
        $this->assertTrue($tick->withoutOverlapping);
        $this->assertSame(5, $tick->expiresAt);
    }

    public function test_full_update_runs_through_schedule_run_during_maintenance_and_site_returns_200(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-24 12:00:00'));
        $root = $this->makeSiteRoot();
        $this->prepareHost($root);

        $version = '9.9.9';
        $commit = str_repeat('d', 40);
        $zip = $this->makeUpdateZip($version, $commit);
        $sha = (string) hash_file('sha256', $zip);

        $this->artisan('nabilet:update:apply', [
            'archive' => $zip,
            '--sha256' => $sha,
        ])->assertExitCode(0);

        $row = DB::table('system_updates')->orderByDesc('id')->first();
        $this->assertNotNull($row);
        $id = (int) $row->id;
        $this->updateIds[] = $id;
        $this->createdPaths[] = app(UpdateStorage::class)->uploads() . '/' . $sha . '.zip';
        $this->assertSame('preparing', (string) $row->status);

        $this->fakeSiteHttp($version, $commit);

        // Тик 1: подготовка (архив → staging → ready). Обслуживание ещё выключено.
        $this->runSchedule();
        $this->assertSame('ready', $this->statusOf($id));
        $this->assertFalse(app(MaintenanceMode::class)->active());

        // Тик 2: подмена файлов в фикстурном корне; maintenance включается.
        Carbon::setTestNow(now()->addMinute());
        $this->runSchedule();
        $this->assertSame('migrating', $this->statusOf($id));
        $this->assertTrue(app(MaintenanceMode::class)->active(), 'После подмены сайт закрыт режимом обслуживания');
        $this->assertSame('<?php // new app', file_get_contents($root . '/app/new.php'));
        $this->getJson('/api/v1/health')->assertStatus(503);

        // Миграция без DDL (чтобы не ломать транзакцию RefreshDatabase), которая
        // обязана выполниться тиком в режиме обслуживания на MySQL 5.7 и 8.4.
        $migrationName = '2099_12_31_235959_update_maintenance_probe';
        $this->probeMigration = database_path('migrations/' . $migrationName . '.php');
        file_put_contents($this->probeMigration, <<<'PHP'
<?php

use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $dir = storage_path('framework/testing');
        if (! is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        file_put_contents($dir . '/update-probe-ran', 'ok');
    }

    public function down(): void
    {
    }
};
PHP
        );
        $marker = storage_path('framework/testing/update-probe-ran');
        @unlink($marker);

        // Тик 3: выполняется, хотя включён режим обслуживания (регрессия 503/migrating).
        Carbon::setTestNow(now()->addMinute());
        $this->runSchedule();
        $this->assertSame('verifying', $this->statusOf($id));
        $this->assertTrue(app(MaintenanceMode::class)->active());
        $this->assertTrue(is_file($marker), 'migrate --force должен выполнить миграцию в режиме обслуживания');
        $this->assertTrue(DB::table('migrations')->where('migration', $migrationName)->exists());
        @unlink($marker);

        // Тик 4: проверка с обходной cookie, снятие обслуживания, повторная
        // полная публичная проверка → done, сайт отвечает 200.
        Carbon::setTestNow(now()->addMinute());
        $this->runSchedule();
        $this->assertSame('done', $this->statusOf($id));
        $row = DB::table('system_updates')->where('id', $id)->first();
        $this->assertNotNull($row);
        $this->assertNotNull($row->finished_at);
        $this->assertNull($row->error);
        $this->assertFalse(app(MaintenanceMode::class)->active(), 'После успеха режим обслуживания обязан быть снят');
        $this->getJson('/api/v1/health')->assertOk();
    }

    public function test_interrupted_preparing_step_is_resumed_and_terminates_with_a_reason(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-24 12:00:00'));
        $this->prepareHost($this->makeSiteRoot());
        $id = $this->createUpdate([
            'status' => 'preparing',
            'step' => 'created',
            'locked_at' => now()->subMinutes(20),
            'updated_at' => now()->subMinutes(20),
            'artifact' => str_repeat('a', 64) . '.zip',
            'artifact_sha256' => str_repeat('a', 64),
        ]);

        $this->runSchedule();

        $row = DB::table('system_updates')->where('id', $id)->first();
        $this->assertNotNull($row);
        $this->assertSame('failed', (string) $row->status);
        $this->assertNotNull($row->error);
        $this->assertFalse(app(MaintenanceMode::class)->active());
    }

    public function test_interrupted_ready_step_is_resumed_by_schedule_run(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-24 12:00:00'));
        $root = $this->makeSiteRoot();
        $this->prepareHost($root);
        $id = $this->createUpdate([
            'status' => 'ready',
            'step' => 'staged',
            'locked_at' => now()->subMinutes(20),
            'updated_at' => now()->subMinutes(20),
        ]);
        $this->stageNewCode($id, '9.9.9', str_repeat('e', 40));

        $this->runSchedule();

        $row = DB::table('system_updates')->where('id', $id)->first();
        $this->assertNotNull($row);
        $this->assertSame('migrating', (string) $row->status);
        $this->assertTrue(app(MaintenanceMode::class)->active());
        $this->assertSame('<?php // new app', file_get_contents($root . '/app/new.php'));
        $this->assertFileDoesNotExist($root . '/app/old.php');
    }

    public function test_interrupted_applying_is_automatically_rolled_back_while_in_maintenance(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-24 12:00:00'));
        $root = $this->makeSiteRoot();
        $this->prepareHost($root);
        $id = $this->createUpdate(['status' => 'ready', 'step' => 'staged']);
        $this->stageNewCode($id, '9.9.9', str_repeat('f', 40));

        // Подмена файлов прошла, но процесс убит до следующего тика.
        app(UpdateApplier::class)->apply($id, $root);
        $this->assertTrue(app(MaintenanceMode::class)->active());
        DB::table('system_updates')->where('id', $id)->update([
            'status' => 'applying',
            'step' => 'swapping',
            'locked_at' => now()->subMinutes(20),
            'updated_at' => now()->subMinutes(20),
            'started_at' => now()->subMinutes(20),
            'finished_at' => null,
        ]);

        // Первый тик: обнаружение прерывания → auto_rollback → rolling_back.
        $this->runSchedule();
        $this->assertSame('rolling_back', $this->statusOf($id));
        $this->assertTrue(app(MaintenanceMode::class)->active(), 'До завершения отката обслуживание остаётся включённым');

        // Второй тик: откат файлов завершается и снимает обслуживание.
        Carbon::setTestNow(now()->addMinute());
        $this->runSchedule();
        $row = DB::table('system_updates')->where('id', $id)->first();
        $this->assertNotNull($row);
        $this->assertSame('rolled_back', (string) $row->status);
        $this->assertNotNull($row->finished_at);
        $this->assertFalse(app(MaintenanceMode::class)->active());
        $this->assertSame('old app code', (string) @file_get_contents($root . '/app/old.php'));
        $this->assertFileDoesNotExist($root . '/app/new.php');
        $this->getJson('/api/v1/health')->assertOk();
    }

    public function test_interrupted_migrating_is_detected_and_automatic_rollback_waits_for_database_restore(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-24 12:00:00'));
        $this->prepareHost($this->makeSiteRoot());
        $id = $this->createUpdate([
            'status' => 'migrating',
            'step' => 'swap_done',
            'locked_at' => now()->subMinutes(20),
            'updated_at' => now()->subMinutes(20),
            'started_at' => now()->subMinutes(20),
        ]);
        app(UpdateJournal::class)->record($id, 'migrate', [
            'status' => 'started',
            'from_version' => '1.17.18',
            'to_version' => '9.9.9',
        ]);
        app(MaintenanceMode::class)->activate(['secret' => 'test-secret', 'time' => time()]);

        $this->runSchedule();

        $row = DB::table('system_updates')->where('id', $id)->first();
        $this->assertNotNull($row);
        $this->assertSame('failed_after_swap', (string) $row->status);
        $this->assertSame('interrupted_by_process_exit', (string) $row->step);
        $this->assertStringContainsString('прервано', (string) $row->error);
        $this->assertTrue(app(MaintenanceMode::class)->active(), 'Незавершённые миграции нельзя закрывать автоматически');

        $diag = app(UpdateOrchestrator::class)->diagnostics();
        $this->assertTrue($diag['stuck']);
        $this->assertContains('ROLLBACK_PENDING', $diag['reasons']);
        $this->assertSame('DB_RESTORE_OR_ROLLBACK_CHECK', $diag['next_action']);

        // Следующий тик не откатывает файлы поверх начатых миграций.
        Carbon::setTestNow(now()->addMinute());
        $this->runSchedule();
        $this->assertSame('failed_after_swap', $this->statusOf($id));
        $this->assertTrue(app(MaintenanceMode::class)->active());
    }

    public function test_interrupted_verifying_is_retried_and_completes_while_in_maintenance(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-24 12:00:00'));
        $root = $this->makeSiteRoot();
        $this->prepareHost($root);
        $version = '9.9.9';
        $commit = str_repeat('1', 40);

        // Подмена и миграции уже завершились: в фикстурном корне новый код.
        $this->writeFile($root . '/config/release.json', (string) json_encode([
            'version' => $version,
            'commit_sha' => $commit,
            'channel' => 'stable',
            'build_date' => '2026-12-24T00:00:00Z',
        ]));
        $this->writeFile($root . '/vendor/autoload.php', '<?php // new autoload');
        $this->writeFile($root . '/public_html/index.php', '<?php // new front');

        $id = $this->createUpdate([
            'status' => 'verifying',
            'step' => 'migrations_done',
            'to_version' => $version,
            'locked_at' => now()->subMinutes(20),
            'updated_at' => now()->subMinutes(20),
            'started_at' => now()->subMinutes(20),
        ]);
        app(UpdateJournal::class)->record($id, 'archive_identity', [
            'status' => 'done',
            'version' => $version,
            'commit' => $commit,
            'build_number' => 0,
            'channel' => 'stable',
        ]);
        app(UpdateJournal::class)->record($id, 'migrate', [
            'status' => 'done',
            'from_version' => '1.17.18',
            'to_version' => $version,
        ]);
        app(MaintenanceMode::class)->activate(['secret' => 'test-secret', 'time' => time()]);
        $this->fakeSiteHttp($version, $commit);

        $this->runSchedule();

        $row = DB::table('system_updates')->where('id', $id)->first();
        $this->assertNotNull($row);
        $this->assertSame('done', (string) $row->status);
        $this->assertFalse(app(MaintenanceMode::class)->active());
        $this->getJson('/api/v1/health')->assertOk();
        $this->assertContains('complete', array_column(app(UpdateJournal::class)->entries($id), 'op'));
    }

    public function test_interrupted_rolling_back_is_retried_by_schedule_run(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-24 12:00:00'));
        $root = $this->makeSiteRoot();
        $this->prepareHost($root);
        $id = $this->createUpdate(['status' => 'ready', 'step' => 'staged']);
        $this->stageNewCode($id, '9.9.9', str_repeat('2', 40));

        app(UpdateApplier::class)->apply($id, $root);
        DB::table('system_updates')->where('id', $id)->update([
            'status' => 'rolling_back',
            'step' => 'auto_rollback',
            'locked_at' => now()->subMinutes(20),
            'updated_at' => now()->subMinutes(20),
            'started_at' => now()->subMinutes(30),
            'finished_at' => null,
        ]);

        $this->runSchedule();

        $row = DB::table('system_updates')->where('id', $id)->first();
        $this->assertNotNull($row);
        $this->assertSame('rolled_back', (string) $row->status);
        $this->assertNotNull($row->finished_at);
        $this->assertFalse(app(MaintenanceMode::class)->active());
        $this->assertSame('old app code', (string) @file_get_contents($root . '/app/old.php'));
        $this->assertFileDoesNotExist($root . '/app/new.php');
        $this->getJson('/api/v1/health')->assertOk();
    }

    public function test_stuck_update_diagnostics_report_status_and_maintenance_reasons(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-24 12:00:00'));
        $id = $this->createUpdate([
            'status' => 'migrating',
            'step' => 'swap_done',
            'updated_at' => now()->subMinutes(20),
            'locked_at' => null,
        ]);
        app(MaintenanceMode::class)->activate(['secret' => 'x', 'time' => time()]);
        app(UpdateStorage::class)->touchHeartbeat();

        $diag = app(UpdateOrchestrator::class)->diagnostics();
        $this->assertTrue($diag['stuck']);
        $this->assertContains('UPDATE_STATUS_STALE', $diag['reasons']);
        $this->assertSame($id, $diag['update_id']);
        $this->assertSame('migrating', $diag['status']);
        $this->assertTrue($diag['maintenance']);
        $this->assertSame('CHECK_SCHEDULER_AND_RUN_TICK', $diag['next_action']);

        // Свежее активное обновление не считается зависшим.
        DB::table('system_updates')->where('id', $id)->update(['updated_at' => now()]);
        $fresh = app(UpdateOrchestrator::class)->diagnostics();
        $this->assertFalse($fresh['stuck']);

        // Режим обслуживания без активного обновления — тоже зависание.
        DB::table('system_updates')->where('id', $id)->update([
            'status' => 'done',
            'finished_at' => now(),
        ]);
        $orphan = app(UpdateOrchestrator::class)->diagnostics();
        $this->assertTrue($orphan['stuck']);
        $this->assertContains('MAINTENANCE_WITHOUT_ACTIVE_UPDATE', $orphan['reasons']);
        $this->assertSame('EMERGENCY_RECOVERY_OR_MAINTENANCE_OFF', $orphan['next_action']);
    }

    /**
     * Подменяет только запуск процесса события: фильтр обслуживания, мьютекс
     * withoutOverlapping и `Kernel::call` остаются настоящими. Остальные задачи
     * расписания в тесте не выполняются (SMTP, платежи, бэкапы и т.п.).
     */
    private function inProcessSchedule(): Schedule
    {
        return new class extends Schedule {
            public function exec($command, array $parameters = [])
            {
                if ($parameters !== []) {
                    $command .= ' ' . $this->compileParameters($parameters);
                }

                foreach ($this->events as $existing) {
                    if ((string) $existing->command === $command) {
                        return $existing;
                    }
                }

                $event = new class($this->eventMutex, $command, $this->timezone) extends Event {
                    protected function execute($container)
                    {
                        if (str_contains((string) $this->command, 'nabilet:update:tick')) {
                            return (int) $container->make(\Illuminate\Contracts\Console\Kernel::class)
                                ->call('nabilet:update:tick');
                        }

                        return 0;
                    }
                };

                $this->events[] = $event;
                $this->mergePendingAttributes($event);

                return $event;
            }
        };
    }

    private function runSchedule(): void
    {
        $this->artisan('schedule:run')->assertExitCode(0);
    }

    private function prepareHost(string $root): void
    {
        if (! is_file(storage_path('install.lock'))) {
            file_put_contents(storage_path('install.lock'), 'ok');
        }
        app(UpdateStorage::class)->touchHeartbeat();
        config([
            'updates.require_backup' => false,
            'updates.site_root' => $root,
            'updates.channel' => 'stable',
            // Сохраняем существующие каталоги обновлений в локальном окружении.
            'updates.keep_releases' => 100,
            'app.url' => 'https://site.example',
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function createUpdate(array $overrides = []): int
    {
        $id = (int) DB::table('system_updates')->insertGetId(array_merge([
            'from_version' => '1.17.18',
            'to_version' => '9.9.9',
            'source' => 'upload',
            'status' => 'preparing',
            'step' => 'created',
            'artifact' => 'release.zip',
            'artifact_sha256' => str_repeat('a', 64),
            'backup_status' => null,
            'actor_id' => 0,
            'started_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));
        $this->updateIds[] = $id;

        return $id;
    }

    private function statusOf(int $id): string
    {
        return (string) DB::table('system_updates')->where('id', $id)->value('status');
    }

    private function makeSiteRoot(): string
    {
        $root = sys_get_temp_dir() . '/nabilet-update-fixture-' . bin2hex(random_bytes(6));
        $this->fixtureRoots[] = $root;
        $this->writeFile($root . '/bootstrap/app.php', '<?php // old bootstrap');
        $this->writeFile($root . '/config/app.php', '<?php // old config');
        $this->writeFile($root . '/public/index.php', '<?php // old public');
        $this->writeFile($root . '/public_html/index.php', '<?php // old front');
        $this->writeFile($root . '/public_html/assets/app.js', '/* old asset */');
        $this->writeFile($root . '/vendor/autoload.php', '<?php // old autoload');
        $this->writeFile($root . '/artisan', '<?php // old artisan');
        $this->writeFile($root . '/app/old.php', 'old app code');
        if (! is_dir($root . '/bootstrap/cache')) {
            mkdir($root . '/bootstrap/cache', 0777, true);
        }

        return $root;
    }

    private function stageNewCode(int $id, string $version, string $commit): void
    {
        $staging = app(UpdateStorage::class)->staging($id);
        $this->writeFile($staging . '/bootstrap/app.php', '<?php // new bootstrap');
        $this->writeFile($staging . '/config/app.php', '<?php // new config');
        $this->writeFile($staging . '/config/release.json', (string) json_encode([
            'version' => $version,
            'commit_sha' => $commit,
            'channel' => 'stable',
            'build_date' => '2026-12-24T00:00:00Z',
        ]));
        $this->writeFile($staging . '/public/index.php', '<?php // new public');
        $this->writeFile($staging . '/public_html/index.php', '<?php // new front');
        $this->writeFile($staging . '/public_html/assets/app.js', '/* new asset */');
        $this->writeFile($staging . '/vendor/autoload.php', '<?php // new autoload');
        $this->writeFile($staging . '/artisan', '<?php // new artisan');
        $this->writeFile($staging . '/app/new.php', '<?php // new app');
    }

    private function makeUpdateZip(string $version, string $commit): string
    {
        $path = sys_get_temp_dir() . '/nabilet-update-' . bin2hex(random_bytes(6)) . '.zip';
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        $zip->addFromString('bootstrap/app.php', '<?php // new bootstrap');
        $zip->addFromString('config/app.php', '<?php // new config');
        $zip->addFromString('config/release.json', (string) json_encode([
            'version' => $version,
            'commit_sha' => $commit,
            'channel' => 'stable',
            'build_date' => '2026-12-24T00:00:00Z',
        ]));
        $zip->addFromString('public/index.php', '<?php // new public');
        $zip->addFromString('public_html/index.php', '<?php // new front');
        $zip->addFromString('public_html/assets/app.js', '/* new asset */');
        $zip->addFromString('vendor/autoload.php', '<?php // new autoload');
        $zip->addFromString('artisan', '<?php // new artisan');
        $zip->addFromString('app/new.php', '<?php // new app');
        $zip->close();
        $this->createdPaths[] = $path;

        return $path;
    }

    private function fakeSiteHttp(string $version, string $commit): void
    {
        $base = 'https://site.example';
        Http::fake([
            $base . '/api/v1/health' => Http::response([
                'status' => 'ok',
                'version' => $version,
                'commit' => $commit,
            ], 200),
            $base . '/' => Http::response(
                '<html><head><base href="/"></head><body><script src="/assets/app.js"></script></body></html>',
                200,
                ['Content-Type' => 'text/html'],
            ),
            $base . '/admin' => Http::response(
                '<html><head></head><body><script src="./assets/app.js"></script></body></html>',
                200,
                ['Content-Type' => 'text/html'],
            ),
            $base . '/assets/app.js' => Http::response('/* app */', 200, ['Content-Type' => 'application/javascript']),
            $base . '/.well-known/oauth-protected-resource' => Http::response(['resource' => $base . '/mcp'], 200),
            $base . '/.well-known/oauth-authorization-server' => Http::response(['issuer' => $base], 200),
            '*' => Http::response('unexpected', 404),
        ]);
    }

    private function writeFile(string $path, string $content): void
    {
        $dir = dirname($path);
        if (! is_dir($dir) && ! mkdir($dir, 0777, true) && ! is_dir($dir)) {
            $this->fail('Не удалось создать каталог: ' . $dir);
        }
        file_put_contents($path, $content);
    }
}
