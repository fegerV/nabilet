<?php

declare(strict_types=1);

/**
 * Безопасность хранения QA-отчётов, скриншотов и трассировок (без vendor/).
 *
 * Usage: php tools/verify-qa-artifacts.php
 *
 * Проверяет, что артефакты staging-QA не утекают в публичный доступ и не
 * содержат секретов/персональных данных:
 *   1. артефакты публикуются только через GitHub Actions artifacts с
 *      ограниченным retention-days (не PUBLIC Pages, не коммит в репозиторий);
 *   2. в путях загрузки нет `.env`, приватных ключей, `storage/app/updates`;
 *   3. ссылки на screenshot/trace ведут на артефакты запуска, а не на внешний
 *      публичный хостинг;
 *   4. репортёр/мёрджер/создатель Issues не печатают токен и не кладут
 *      секреты в поля отчёта;
 *   5. interpolate секретов в `run:` запрещён (только через `env:`);
 *   6. разрешения workflow минимальны (contents: read, issues: write).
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
    } else {
        $failed++;
        $failures[] = $label . ($detail !== '' ? ' — ' . $detail : '');
        echo "  FAIL {$label}" . ($detail !== '' ? ' — ' . $detail : '') . "\n";
    }
}

echo "\nNABILET — QA artifacts storage security\n";
echo str_repeat('-', 70), "\n\n";

$qaWorkflow = (string) @file_get_contents($root . '/.github/workflows/staging-qa.yml');
$continuous = (string) @file_get_contents($root . '/.github/workflows/staging-continuous.yml');
$reporter = (string) @file_get_contents($root . '/tests/e2e/staging/qa-reporter.ts');
$merger = (string) @file_get_contents($root . '/scripts/qa/merge-qa-report.php');
$issues = (string) @file_get_contents($root . '/scripts/qa/create-github-issues.mjs');
$verifier = (string) @file_get_contents($root . '/scripts/qa/verify-synthetic-cleanup.php');
$playwrightConfig = (string) @file_get_contents($root . '/playwright.staging.config.ts');

// 1. Artifacts only, bounded retention.
check('QA workflow uploads via actions/upload-artifact@v4', str_contains($qaWorkflow, 'actions/upload-artifact@v4'));
preg_match_all('/retention-days:\s*(\d+)/', $qaWorkflow, $m);
$retentions = array_map('intval', $m[1] ?? []);
check('QA artifact retention is declared', count($retentions) >= 3, 'found ' . count($retentions));
check('QA artifact retention is bounded (<= 30 days)', $retentions !== [] && max($retentions) <= 30, 'max=' . ($retentions ? max($retentions) : 'none'));
check('QA artifacts are not published to Pages', ! str_contains($qaWorkflow, 'pages') && ! str_contains($continuous, 'deploy-pages'));
check('QA artifacts are not force-added to git', ! preg_match('~\bgit\s+add\b~', $qaWorkflow));

// 2. No sensitive files in artifact upload paths.
$uploadBlocks = preg_split('~-\s*uses:\s*actions/upload-artifact@v4~', $qaWorkflow);
array_shift($uploadBlocks);
$pathsText = '';
foreach ($uploadBlocks as $block) {
    if (preg_match('~path:\s*\|([\s\S]*?)(?:\n\s*[a-z-]+:|\z)~', $block, $pm)) {
        $pathsText .= "\n" . $pm[1];
    }
}
foreach (['.env', '.pem', 'id_rsa', 'storage/app/updates', 'update-private-key', 'known_hosts', 'deploy_key'] as $forbidden) {
    check('upload paths exclude ' . $forbidden, ! str_contains($pathsText, $forbidden));
}

// 3. Screenshot/trace links point to run artifacts, not public hosts.
check('reporter links screenshots/traces to run artifacts', str_contains($reporter, '#artifacts'));
check('issue creator links evidence to run artifacts', str_contains($issues, '#artifacts'));
check('Playwright config sets trace/screenshot on failure only', str_contains($playwrightConfig, 'trace')
    && (str_contains($playwrightConfig, 'retain-on-failure') || str_contains($playwrightConfig, 'only-on-failure')));

// 4. No secrets/PII in report fields.
check('reporter does not read tokens or env secrets into report', ! preg_match('~(STAGING_API_TOKEN|QA_ADMIN_PASSWORD|Authorization|Bearer)~', $reporter));
check('merger does not read tokens or env secrets', ! preg_match('~(STAGING_API_TOKEN|QA_ADMIN_PASSWORD|Authorization|Bearer)~', $merger));
check('verifier does not read tokens or env secrets', ! preg_match('~(STAGING_API_TOKEN|QA_ADMIN_PASSWORD|Authorization|Bearer)~', $verifier));
check('issue creator requires explicit token from env', str_contains($issues, 'process.env.GH_TOKEN') && ! str_contains($issues, 'console.log(token)'));
check('issue creator truncates error/actual log', str_contains($issues, 'slice(0, 3000)') && str_contains($issues, 'slice(0, 2000)'));
check('frontend error sanitizer is wired into staging functional QA', str_contains((string) @file_get_contents($root . '/tests/e2e/staging/functional.spec.ts'), 'frontend error capture sanitizes secrets'));

// 5. Secrets are never interpolated into run: blocks (only via env:).
// Line-based scan: once inside a `run: |` block, only shell lines more indented
// than the `run:` key belong to it; stop at the next key/step/job at <= indent.
foreach (['staging-qa.yml' => $qaWorkflow, 'staging-continuous.yml' => $continuous] as $name => $text) {
    $interpolated = false;
    $lines = explode("\n", $text);
    $inRun = false;
    $runIndent = 0;
    foreach ($lines as $line) {
        if (! $inRun) {
            if (preg_match('~^(\s+)run:\s*\|~', $line, $rm)) {
                $inRun = true;
                $runIndent = strlen($rm[1]);
            }
            continue;
        }
        if (trim($line) !== '') {
            $indent = strlen($line) - strlen(ltrim($line, ' '));
            if ($indent <= $runIndent) {
                $inRun = false;
                if (preg_match('~^(\s+)run:\s*\|~', $line, $rm)) {
                    $inRun = true;
                    $runIndent = strlen($rm[1]);
                }
                continue;
            }
            if (preg_match('~\$\{\{\s*secrets\.~', $line)) {
                $interpolated = true;
            }
        }
    }
    check($name . ' never interpolates secrets into run:', ! $interpolated);
}

// 6. Least privilege permissions.
check('QA workflow declares contents: read', str_contains($qaWorkflow, 'contents: read'));
check('QA workflow declares issues: write only for issue creation', str_contains($qaWorkflow, 'issues: write') && ! str_contains($qaWorkflow, 'actions: write'));
check('continuous workflow declares contents: read', str_contains($continuous, 'contents: read'));

echo "\n", str_repeat('-', 70), "\n";
printf("Passed: %d, failed: %d\n", $passed, $failed);
if ($failed > 0) {
    echo "FAILED:\n";
    foreach ($failures as $failure) {
        echo "  - {$failure}\n";
    }
    exit(1);
}
echo "OK — QA artifacts storage is safe.\n";
exit(0);
