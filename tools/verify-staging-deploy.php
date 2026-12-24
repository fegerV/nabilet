<?php

declare(strict_types=1);

/**
 * Staging deployment invariants (dependency-free).
 *
 * Usage:
 *     php tools/verify-staging-deploy.php
 *
 * The workflow is the only place where a commit is pushed to a live staging
 * server, so the rules that keep it safe are checked here rather than trusted
 * to review:
 *   1. It is manual only (workflow_dispatch) and serialized (concurrency).
 *   2. It only reads STAGING_* secrets (plus the release signing key); no
 *      production secret or URL can be referenced.
 *   3. Secrets are passed through env:, never interpolated into a run: script.
 *   4. The remote script verifies SHA-256, takes a backup and goes through the
 *      existing updater state machine; destructive operations are forbidden.
 *   5. Health check, API smoke, browser smoke and a published report exist.
 */

$root = str_replace('\\', '/', dirname(__DIR__));
$workflowPath = $root . '/.github/workflows/deploy-staging.yml';
$remoteScriptPath = $root . '/scripts/deploy/apply-on-server.sh';
$smokePath = $root . '/scripts/deploy/staging-smoke.php';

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

echo "\nNABILET — staging deploy invariants\n";
echo str_repeat('-', 70), "\n\n";

check('workflow exists', is_file($workflowPath), $workflowPath);
check('remote apply script exists', is_file($remoteScriptPath), $remoteScriptPath);
check('API smoke script exists', is_file($smokePath), $smokePath);

if (! is_file($workflowPath) || ! is_file($remoteScriptPath) || ! is_file($smokePath)) {
    echo "\nFAILED: missing deployment files.\n";
    exit(1);
}

$workflow = (string) file_get_contents($workflowPath);
$remote = (string) file_get_contents($remoteScriptPath);
$smoke = (string) file_get_contents($smokePath);
$ciWorkflow = (string) @file_get_contents($root . '/.github/workflows/ci.yml');
$hostingE2e = (string) @file_get_contents($root . '/.github/workflows/hosting-e2e.yml');

// ── Triggers and serialization ──────────────────────────────────────────────
$onBlock = '';
if (preg_match('/^on:\s*\n((?:[ \t]+.*\n)+)/m', $workflow, $m) === 1) {
    $onBlock = $m[1];
}
check('manual trigger only (workflow_dispatch)', str_contains($onBlock, 'workflow_dispatch'));
foreach (['push:', 'pull_request:', 'schedule:', 'release:'] as $trigger) {
    check('no automatic trigger: ' . rtrim($trigger, ':'), ! preg_match('/^\s+' . preg_quote($trigger, '/') . '/m', $onBlock));
}
check('deployments are serialized (concurrency)', preg_match('/^concurrency:/m', $workflow) === 1);

// ── Secrets hygiene ─────────────────────────────────────────────────────────
preg_match_all('/secrets\.([A-Z0-9_]+)/', $workflow, $secretMatches);
$secrets = array_values(array_unique($secretMatches[1] ?? []));
sort($secrets);
check('at least one staging secret is referenced', $secrets !== []);
$badSecrets = [];
foreach ($secrets as $secret) {
    $allowed = str_starts_with($secret, 'STAGING_') || $secret === 'NABILET_UPDATE_PRIVATE_KEY_PEM';
    if (! $allowed) {
        $badSecrets[] = $secret;
    }
}
check(
    'only STAGING_* secrets and the release signing key are referenced',
    $badSecrets === [],
    $badSecrets === [] ? '' : implode(', ', $badSecrets)
);
check('no production secret names', preg_match('/\bPRODUCTION_[A-Z0-9_]+/', $workflow) !== 1);

$badInterpolation = [];
foreach (explode("\n", $workflow) as $no => $line) {
    if (str_contains($line, 'secrets.') && ! preg_match('/^\s+[A-Z0-9_]+:\s*\$\{\{\s*secrets\.[A-Z0-9_]+\s*\}\}\s*$/', $line)) {
        $badInterpolation[] = ($no + 1) . ': ' . trim($line);
    }
}
check(
    'secrets are passed through env:, never interpolated into run:',
    $badInterpolation === [],
    implode('; ', $badInterpolation)
);

// ── One immutable commit SHA for the whole pipeline ─────────────────────────
// A mutable ref (branch) resolved in several jobs can move between gates,
// package and deploy: gates would prove commit A while B is shipped. The ref is
// resolved once in `resolve`, and every later job checks out that exact SHA.
check('commit SHA is resolved once in a dedicated job', str_contains($workflow, 'Resolve immutable commit SHA')
    && preg_match('/id:\s*resolve\b/', $workflow) === 1
    && str_contains($workflow, 'git rev-parse HEAD'));
check('resolve job publishes the sha output', str_contains($workflow, 'outputs:') && str_contains($workflow, 'sha: ${{ steps.resolve.outputs.sha }}'));
check('CI gates receive the resolved SHA', str_contains($workflow, 'uses: ./.github/workflows/ci.yml')
    && preg_match('/with:\s*\n\s+sha:\s*\$\{\{\s*needs\.resolve\.outputs\.sha\s*\}\}/', $workflow) === 1);
$resolvedCheckouts = substr_count($workflow, 'ref: ${{ needs.resolve.outputs.sha }}');
check('package and deploy check out the resolved SHA (not a mutable ref)', $resolvedCheckouts >= 2, 'found ' . $resolvedCheckouts);
check('mutable ref is never checked out outside resolve', substr_count($workflow, 'ref: ${{ inputs.ref }}') === 1);
check('checkout SHA is asserted in package and deploy', substr_count($workflow, 'не совпадает с разрешённым SHA') >= 2);
check('package is gated on resolve and gates', preg_match('/package:\s*\n(?:.*\n)*?\s+needs:\s*\[resolve,\s*gates\]/', $workflow) === 1);
check('deploy is gated on resolve and package', preg_match('/deploy:\s*\n(?:.*\n)*?\s+needs:\s*\[resolve,\s*package\]/', $workflow) === 1);
check('ci.yml accepts an explicit sha input for reusable calls', str_contains($ciWorkflow, 'sha:') && str_contains($ciWorkflow, "inputs.sha || github.sha"));
check('hosting-e2e accepts an explicit sha input', str_contains($hostingE2e, 'sha:') && str_contains($hostingE2e, 'inputs.sha ||'));
check('ci.yml passes the sha to hosting-e2e', str_contains($ciWorkflow, 'sha: ${{ inputs.sha }}'));

// ── Signed update-safe archive is mandatory ─────────────────────────────────
check('signing key is mandatory (no unsigned fallback)', str_contains($workflow, 'Require release signing key')
    && str_contains($workflow, 'не принимает неподписанные обновления')
    && ! str_contains($workflow, 'signed=false')
    && ! str_contains($workflow, 'без подписи'));
check('signed manifest is verified before upload', str_contains($workflow, '--check-signature')
    && str_contains($workflow, 'manifest signature present'));
check('workflow always passes the manifest to the server', str_contains($workflow, "'\$REMOTE_DIR/manifest.json'"));
check('workflow never applies an archive by sha256 alone', ! str_contains($workflow, '--sha256'));
check('remote script requires the manifest argument', str_contains($remote, 'if [ "$#" -lt 4 ]') && str_contains($remote, 'MANIFEST="$4"'));
check('remote script rejects unsigned manifests', str_contains($remote, 'manifest is not signed'));
check('remote script applies only with --require-signature', str_contains($remote, '--require-signature'));
check('remote script never falls back to sha256-only apply', ! str_contains($remote, '--sha256'));

// ── Required pipeline steps ─────────────────────────────────────────────────
foreach ([
    'CI gates are reused for the same commit' => 'uses: ./.github/workflows/ci.yml',
    'lock-file install' => 'npm ci',
    'frontend typecheck' => 'npm run typecheck',
    'frontend tests' => 'npm run test',
    'frontend build' => 'npm run build',
    'update-safe archive build' => '--update-safe',
    'artifact verification' => 'tools/verify-release-artifact.php',
    'artifact delivery' => 'scp ',
    'pre-deploy backup' => 'backup:run --local --mode=full',
    'safe update entry point' => 'nabilet:update:apply',
    'separate-process ticks' => 'nabilet:update:tick',
    'health/API smoke' => 'scripts/deploy/staging-smoke.php',
    'browser smoke' => 'npx playwright test',
    'report publication' => 'GITHUB_STEP_SUMMARY',
    'report artifact upload' => 'upload-artifact',
] as $label => $needle) {
    check($label, str_contains($workflow . "\n" . $remote, $needle), $needle);
}

// ── Destructive operations are forbidden ────────────────────────────────────
$combined = $workflow . "\n" . $remote . "\n" . $smoke;
foreach (['migrate:fresh', 'DROP DATABASE', 'rm -rf', 'db:wipe', 'set -x'] as $forbidden) {
    check('forbidden operation absent: ' . $forbidden, ! str_contains($combined, $forbidden));
}

// ── Remote script safety ────────────────────────────────────────────────────
check('remote script verifies sha256 before queueing', str_contains($remote, 'sha256sum') && str_contains($remote, 'EXPECTED_SHA'));
check('remote script fails closed on checksum mismatch', str_contains($remote, 'sha256 mismatch'));
check('remote script runs under strict mode', str_contains($remote, 'set -euo pipefail'));
check('remote script requires artisan and public_html', str_contains($remote, 'artisan') && str_contains($remote, 'public_html/index.php'));

// ── Smoke script scope ──────────────────────────────────────────────────────
check('API smoke checks health version', str_contains($smoke, '/api/v1/health') && str_contains($smoke, 'health.version'));
check('API smoke checks health commit', str_contains($smoke, 'health.commit'));
check('API smoke checks QA report', str_contains($smoke, '/api/v1/admin/qa/report'));
check('API smoke never prints the bearer token', ! str_contains($smoke, 'echo $token') && ! str_contains($smoke, 'Bearer \' . $token . \'"'));

echo "\n", str_repeat('-', 70), "\n";
printf("Passed: %d, failed: %d\n", $passed, $failed);
if ($failed > 0) {
    echo "FAILED:\n";
    foreach ($failures as $failure) {
        echo "  - {$failure}\n";
    }
    exit(1);
}
echo "OK — staging deploy invariants hold.\n";
exit(0);
