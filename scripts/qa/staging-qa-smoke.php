<?php

declare(strict_types=1);

/**
 * Быстрые безопасные проверки уже установленного staging (режим smoke).
 *
 *   php scripts/qa/staging-qa-smoke.php <base_url> [report.json] [expected_commit]
 *
 * Только чтение: не меняет БД, не запускает обновления, не печатает токены.
 * Формирует машиночитаемый отчёт в формате `nabilet-qa-report-v1`, который
 * объединяется с Playwright-отчётом через `scripts/qa/merge-qa-report.php`.
 */

$base = rtrim((string) ($argv[1] ?? ''), '/');
$reportPath = (string) ($argv[2] ?? '');
$expectedCommit = strtolower((string) ($argv[3] ?? ''));

if ($base === '' || ! preg_match('#^https?://#', $base)) {
    fwrite(STDERR, "usage: staging-qa-smoke.php <base_url> [report.json] [expected_commit]\n");
    exit(2);
}

/** @return array{status:int, headers:array<string,string>, body:string, json:array<string,mixed>|null} */
function qa_http(string $url): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HTTPHEADER => ['Accept: application/json, text/html', 'User-Agent: nabilet-staging-qa/1'],
    ]);
    $raw = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $headSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $headers = [];
    foreach (explode("\r\n", substr($raw, 0, $headSize)) as $line) {
        $pos = strpos($line, ':');
        if ($pos !== false) {
            $headers[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
        }
    }
    $body = substr($raw, $headSize);
    $json = json_decode($body, true);

    return ['status' => $status, 'headers' => $headers, 'body' => $body, 'json' => is_array($json) ? $json : null];
}

$tests = [];
$check = static function (string $id, string $url, string $expected, bool $ok, string $actual) use (&$tests): void {
    $tests[] = [
        'id' => $id,
        'title' => $id,
        'file' => 'scripts/qa/staging-qa-smoke.php',
        'commit' => (string) (getenv('QA_COMMIT_SHA') ?: ''),
        'mode' => (string) (getenv('QA_MODE') ?: 'smoke'),
        'url' => $url,
        'expected' => $expected,
        'actual' => $ok ? $expected : $actual,
        'status' => $ok ? 'passed' : 'failed',
        'duration_ms' => 0,
        'error' => $ok ? '' : $actual,
        'screenshots' => [],
        'traces' => [],
        'run_url' => (string) (getenv('GITHUB_SERVER_URL') ?: '') . '/'
            . (string) (getenv('GITHUB_REPOSITORY') ?: '') . '/actions/runs/'
            . (string) (getenv('GITHUB_RUN_ID') ?: ''),
    ];
    printf("  [%s] %s — %s\n", $ok ? 'OK  ' : 'FAIL', $id, $actual);
};

$health = qa_http($base . '/api/v1/health');
$check('staging-smoke.health', $base . '/api/v1/health', 'GET /api/v1/health -> 200 status=ok',
    $health['status'] === 200 && ($health['json']['status'] ?? '') === 'ok',
    'status=' . $health['status'] . ' body=' . substr($health['body'], 0, 200));
$version = (string) ($health['json']['version'] ?? '');
$commit = strtolower((string) ($health['json']['commit'] ?? ''));
$check('staging-smoke.health-version', $base . '/api/v1/health', 'health.version имеет вид X.Y.Z',
    preg_match('/^\d+\.\d+\.\d+/', $version) === 1, 'version=' . ($version ?: 'missing'));
$check('staging-smoke.health-commit', $base . '/api/v1/health', 'health.commit — 7..40 hex',
    preg_match('/^[a-f0-9]{7,40}$/', $commit) === 1, 'commit=' . ($commit ?: 'missing'));
if ($expectedCommit !== '') {
    $check('staging-smoke.health-commit-expected', $base . '/api/v1/health',
        'health.commit совпадает с ожидаемым SHA', $commit === $expectedCommit,
        substr($commit, 0, 12) . ' vs ' . substr($expectedCommit, 0, 12));
}

$storefront = qa_http($base . '/api/v1/storefront');
$check('staging-smoke.storefront', $base . '/api/v1/storefront', 'GET /api/v1/storefront -> 200 JSON',
    $storefront['status'] === 200 && $storefront['json'] !== null, 'status=' . $storefront['status']);

$shell = qa_http($base . '/');
$check('staging-smoke.spa-shell', $base . '/', 'GET / -> 200 HTML с <div id="app">',
    $shell['status'] === 200 && str_contains($shell['body'], '<div id="app">'), 'status=' . $shell['status']);

$installer = qa_http($base . '/install');
$check('staging-smoke.installer-closed', $base . '/install', 'GET /install -> 404 (мастер закрыт)',
    $installer['status'] === 404, 'status=' . $installer['status']);

foreach ([
    'staging-smoke.dotenv' => ['/.env.example', 'dotfile не отдаётся'],
    'staging-smoke.vendor' => ['/vendor/autoload.php', 'vendor не отдаётся'],
    'staging-smoke.config' => ['/config/nabilet.php', 'config не отдаётся'],
] as $id => [$path, $expected]) {
    $res = qa_http($base . $path);
    $check($id, $base . $path, $expected . ' (≥403)', $res['status'] >= 403, 'status=' . $res['status']);
}

$token = (string) (getenv('STAGING_API_TOKEN') ?: '');
if ($token !== '') {
    $ch = curl_init($base . '/api/v1/admin/qa/report');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Bearer ' . $token],
    ]);
    $raw = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $json = json_decode($raw, true);
    $check('staging-smoke.qa-report', $base . '/api/v1/admin/qa/report', 'GET /admin/qa/report -> 200 JSON',
        $status === 200 && is_array($json), 'status=' . $status);
    if (is_array($json)) {
        $check('staging-smoke.qa-report-version', $base . '/api/v1/admin/qa/report', 'отчёт подтверждает версию',
            ($json['version']['version'] ?? '') === $version, (string) ($json['version']['version'] ?? 'missing'));
        $check('staging-smoke.qa-report-commit', $base . '/api/v1/admin/qa/report', 'отчёт подтверждает commit',
            strtolower((string) ($json['commit_sha'] ?? '')) === $commit, (string) ($json['commit_sha'] ?? 'missing'));
    }
}

$failed = count(array_filter($tests, static fn (array $t): bool => $t['status'] !== 'passed'));
$report = [
    'format' => 'nabilet-qa-report-v1',
    'generated_at' => gmdate('c'),
    'commit' => (string) (getenv('QA_COMMIT_SHA') ?: ''),
    'mode' => (string) (getenv('QA_MODE') ?: 'smoke'),
    'base_url' => $base,
    'summary' => ['total' => count($tests), 'passed' => count($tests) - $failed, 'failed' => $failed, 'skipped' => 0],
    'tests' => $tests,
];

if ($reportPath !== '') {
    file_put_contents($reportPath, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
}
printf("\nSMOKE QA: %d/%d PASS\n", count($tests) - $failed, count($tests));

exit($failed === 0 ? 0 : 1);
