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
