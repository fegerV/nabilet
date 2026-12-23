<?php

declare(strict_types=1);

/**
 * Ожидание подтверждения, что на staging установлена ИМЕННО та сборка, которая
 * опубликована (HTTPS Pull Deploy).
 *
 *   php scripts/deploy/wait-for-staging-build.php <base_url> <expected_version> \
 *       <expected_commit> <expected_channel> <expected_build_number> \
 *       [timeout_seconds] [interval_seconds] [report_json]
 *
 * Зачем это отдельный шаг, а не «подождать и запустить тесты»
 *   Pull-деплой асинхронен: публикация архива и его установка на сервере
 *   разделены кроном. Если запустить Playwright сразу после публикации, тесты
 *   будут бить по СТАРОЙ сборке, и результат окажется ложным — либо зелёным
 *   (дефект новой сборки не проявился), либо красным (дефект старой).
 *
 * Что проверяется
 *   `GET /api/v1/health` отдаёт версию, commit, канал и номер сборки
 *   установленного кода. Совпадение всех четырёх полей доказывает, что
 *   веб-рантайм обслуживает именно подписанный артефакт.
 *
 * Скрипт ничего не меняет: только читает публичный эндпоинт. Токен не нужен.
 */

$base = rtrim((string) ($argv[1] ?? ''), '/');
$expectedVersion = (string) ($argv[2] ?? '');
$expectedCommit = strtolower(trim((string) ($argv[3] ?? '')));
$expectedChannel = (string) ($argv[4] ?? '');
$expectedBuild = isset($argv[5]) && $argv[5] !== '' ? (int) $argv[5] : null;
$timeout = isset($argv[6]) && $argv[6] !== '' ? max(30, (int) $argv[6]) : 1800;
$interval = isset($argv[7]) && $argv[7] !== '' ? max(5, (int) $argv[7]) : 30;
$reportPath = (string) ($argv[8] ?? '');

if ($base === '' || $expectedVersion === '' || $expectedCommit === '') {
    fwrite(STDERR, "usage: wait-for-staging-build.php <base_url> <expected_version> <expected_commit> <expected_channel> <expected_build_number> [timeout] [interval] [report_json]\n");
    exit(2);
}

/** @return array{status:int, json:array<string,mixed>|null, error:string} */
function health(string $url): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'User-Agent: nabilet-staging-wait/1'],
    ]);
    $body = curl_exec($ch);
    $error = curl_error($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    if ($body === false) {
        return ['status' => $status, 'json' => null, 'error' => $error];
    }

    $json = json_decode((string) $body, true);

    return ['status' => $status, 'json' => is_array($json) ? $json : null, 'error' => ''];
}

$startedAt = time();
$last = ['status' => 0, 'json' => null, 'error' => ''];
$matched = false;

while (true) {
    $last = health($base . '/api/v1/health');
    $json = $last['json'];

    $version = (string) ($json['version'] ?? '');
    $commit = strtolower((string) ($json['commit'] ?? ''));
    $channel = (string) ($json['channel'] ?? '');
    $build = isset($json['build_number']) ? (int) $json['build_number'] : null;

    $ok = $last['status'] === 200
        && $version === $expectedVersion
        && $commit !== '' && hash_equals($expectedCommit, $commit)
        && ($expectedChannel === '' || $channel === $expectedChannel)
        && ($expectedBuild === null || $build === $expectedBuild);

    if ($ok) {
        $matched = true;
        break;
    }

    if ((time() - $startedAt) >= $timeout) {
        break;
    }

    // Сайт может быть в режиме обслуживания или отвечать 503 — это нормальное
    // промежуточное состояние обновления, а не повод падать сразу.
    printf(
        "  ожидание: status=%d version=%s commit=%s channel=%s build=%s (прошло %d с)\n",
        $last['status'],
        $version === '' ? '—' : $version,
        $commit === '' ? '—' : substr($commit, 0, 12),
        $channel === '' ? '—' : $channel,
        $build === null ? '—' : (string) $build,
        time() - $startedAt
    );

    sleep($interval);
}

$elapsed = time() - $startedAt;
$report = [
    'checked_at' => gmdate('c'),
    'base_url' => $base,
    'expected' => [
        'version' => $expectedVersion,
        'commit' => $expectedCommit,
        'channel' => $expectedChannel,
        'build_number' => $expectedBuild,
    ],
    'actual' => [
        'status' => $last['status'],
        'version' => (string) ($last['json']['version'] ?? ''),
        'commit' => strtolower((string) ($last['json']['commit'] ?? '')),
        'channel' => (string) ($last['json']['channel'] ?? ''),
        'build_number' => isset($last['json']['build_number']) ? (int) $last['json']['build_number'] : null,
        'error' => $last['error'],
    ],
    'matched' => $matched,
    'waited_seconds' => $elapsed,
    'timeout_seconds' => $timeout,
];

if ($reportPath !== '') {
    file_put_contents(
        $reportPath,
        json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n"
    );
}

if ($matched) {
    printf("OK — на staging установлена сборка %s #%s (%s) за %d с.\n", $expectedVersion, $expectedBuild ?? '—', substr($expectedCommit, 0, 12), $elapsed);
    exit(0);
}

fwrite(STDERR, sprintf(
    "FAIL — за %d с staging не подтвердил сборку %s #%s (%s). Последний ответ: status=%d version=%s commit=%s channel=%s build=%s%s\n",
    $elapsed,
    $expectedVersion,
    $expectedBuild ?? '—',
    substr($expectedCommit, 0, 12),
    $last['status'],
    (string) ($last['json']['version'] ?? '—'),
    substr(strtolower((string) ($last['json']['commit'] ?? '')), 0, 12),
    (string) ($last['json']['channel'] ?? '—'),
    isset($last['json']['build_number']) ? (string) $last['json']['build_number'] : '—',
    $last['error'] !== '' ? ' error=' . $last['error'] : ''
));
exit(1);
