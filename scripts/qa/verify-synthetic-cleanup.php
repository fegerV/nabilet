<?php

declare(strict_types=1);

/**
 * Верификация очистки синтетических данных staging-QA.
 *
 *   php scripts/qa/verify-synthetic-cleanup.php <cleanup.json> [cleanup2.json ...] \
 *       [--log=qa-synthetic-orgs.jsonl] [--output=qa-synthetic-cleanup.json]
 *
 * `<cleanup.json>` — JSON-ответ `php artisan nabilet:qa:cleanup-synthetic`
 * (запускается на сервере в шаге `if: always()`, по одному файлу на штамп
 * плюс сборка просроченных данных).
 * `--log` — журнал созданных синтетических организаций из Playwright-помощника;
 * проверяет, что для КАЖДОГО штампа этого прогона (включая аварийно прерванный)
 * выполнено удаление, а не только для части данных.
 */

$args = array_slice($argv, 1);
$inputs = [];
$logPath = '';
$outputPath = '';
foreach ($args as $arg) {
    if (str_starts_with($arg, '--log=')) {
        $logPath = substr($arg, strlen('--log='));
    } elseif (str_starts_with($arg, '--output=')) {
        $outputPath = substr($arg, strlen('--output='));
    } else {
        $inputs[] = $arg;
    }
}

if ($inputs === []) {
    fwrite(STDERR, "usage: verify-synthetic-cleanup.php <cleanup.json> [...] [--log=<jsonl>] [--output=<json>]\n");
    exit(2);
}

$reports = [];
foreach ($inputs as $input) {
    if (! is_file($input)) {
        fwrite(STDERR, "missing cleanup JSON: {$input}\n");
        exit(2);
    }
    $decoded = json_decode((string) file_get_contents($input), true);
    if (! is_array($decoded)) {
        fwrite(STDERR, "invalid cleanup JSON: {$input}\n");
        exit(2);
    }
    $reports[] = $decoded;
}

$deletedNames = [];
foreach ($reports as $decoded) {
    foreach (($decoded['deleted'] ?? []) as $row) {
        if (is_array($row) && isset($row['name'])) {
            $deletedNames[] = (string) $row['name'];
        }
    }
}

$createdStamps = [];
if ($logPath !== '' && is_file($logPath)) {
    foreach (explode("\n", (string) file_get_contents($logPath)) as $line) {
        $line = trim($line);
        if ($line === '') continue;
        $row = json_decode($line, true);
        if (is_array($row) && isset($row['stamp'])) {
            $createdStamps[(string) $row['stamp']] = true;
        }
    }
}

$leftovers = [];
foreach (array_keys($createdStamps) as $stamp) {
    $expected = 'QA Staging ' . $stamp;
    if (! in_array($expected, $deletedNames, true)) {
        $leftovers[] = $expected;
    }
}

$dryRun = false;
foreach ($reports as $decoded) {
    if ((bool) ($decoded['dry_run'] ?? false)) {
        $dryRun = true;
    }
}
$clean = ! $dryRun && $leftovers === [];

$report = [
    'format' => 'nabilet-synthetic-cleanup-v1',
    'checked_at' => gmdate('c'),
    'clean' => $clean,
    'dry_run' => $dryRun,
    'created_stamps' => array_values(array_keys($createdStamps)),
    'deleted_organizations' => $deletedNames,
    'leftovers' => $leftovers,
    'server_reports' => $reports,
];

if ($outputPath !== '') {
    file_put_contents($outputPath, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
}

printf(
    "Synthetic cleanup: %s (created %d, deleted %d, leftovers %d, dry_run=%s)\n",
    $clean ? 'CLEAN' : 'NOT CLEAN',
    count($createdStamps),
    count($deletedNames),
    count($leftovers),
    $dryRun ? 'yes' : 'no'
);
foreach ($leftovers as $name) {
    echo "  leftover: {$name}\n";
}

exit($clean ? 0 : 1);
