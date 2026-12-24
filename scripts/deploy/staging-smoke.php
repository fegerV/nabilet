<?php

declare(strict_types=1);

/**
 * API-smoke после развёртывания staging.
 *
 *   php scripts/deploy/staging-smoke.php <base_url> <expected_version> <expected_commit> \
 *       [token] [report_json] [expected_channel] [expected_build_number]
 *
 * Проверяет только чтение и не меняет данные. Токен (если задан) — обычный
 * Bearer администратора staging; он не печатается и не попадает в отчёт.
 * Для development-сборок канал (`staging`) и номер сборки сверяются с
 * `/api/v1/health`, чтобы убедиться, что установлен именно подписанный артефакт.
 */

$base = rtrim((string) ($argv[1] ?? ''), '/');
$expectedVersion = (string) ($argv[2] ?? '');
$expectedCommit = strtolower((string) ($argv[3] ?? ''));
$token = (string) ($argv[4] ?? '');
if ($token === '') {
    $token = (string) (getenv('STAGING_API_TOKEN') ?: '');
}
$reportPath = (string) ($argv[5] ?? '');
$expectedChannel = (string) ($argv[6] ?? '');
$expectedBuildNumber = isset($argv[7]) && $argv[7] !== '' ? (int) $argv[7] : null;

if ($base === '' || $expectedVersion === '' || $expectedCommit === '') {
    fwrite(STDERR, "usage: staging-smoke.php <base_url> <expected_version> <expected_commit> [token] [report_json] [expected_channel] [expected_build_number]\n");
    exit(2);
}

/** @return array{status:int, body:string, json:array<string,mixed>|null} */
function http_get(string $url, string $token = ''): array
{
    $headers = ['Accept: application/json', 'User-Agent: nabilet-staging-smoke/1'];
    if ($token !== '') {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HTTPHEADER => $headers,
    ]);
    $body = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $json = json_decode($body, true);

    return ['status' => $status, 'body' => $body, 'json' => is_array($json) ? $json : null];
}

$checks = [];
$failed = 0;
$check = static function (string $name, bool $ok, string $detail = '') use (&$checks, &$failed): void {
    $checks[] = ['name' => $name, 'ok' => $ok, 'detail' => $detail];
    if (! $ok) {
        $failed++;
    }
    printf("  [%s] %s%s\n", $ok ? 'OK  ' : 'FAIL', $name, $detail !== '' ? ' — ' . $detail : '');
};

// 1. Публичный health: версия и commit совпадают с собранным артефактом.
$health = http_get($base . '/api/v1/health');
$check('GET /api/v1/health -> 200', $health['status'] === 200, 'status=' . $health['status']);
$check('health.status = ok', ($health['json']['status'] ?? '') === 'ok', (string) ($health['json']['status'] ?? ''));
$check(
    'health.version совпадает со сборкой',
    ($health['json']['version'] ?? '') === $expectedVersion,
    (string) ($health['json']['version'] ?? 'missing') . ' vs ' . $expectedVersion
);
$check(
    'health.commit совпадает с commit SHA',
    strtolower((string) ($health['json']['commit'] ?? '')) === $expectedCommit,
    substr((string) ($health['json']['commit'] ?? 'missing'), 0, 12) . ' vs ' . substr($expectedCommit, 0, 12)
);
if ($expectedChannel !== '') {
    $check(
        'health.channel совпадает с каналом сборки',
        ($health['json']['channel'] ?? '') === $expectedChannel,
        (string) ($health['json']['channel'] ?? 'missing') . ' vs ' . $expectedChannel
    );
}
if ($expectedBuildNumber !== null) {
    $check(
        'health.build_number совпадает с номером сборки',
        (int) ($health['json']['build_number'] ?? -1) === $expectedBuildNumber,
        (string) ($health['json']['build_number'] ?? 'missing') . ' vs ' . $expectedBuildNumber
    );
}

// 2. Публичная витрина отвечает JSON.
$storefront = http_get($base . '/api/v1/storefront');
$check('GET /api/v1/storefront -> 200 JSON', $storefront['status'] === 200 && $storefront['json'] !== null, 'status=' . $storefront['status']);

// 3. Аутентифицированная диагностика (если передан токен администратора).
if ($token !== '') {
    $qa = http_get($base . '/api/v1/admin/qa/report', $token);
    $check('GET /api/v1/admin/qa/report -> 200 JSON', $qa['status'] === 200 && $qa['json'] !== null, 'status=' . $qa['status']);
    $check(
        'QA-отчёт подтверждает версию',
        ($qa['json']['version']['version'] ?? '') === $expectedVersion,
        (string) ($qa['json']['version']['version'] ?? 'missing')
    );
    $check(
        'QA-отчёт подтверждает commit SHA',
        strtolower((string) ($qa['json']['commit_sha'] ?? '')) === $expectedCommit,
        substr((string) ($qa['json']['commit_sha'] ?? 'missing'), 0, 12)
    );
    $check('QA-отчёт содержит database/modules/routes', isset($qa['json']['database'], $qa['json']['modules'], $qa['json']['routes']));
}

$report = [
    'checked_at' => gmdate('c'),
    'base_url' => $base,
    'expected_version' => $expectedVersion,
    'expected_commit' => $expectedCommit,
    'expected_channel' => $expectedChannel,
    'expected_build_number' => $expectedBuildNumber,
    'ok' => $failed === 0,
    'failed' => $failed,
    'checks' => $checks,
];

if ($reportPath !== '') {
    file_put_contents($reportPath, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
}

exit($failed === 0 ? 0 : 1);
