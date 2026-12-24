<?php

declare(strict_types=1);

/**
 * Staging QA invariants (dependency-free).
 *
 * Usage:
 *     php tools/verify-staging-qa.php
 *
 * Запускается в CI-job `verify`. Проверяет, что testing уже установленного
 * staging не может незаметно превратиться в обновление/переустановку или
 * затронуть production:
 *   1. только ручной запуск и сериализация;
 *   2. один неизменяемый commit SHA на весь pipeline;
 *   3. только STAGING_* секреты, передача через env:, без production;
 *   4. никаких миграций/переустановки/обновления/удаления БД staging;
 *   5. машиночитаемый отчёт, screenshot/trace, дедупликация Issues,
 *      отдельные тесты подкаталога и обновления с сохранением данных.
 */

$root = str_replace('\\', '/', dirname(__DIR__));
$workflowPath = $root . '/.github/workflows/staging-qa.yml';
$ciPath = $root . '/.github/workflows/ci.yml';
$smokePath = $root . '/scripts/qa/staging-qa-smoke.php';
$mergePath = $root . '/scripts/qa/merge-qa-report.php';
$issuesPath = $root . '/scripts/qa/create-github-issues.mjs';
$reporterPath = $root . '/tests/e2e/staging/qa-reporter.ts';
$stagingConfigPath = $root . '/playwright.staging.config.ts';

$passed = 0;
$failed = 0;
$failures = [];

function check(string $label, bool $ok, string $detail = ''): void
{
    global $passed, $failed, $failures;
    if ($ok) {
        $passed++;
        echo "  OK   {$label}\n";
    } else {
        $failed++;
        $failures[] = $label . ($detail !== '' ? ' — ' . $detail : '');
        echo "  FAIL {$label}" . ($detail !== '' ? ' — ' . $detail : '') . "\n";
    }
}

echo "\nNABILET — staging QA invariants\n";
echo str_repeat('-', 70), "\n\n";

$files = [
    'workflow' => $workflowPath,
    'CI workflow' => $ciPath,
    'API smoke script' => $smokePath,
    'report merger' => $mergePath,
    'issue creator' => $issuesPath,
    'QA reporter' => $reporterPath,
    'staging Playwright config' => $stagingConfigPath,
];
foreach ($files as $label => $path) {
    check($label . ' exists', is_file($path), $path);
}
if (! is_file($workflowPath)) {
    echo "\nFAILED: missing staging-qa workflow.\n";
    exit(1);
}

$workflow = (string) file_get_contents($workflowPath);
$ci = (string) @file_get_contents($ciPath);
$smoke = (string) @file_get_contents($smokePath);
$merge = (string) @file_get_contents($mergePath);
$issues = (string) @file_get_contents($issuesPath);
$reporter = (string) @file_get_contents($reporterPath);
$stagingConfig = (string) @file_get_contents($stagingConfigPath);

// ── Triggers and serialization ──────────────────────────────────────────────
$onBlock = '';
if (preg_match('/^on:\s*\n((?:[ \t]+.*\n)+)/m', $workflow, $m) === 1) {
    $onBlock = $m[1];
}
check('manual trigger only (workflow_dispatch)', str_contains($onBlock, 'workflow_dispatch'));
foreach (['push:', 'pull_request:', 'schedule:', 'release:'] as $trigger) {
    check('no automatic trigger: ' . rtrim($trigger, ':'), ! preg_match('/^\s+' . preg_quote($trigger, '/') . '/m', $onBlock));
}
check('QA runs are serialized (concurrency)', preg_match('/^concurrency:/m', $workflow) === 1);

// ── One immutable commit SHA ────────────────────────────────────────────────
check('commit SHA resolved once in a dedicated job', str_contains($workflow, 'Resolve immutable commit SHA')
    && preg_match('/id:\s*resolve\b/', $workflow) === 1
    && str_contains($workflow, 'git rev-parse HEAD'));
check('resolve publishes sha output', str_contains($workflow, 'sha: ${{ steps.resolve.outputs.sha }}'));
check('mutable ref is checked out only in resolve', substr_count($workflow, 'ref: ${{ inputs.ref }}') === 1);
check('immutable SHA is used for QA code checkout', substr_count($workflow, 'ref: ${{ needs.resolve.outputs.sha }}') >= 1);
check('QA_COMMIT_SHA is pinned to the resolved SHA', str_contains($workflow, 'QA_COMMIT_SHA: ${{ needs.resolve.outputs.sha }}'));

// ── Secrets hygiene ─────────────────────────────────────────────────────────
preg_match_all('/secrets\.([A-Z0-9_]+)/', $workflow, $secretMatches);
$secrets = array_values(array_unique($secretMatches[1] ?? []));
$badSecrets = array_values(array_filter($secrets, static fn (string $s): bool => ! str_starts_with($s, 'STAGING_')));
check('only STAGING_* secrets are referenced', $secrets !== [] && $badSecrets === [], implode(', ', $badSecrets));
check('no production secret names', preg_match('/\bPRODUCTION_[A-Z0-9_]+/', $workflow) !== 1);
$badInterpolation = [];
foreach (explode("\n", $workflow) as $no => $line) {
    if (str_contains($line, 'secrets.') && ! preg_match('/^\s+[A-Z0-9_]+:\s*\$\{\{\s*secrets\.[A-Z0-9_]+\s*\}\}\s*$/', $line)) {
        $badInterpolation[] = ($no + 1) . ': ' . trim($line);
    }
}
check('secrets passed through env:, never interpolated into run:', $badInterpolation === [], implode('; ', $badInterpolation));
// Только job, работающий с постоянным staging, использует Environment staging:
// одноразовые стенды подкаталога и обновления не должны получать его секреты.
check('staging job uses GitHub Environment staging', substr_count($workflow, 'environment: staging') >= 1);

// ── Modes ───────────────────────────────────────────────────────────────────
foreach (['smoke', 'functional', 'regression', 'oauth', 'visual', 'install-subdir', 'upgrade'] as $mode) {
    check('mode available: ' . $mode, str_contains($workflow, $mode));
}

// ── No update / reinstall / destructive DB operations on staging ────────────
$combined = $workflow . "\n" . $smoke . "\n" . $reporter;
foreach (['nabilet:update:apply', 'nabilet:update:tick', 'apply-on-server.sh', 'migrate:fresh', 'db:wipe', 'DROP DATABASE', 'rm -rf'] as $forbidden) {
    check('staging testing never runs: ' . $forbidden, ! str_contains($combined, $forbidden));
}
check('no production URLs or secrets in workflow', ! preg_match('/PRODUCTION_|production\./i', $workflow));

// ── Machine-readable QA report ──────────────────────────────────────────────
check('workflow publishes QA report artifact', str_contains($workflow, 'qa-report.json')
    && str_contains($workflow, 'actions/upload-artifact@v4')
    && str_contains($workflow, 'GITHUB_STEP_SUMMARY'));
check('API smoke produces the QA report format', str_contains($smoke, 'nabilet-qa-report-v1')
    && str_contains($smoke, '/api/v1/health')
    && str_contains($smoke, '/api/v1/storefront')
    && str_contains($smoke, '/install'));
check('API smoke never prints the bearer token', ! str_contains($smoke, 'echo $token') && ! str_contains($smoke, 'Bearer \' . $token . \'"'));
check('report merger accepts both own and Playwright JSON', str_contains($merge, 'nabilet-qa-report-v1') && str_contains($merge, "['suites']"));
foreach (['id', 'commit', 'url', 'expected', 'actual', 'screenshots', 'traces'] as $field) {
    check('QA reporter includes field: ' . $field, str_contains($reporter, $field));
}
check('staging Playwright config uses QA reporter', str_contains($stagingConfig, 'qa-reporter.ts'));

// ── Issue deduplication ─────────────────────────────────────────────────────
check('issue creator uses fingerprint dedupe', str_contains($issues, 'nabilet-qa-fingerprint')
    && str_contains($issues, 'createHash')
    && str_contains($issues, 'skipped_existing'));
check('issue creator requires explicit token and is dry-run capable', str_contains($issues, 'GH_TOKEN')
    && str_contains($issues, '--dry-run'));
check('workflow wires optional issue creation', str_contains($workflow, 'create-github-issues.mjs')
    && str_contains($workflow, 'create_issues'));

// ── Separate subdir install and upgrade-preservation tests ──────────────────
check('separate subdirectory install job', str_contains($workflow, 'install-subdir:')
    && str_contains($workflow, 'scripts/qa/subdir-stand.sh')
    && str_contains($workflow, 'install-subdir.spec.ts'));
check('separate previous-version upgrade job', str_contains($workflow, 'upgrade:')
    && str_contains($workflow, 'scripts/e2e/stand.sh')
    && str_contains($workflow, 'upgrade-recovery.spec.ts'));
check('gate is wired into ci.yml', str_contains($ci, 'php tools/verify-staging-qa.php'));

// ── Continuous staging, single-test rerun, synthetic cleanup, AI analysis ──
$continuous = (string) @file_get_contents($root . '/.github/workflows/staging-continuous.yml');
$helpers = (string) @file_get_contents($root . '/tests/e2e/staging/helpers.ts');
$cleanupCommand = (string) @file_get_contents($root . '/app/Modules/QA/Console/CleanupSyntheticCommand.php');
$bootstrap = (string) @file_get_contents($root . '/bootstrap/app.php');
$verifyCleanup = (string) @file_get_contents($root . '/scripts/qa/verify-synthetic-cleanup.php');
$aiDocs = (string) @file_get_contents($root . '/docs/QA-AI-ANALYSIS.md');

check('workflow_call trigger for continuous QA', str_contains($workflow, 'workflow_call:'));
check('single failed test rerun via rerun_test / --grep', str_contains($workflow, 'rerun_test')
    && str_contains($workflow, '--grep "$QA_RERUN_TEST"'));
check('QA test titles embed IDs for exact rerun', str_contains((string) @file_get_contents($root . '/tests/e2e/staging/functional.spec.ts'), '[staging-functional.storefront]'));
check('synthetic orgs are logged immediately for abnormal termination', str_contains($helpers, 'recordSyntheticOrganization') && str_contains($helpers, 'appendFileSync'));
check('synthetic cleanup command forbids production', str_contains($cleanupCommand, "environment('production')"));
check('synthetic cleanup matches strict QA Staging prefix', str_contains($cleanupCommand, 'QA Staging'));
check('synthetic cleanup command is registered', str_contains($bootstrap, 'CleanupSyntheticCommand::class'));
check('cleanup verification covers every created stamp', str_contains($verifyCleanup, 'created_stamps') && str_contains($verifyCleanup, 'leftovers'));
check('QA workflow verifies cleanup with if: always()', str_contains($workflow, 'if: always()') && str_contains($workflow, 'verify-synthetic-cleanup.php'));
check('issue creator adds logs, artifacts and rerun hint', str_contains($issues, '#artifacts') && str_contains($issues, 'Повтор одного теста'));
check('continuous workflow exists and calls staging-qa', str_contains($continuous, 'uses: ./.github/workflows/staging-qa.yml')
    && str_contains($continuous, 'secrets: inherit'));
check('QA artifact security gate exists and is wired', str_contains($ci, 'php tools/verify-qa-artifacts.php')
    && is_file($root . '/tools/verify-qa-artifacts.php'));
check('docs explain ChatGPT/Codex QA analysis via GitHub', str_contains($aiDocs, 'GitHub MCP')
    && str_contains($aiDocs, 'Codex CLI') && str_contains($aiDocs, 'nabilet-qa-report-v1'));

echo "\n", str_repeat('-', 70), "\n";
printf("Passed: %d, failed: %d\n", $passed, $failed);
if ($failed > 0) {
    echo "FAILED:\n";
    foreach ($failures as $failure) {
        echo "  - {$failure}\n";
    }
    exit(1);
}
echo "OK — staging QA invariants hold.\n";
exit(0);
