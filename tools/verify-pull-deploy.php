<?php

declare(strict_types=1);

/**
 * HTTPS Pull Deploy invariants (dependency-free).
 *
 * Usage:
 *     php tools/verify-pull-deploy.php
 *
 * Запускается в CI-job `verify`. Проверяет, что автоматическое развёртывание на
 * виртуальном хостинге без входящего SSH не превратилось в:
 *   - вторую систему обновления рядом с `nabilet:update:apply`;
 *   - «скачай и выполни» (curl | bash, публичный эндпоинт, исполняющий команды);
 *   - обновление без подписи, без проверки SHA-256, без проверки канала и
 *     номера сборки;
 *   - установку development-сборок на production;
 *   - потерю `.env`, `APP_KEY`, БД, пользовательских файлов и настроек;
 *   - запуск Playwright раньше, чем на стенде подтверждён нужный commit SHA.
 *
 * Проверяется КОД, а не намерения: каждый пункт — конкретная строка в
 * конкретном файле.
 */

$root = str_replace('\\', '/', dirname(__DIR__));

$passed = 0;
$failed = 0;
$failures = [];

function check(string $label, bool $ok, string $detail = ''): void
{
    global $passed, $failed, $failures;
    if ($ok) {
        $passed++;
        echo "  OK   {$label}\n";

        return;
    }
    $failed++;
    $failures[] = $label . ($detail !== '' ? ' — ' . $detail : '');
    echo "  FAIL {$label}" . ($detail !== '' ? ' — ' . $detail : '') . "\n";
}

/** @return string */
function read(string $path): string
{
    return is_file($path) ? (string) file_get_contents($path) : '';
}

/** Только код: блочные и строчные комментарии вырезаны. */
function code(string $source): string
{
    return (string) preg_replace(['~/\*.*?\*/~s', '~//[^\n]*~'], '', $source);
}

echo "\nNABILET — HTTPS Pull Deploy invariants\n";
echo str_repeat('-', 70), "\n\n";

// ── Файлы ───────────────────────────────────────────────────────────────────
$paths = [
    'pull command' => '/app/Modules/Updater/Console/StagingPullCommand.php',
    'pull decision' => '/app/Modules/Updater/Domain/PullDecision.php',
    'download plan' => '/app/Modules/Updater/Domain/DownloadPlan.php',
    'space requirement' => '/app/Modules/Updater/Domain/SpaceRequirement.php',
    'migration state' => '/app/Modules/Updater/Domain/MigrationState.php',
    'pull state' => '/app/Modules/Updater/Services/PullState.php',
    'hosting readiness' => '/app/Modules/Updater/Services/HostingReadiness.php',
    'archive downloader' => '/app/Modules/Updater/Services/ArchiveDownloader.php',
    'manifest verifier' => '/app/Modules/Updater/Services/ManifestVerifier.php',
    'update orchestrator' => '/app/Modules/Updater/Services/UpdateOrchestrator.php',
    'update preflight' => '/app/Modules/Updater/Services/UpdatePreflight.php',
    'staging status controller' => '/app/Modules/Updater/Http/Controllers/Admin/StagingStatusController.php',
    'agent diagnostics' => '/app/Modules/Agent/Services/AgentDiagnostics.php',
    'update schedule test' => '/tests/Feature/Updater/UpdateScheduleMaintenanceTest.php',
    'updater routes' => '/app/Modules/Updater/routes/api.php',
    'updates config' => '/config/updates.php',
    'console schedule' => '/routes/console.php',
    'bootstrap' => '/bootstrap/app.php',
    'QA controller' => '/app/Modules/QA/Http/Controllers/Admin/QAController.php',
    'QA routes' => '/app/Modules/QA/routes/api.php',
    'synthetic cleaner' => '/app/Modules/QA/Services/SyntheticDataCleaner.php',
    'health controller' => '/app/Modules/System/Http/Controllers/HealthController.php',
    'installed release' => '/app/Modules/System/Services/InstalledRelease.php',
    'wait-for-build script' => '/scripts/deploy/wait-for-staging-build.php',
    'domain tests' => '/tests/Unit/PullDeployDomainTest.php',
    'pull publish workflow' => '/.github/workflows/staging-pull-publish.yml',
    'staging QA workflow' => '/.github/workflows/staging-qa.yml',
    'SSH deploy workflow' => '/.github/workflows/deploy-staging.yml',
    'CI workflow' => '/.github/workflows/ci.yml',
    'documentation' => '/docs/STAGING-PULL-DEPLOY.md',
];

$sources = [];
foreach ($paths as $label => $relative) {
    $sources[$label] = read($root . $relative);
    check($label . ' exists', $sources[$label] !== '', $root . $relative);
}

$pull = $sources['pull command'];
$decision = $sources['pull decision'];
$downloader = $sources['archive downloader'];
$verifier = $sources['manifest verifier'];
$orchestrator = $sources['update orchestrator'];
$readiness = $sources['hosting readiness'];
$preflight = $sources['update preflight'];
$status = $sources['staging status controller'];
$config = $sources['updates config'];
$schedule = $sources['console schedule'];
$bootstrap = $sources['bootstrap'];
$qaController = $sources['QA controller'];
$tests = $sources['domain tests'];
$waitScript = $sources['wait-for-build script'];
$publish = $sources['pull publish workflow'];
$qaWorkflow = $sources['staging QA workflow'];
$docs = $sources['documentation'];

// ── 1. Переиспользование, а не вторая система обновления ────────────────────
check(
    'pull only decides and queues through the existing orchestrator',
    str_contains($pull, 'UpdateOrchestrator $orchestrator')
        && str_contains($pull, '$orchestrator->start('),
);
foreach (['ZipArchive', 'Artisan::call', 'migrate', 'extractTo', 'File::delete', 'DB::statement'] as $forbidden) {
    check(
        'pull command does not reimplement updating: ' . $forbidden,
        ! str_contains(code($pull), $forbidden),
    );
}
check('pull command is registered', str_contains($bootstrap, 'StagingPullCommand::class'));
check('existing apply command is still registered', str_contains($bootstrap, 'UpdateApplyCommand::class'));
check('existing tick command is still registered', str_contains($bootstrap, 'UpdateTickCommand::class'));
check(
    'pull is scheduled every five minutes without overlap',
    preg_match('/nabilet:update:pull\'\)->everyFiveMinutes\(\)->withoutOverlapping/', $schedule) === 1,
);
check('update tick is still scheduled', str_contains($schedule, "nabilet:update:tick") && str_contains($schedule, 'everyMinute()'));

// ── 2. Подпись, целостность, канал, номер сборки ────────────────────────────
check('pull verifies the manifest signature', str_contains($pull, '$verifier->verifySignature($manifest)'));
check('pull verifies platform compatibility', str_contains($pull, '$verifier->verifyPlatform($manifest)'));
check('downloader verifies SHA-256 after writing', str_contains($downloader, "hash_file('sha256'") && str_contains($downloader, 'hash_equals('));
check('downloader verifies the size from the signed manifest', str_contains($downloader, 'UPDATE_SIZE_MISMATCH'));
check('downloader refuses non-HTTPS', str_contains($downloader, 'UPDATE_INSECURE_SOURCE'));
check('downloader validates the host allowlist', str_contains($downloader, 'assertHostAllowed') && str_contains($downloader, 'on_redirect'));
check(
    'download host allowlist covers GitHub release asset redirects',
    str_contains($config, 'objects.githubusercontent.com') && str_contains($config, 'release-assets.githubusercontent.com'),
);
check(
    'decision rejects a wrong channel and a wrong base version',
    str_contains($decision, 'CODE_CHANNEL_MISMATCH')
        && str_contains($decision, 'CODE_BASE_VERSION_MISMATCH'),
);
check(
    'decision rejects replay and rollback by build number',
    str_contains($decision, 'CODE_ALREADY_INSTALLED') && str_contains($decision, 'CODE_ROLLBACK_REFUSED'),
);
check(
    'installed build identity carries version, commit, channel and build number',
    str_contains($sources['installed release'], "'build_number'") && str_contains($sources['installed release'], "'channel'"),
);

// ── 3. Development-сборки запрещены на production ────────────────────────────
check(
    'manifest verifier refuses development builds on production',
    str_contains($verifier, 'isDevelopment()') && str_contains($verifier, "environment('production')"),
);
check('decision has a production refusal code', str_contains($decision, 'CODE_PRODUCTION_REFUSED'));
$prodPos = strpos(code($decision), 'CODE_PRODUCTION_REFUSED');
$feedPos = strpos(code($decision), 'CODE_FEED_UNAVAILABLE');
check(
    'production refusal precedes network-dependent branches',
    $prodPos !== false && $feedPos !== false && $prodPos < $feedPos,
);

// ── 4. Готовность хостинга ──────────────────────────────────────────────────
foreach ([
    'disk_free_space' => 'free space',
    'is_writable' => 'write permissions',
    'APP_KEY' => 'APP_KEY',
    'preflight(' => 'backup capability',
    'getPdo()' => 'database connectivity',
    'heartbeatFresh' => 'scheduler heartbeat',
] as $needle => $label) {
    check('readiness checks ' . $label, str_contains($readiness, $needle));
}
check('readiness checks that .env is present', str_contains($readiness, "base_path('.env')"));
check(
    'space rule has a single owner used by both gates',
    str_contains($readiness, 'SpaceRequirement::') && str_contains($preflight, 'SpaceRequirement::'),
);
check(
    'cron interval has an owner and is compared with the heartbeat age',
    str_contains($config, 'cron_interval_seconds')
        && str_contains($readiness, 'cron_interval_seconds')
        && str_contains($readiness, 'NABILET_UPDATE_HEARTBEAT_MAX_AGE'),
);
check(
    'readiness never mutates data',
    ! preg_match('/DB::(table|statement|delete|update|insert)|->delete\(|->update\(|->insert\(/', code($readiness)),
);

// ── 5. Сохранность защищённых данных ────────────────────────────────────────
foreach (['.env', 'storage', 'bootstrap/cache'] as $protected) {
    check('protected path is never overwritten: ' . $protected, str_contains($config, "'" . $protected . "'"));
}
check('pull only queues; files and DB are changed by the tick', str_contains($pull, 'nabilet:update:tick'));

// ── 6. Блокировки и восстановление ──────────────────────────────────────────
check('pull has its own non-reentrant lock', str_contains($pull, 'flock(') && str_contains($pull, 'LOCK_NB'));
check('pull lock is released in finally', str_contains($pull, 'finally') && str_contains($pull, 'releasePullLock'));
check('update tick holds the global lock', str_contains($orchestrator, 'withGlobalLock'));
check('interrupted updates are recovered', str_contains($orchestrator, 'recoverInterrupted'));
check('pause state survives file replacement', str_contains($sources['pull state'], 'pull-paused'));
check('decision skips a parallel run instead of failing', str_contains($decision, 'CODE_LOCK_BUSY'));

// ── 7. Откат и совместимость миграций ──────────────────────────────────────
check(
    'file rollback is gated by the migration state',
    str_contains($orchestrator, 'MigrationState::allowsFilesRollback'),
);
check(
    'uncertain migrations block verification',
    str_contains($orchestrator, 'MigrationState::blocksVerification'),
);
check(
    'migration state has an explicit uncertain state',
    str_contains($sources['migration state'], 'UNCERTAIN'),
);

// ── 8. Докачивание архива ───────────────────────────────────────────────────
check('interrupted download resumes from a .part file', str_contains($downloader, ".part") && str_contains($downloader, "'Range'"));
check('resume is only accepted on 206', str_contains($downloader, '!== 206'));
check('download plan decides resume/discard/reject', str_contains($sources['download plan'], 'ACTION_REJECT'));

// ── 9. Dry-run ──────────────────────────────────────────────────────────────
check('pull has a dry-run mode', str_contains($pull, '--dry-run') && str_contains($pull, '--check-only'));
check('decision reports readiness without applying in dry-run', str_contains($decision, 'CODE_DRY_RUN_READY'));
check(
    'queueing requires an explicit apply decision',
    str_contains($pull, 'PullDecision::ACTION_APPLY'),
);

// ── 10. Никакого удалённого выполнения ──────────────────────────────────────
$httpLayer = code($status) . "\n" . code($qaController);
foreach (['Artisan::call', 'shell_exec', 'proc_open', 'passthru', 'popen(', 'system(', 'exec(', 'Symfony\\Component\\Process'] as $forbidden) {
    check('HTTP layer never executes commands: ' . trim($forbidden, '('), ! str_contains($httpLayer, $forbidden));
}
$remoteExec = '';
foreach (glob($root . '/.github/workflows/*.yml') ?: [] as $workflowFile) {
    $remoteExec .= (string) file_get_contents($workflowFile);
}
$remoteExec .= $docs;
check(
    'no curl-pipe-shell anywhere in workflows or docs',
    ! preg_match('~curl[^\n|]*\|\s*(sudo\s+)?(ba)?sh~i', $remoteExec),
);
// Эндпоинт очистки обязан принимать только штамп и окно времени. Проверяем
// именно ВХОДЯЩИЕ ключи валидации, а не весь файл: поле `command` в ответе —
// это имя эквивалентной artisan-команды для отчёта, а не входной параметр.
$cleanupMethod = '';
if (preg_match('/public function syntheticCleanup\(.*?\n    \}/s', $qaController, $cm) === 1) {
    $cleanupMethod = code($cm[0]);
}
$validatedKeys = [];
if (preg_match('/\$request->validate\(\[(.*?)\n        \]\)/s', $cleanupMethod, $vm) === 1) {
    preg_match_all("/'([a-z_]+)'\s*=>\s*\[/", $vm[1], $km);
    $validatedKeys = $km[1] ?? [];
}
$forbiddenInputs = array_values(array_intersect($validatedKeys, ['command', 'cmd', 'args', 'argv', 'path', 'script']));
check(
    'QA cleanup endpoint takes no command name, arguments or paths',
    $cleanupMethod !== ''
        && $validatedKeys !== []
        && $forbiddenInputs === []
        && preg_match('/\$request->(input|get|query|post)\(\s*[\'"](command|cmd|args|argv|path|script)[\'"]/', $cleanupMethod) !== 1,
    'validated: ' . implode(', ', $validatedKeys),
);
check(
    'QA cleanup endpoint requires an explicit confirmation phrase',
    str_contains($qaController, 'CLEANUP') && str_contains($qaController, "environment('production')"),
);
check(
    'synthetic cleanup rules have a single owner',
    str_contains($qaController, 'SyntheticDataCleaner $cleaner')
        && str_contains($sources['synthetic cleaner'], 'NAME_PATTERN'),
);

// ── 11. Ограниченный диагностический API ────────────────────────────────────
check(
    'health exposes version, commit, channel and build number',
    str_contains($sources['health controller'], "'build_number'") && str_contains($sources['health controller'], "'channel'"),
);
check(
    'staging status routes are admin-only',
    preg_match("/prefix\('admin\/system\/update'\)/", $sources['updater routes']) === 1
        && str_contains($sources['updater routes'], 'EnsurePlatformAdmin'),
);
check(
    'staging status returns build, update, history, errors and health',
    str_contains($status, "'installed'")
        && str_contains($status, "'available'")
        && str_contains($status, "'history'")
        && str_contains($status, "'errors'")
        && str_contains($status, "'health'"),
);
check(
    'staging status does not expose absolute paths',
    str_contains($status, 'readiness') && ! str_contains(code($status), "'writable'"),
);
check(
    'staging refresh does not run a console command',
    str_contains($status, 'check(true)') && ! str_contains(code($status), 'Artisan::call'),
);
check('staging status supports pause and resume', str_contains($status, 'PullState') && str_contains($status, 'pause(') && str_contains($status, 'resume('));

// ── 12. Playwright запускается только после подтверждения сборки ────────────
check(
    'wait script compares version, commit, channel and build number',
    str_contains($waitScript, 'hash_equals')
        && str_contains($waitScript, 'build_number')
        && str_contains($waitScript, 'channel'),
);
check('wait script fails on timeout', str_contains($waitScript, 'exit(1)'));
check(
    'publish workflow waits for the installed build before QA',
    str_contains($publish, 'wait-for-staging-build.php')
        && str_contains($publish, 'staging-qa.yml'),
);
$waitPos = strpos($publish, 'wait-for-staging-build.php');
$qaPos = strpos($publish, 'uses: ./.github/workflows/staging-qa.yml');
check(
    'QA is invoked after the wait step in the same workflow',
    $waitPos !== false && $qaPos !== false && $waitPos < $qaPos,
);
check(
    'publish workflow builds a signed staging build',
    str_contains($publish, '--channel=staging') && str_contains($publish, '--build-number='),
);
check(
    'publish workflow verifies the signature before publishing',
    str_contains($publish, '--check-signature'),
);

// ── 12a. Публикация без checkout: gh должен знать репозиторий ───────────────
// Job `publish` скачивает артефакт и не делает checkout, поэтому без GH_REPO
// (или --repo) gh падает с «fatal: not a git repository».
$publishSection = (string) strstr($publish, 'name: Publish signed build to the staging channel');
$publishSection = $publishSection !== '' ? (string) strstr($publishSection, 'name: Publish channel summary', true) : '';
check(
    'publish job passes GH_REPO explicitly because it has no checkout',
    $publishSection !== ''
        && str_contains($publishSection, 'GH_REPO: ${{ github.repository }}'),
);
$ghCommands = preg_match_all('/\bgh\s+(release|repo|api)\b/', $publishSection);
check('publish job has gh commands to check', is_int($ghCommands) && $ghCommands > 0);
check(
    'publish job never treats any gh release view error as a missing release',
    ! str_contains($publishSection, 'if ! gh release view')
        && ! preg_match('/gh release view[^\n]*2>\s*\/dev\/null/', $publishSection)
        && str_contains($publishSection, 'release not found')
        && str_contains($publishSection, 'exit 1'),
);
$uploadStart = strpos($publishSection, "gh release upload \"\$TAG\"");
$uploadManifestPos = strpos($publishSection, 'gh release upload "$TAG" staging-artifact/manifest.json');
$uploadBeforeManifest = ($uploadStart !== false && $uploadManifestPos !== false && $uploadStart < $uploadManifestPos)
    ? substr($publishSection, $uploadStart, $uploadManifestPos - $uploadStart)
    : '';
check(
    'archive and checksum are uploaded before the new manifest',
    $uploadBeforeManifest !== ''
        && str_contains($uploadBeforeManifest, 'staging-artifact/*.zip')
        && str_contains($uploadBeforeManifest, 'staging-artifact/*.sha256'),
);
// Остальные workflow: любой job с gh release обязан иметь checkout либо GH_REPO.
foreach (glob($root . '/.github/workflows/*.yml') ?: [] as $workflowFile) {
    $workflow = (string) file_get_contents($workflowFile);
    if (! preg_match('/\bgh\s+release\b/', $workflow)) {
        continue;
    }
    $name = basename($workflowFile);
    check(
        'workflow with gh release can resolve the repository: ' . $name,
        str_contains($workflow, 'actions/checkout@') || str_contains($workflow, 'GH_REPO:'),
    );
}

// ── 13. QA-очистка без SSH ──────────────────────────────────────────────────
check(
    'staging QA can clean synthetic data without SSH',
    str_contains($qaWorkflow, 'cleanup_transport')
        && str_contains($qaWorkflow, '/api/v1/admin/qa/synthetic-cleanup'),
);
check(
    'cleanup over API still runs on failure',
    preg_match("/if: always\(\) && inputs\.cleanup_transport == 'api'/", $qaWorkflow) === 1,
);
check(
    'cleanup verification is shared by both transports',
    substr_count($qaWorkflow, 'verify-synthetic-cleanup.php') >= 2,
);
check('synthetic cleanup endpoint is routed', str_contains($sources['QA routes'], 'synthetic-cleanup'));

// ── 14. SSH-деплой остаётся альтернативой ───────────────────────────────────
check('SSH deploy workflow is retained', str_contains($sources['SSH deploy workflow'], 'apply-on-server.sh'));

// ── 15. Тесты на требуемые сценарии ─────────────────────────────────────────
foreach ([
    'testInterruptedDownloadIsResumedFromPartialSize' => 'interrupted download',
    'testInvalidSignatureIsRefused' => 'invalid signature',
    'testInsufficientSpaceBlocksUpdate' => 'insufficient space',
    'testParallelRunIsSkippedNotFailed' => 'parallel run',
    'testFailedMigrationStateIsUncertainAndBlocksVerification' => 'migration failure',
    'testUnavailableFeedIsRefusedNotSkipped' => 'GitHub unavailable',
    'testRepeatedApplicationOfTheSameBuildIsSkipped' => 'repeated build',
] as $method => $label) {
    check('domain test covers ' . $label, str_contains($tests, $method));
}
check('domain tests are dependency-free', str_contains($tests, 'Nabilet\Tests\Support\TestCase'));

// ── 16. Документация ────────────────────────────────────────────────────────
foreach ([
    'daragent.ru' => 'test site',
    '/home/c/ce99429/DarAgent' => 'application root',
    'vh412' => 'server',
    'crontab' => 'cron',
    '*/5 * * * *' => 'five-minute interval',
] as $needle => $label) {
    check('docs describe ' . $label, str_contains($docs, $needle));
}
check('docs keep SSH deploy as an alternative', str_contains($docs, 'SSH'));

// ── 17. Гейт подключён к CI ─────────────────────────────────────────────────
check('gate is wired into ci.yml', str_contains($sources['CI workflow'], 'php tools/verify-pull-deploy.php'));

// ── 18. Тик обновления обязан работать в режиме обслуживания ───────────────
// `applying` включает maintenance до замены файлов, а Laravel без флага
// пропускает события расписания в обслуживании. Без него обновление навсегда
// остаётся в `migrating`, а сайт — в HTTP 503 (инцидент сборки 51659821520).
$scheduleCode = code($schedule);
$tickEvent = '';
if (preg_match("/Schedule::command\\('nabilet:update:tick'\\)(.*?);/s", $scheduleCode, $tickMatch) === 1) {
    $tickEvent = $tickMatch[1];
}
check(
    'update tick runs even in maintenance mode',
    $tickEvent !== '' && str_contains($tickEvent, 'evenInMaintenanceMode()'),
);
check(
    'update tick keeps overlap protection',
    $tickEvent !== '' && str_contains($tickEvent, 'withoutOverlapping(5)'),
);
check(
    'pull command stays out of maintenance mode',
    preg_match("/Schedule::command\\('nabilet:update:pull'\\)[^;]*evenInMaintenanceMode/s", $scheduleCode) !== 1,
);
$orchestratorCode = code($orchestrator);
check(
    'verification checks public HTTP after maintenance is turned off',
    preg_match('/maintenanceOff\(\);\s*try\s*\{\s*\$http->verify\(\$target,\s*\$expectedCommit\);\s*\}/s', $orchestratorCode) === 1,
);
check(
    'verification performs a full check (not health-only) after maintenance off',
    preg_match('/maintenanceOff\(\);\s*try\s*\{\s*\$http->verify\(\$target,\s*\$expectedCommit,\s*false\)/s', $orchestratorCode) !== 1,
);
check(
    'interrupted verification is retried instead of being declared failed',
    preg_match("/whereIn\\('status', \\[UpdateStatus::APPLYING, UpdateStatus::MIGRATING\\]\\)/", $orchestratorCode) === 1,
);
check(
    'interrupted update rollback timer starts from the last real progress',
    str_contains($orchestrator, '$update->finished_at = $lastProgress;'),
);
check(
    'stuck update diagnostics exist in the orchestrator',
    str_contains($orchestrator, 'function diagnostics(')
        && str_contains($orchestrator, 'stuck_after_minutes')
        && str_contains($orchestrator, 'ROLLBACK_PENDING'),
);
check(
    'admin staging status exposes stuck update diagnostics',
    str_contains($status, '$this->orchestrator->diagnostics()'),
);
check(
    'agent diagnostics expose stuck update diagnostics',
    str_contains($sources['agent diagnostics'], "'diagnostics' => \$diagnostics")
        && str_contains($sources['agent diagnostics'], 'UpdateOrchestrator::class'),
);
check(
    'maintenance page reports stuck update state',
    str_contains(read($root . '/public_html/maintenance.php'), "'stuck' => \$stuck")
        && str_contains(read($root . '/public_html/maintenance.php'), "'state_age_seconds' => \$stateAge"),
);
check(
    'integration test drives a full update through schedule:run',
    $sources['update schedule test'] !== ''
        && str_contains($sources['update schedule test'], "artisan('schedule:run')")
        && str_contains($sources['update schedule test'], 'MaintenanceMode')
        && str_contains($sources['update schedule test'], 'nabilet:update:tick'),
);
check(
    'integration test covers interruption at each update stage',
    str_contains($sources['update schedule test'], "'preparing'")
        && str_contains($sources['update schedule test'], "'ready'")
        && str_contains($sources['update schedule test'], "'applying'")
        && str_contains($sources['update schedule test'], "'migrating'")
        && str_contains($sources['update schedule test'], "'verifying'")
        && str_contains($sources['update schedule test'], "'rolling_back'"),
);
check(
    'docs explain that the update tick runs in maintenance mode',
    str_contains($docs, 'evenInMaintenanceMode')
        && str_contains($docs, 'stuck'),
);

echo "\n", str_repeat('-', 70), "\n";
printf("Passed: %d, failed: %d\n", $passed, $failed);
if ($failed > 0) {
    echo "FAILED:\n";
    foreach ($failures as $failure) {
        echo "  - {$failure}\n";
    }
    exit(1);
}
echo "OK — HTTPS Pull Deploy invariants hold.\n";
exit(0);
