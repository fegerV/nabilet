<?php

declare(strict_types=1);

/**
 * Объединить машиночитаемые QA-отчёты в один `nabilet-qa-report-v1`.
 *
 *   php scripts/qa/merge-qa-report.php <output.json> <input1.json> [input2.json ...]
 *
 * Принимает как собственный формат (`scripts/qa/staging-qa-smoke.php`,
 * `tests/e2e/staging/qa-reporter.ts`), так и стандартный JSON Playwright
 * (`test-results/results.json`, например для upgrade-recovery.spec.ts).
 */

$args = array_slice($argv, 1);
$output = (string) array_shift($args);
if ($output === '' || $args === []) {
    fwrite(STDERR, "usage: merge-qa-report.php <output.json> <input.json> [...]\n");
    exit(2);
}

$commit = (string) (getenv('QA_COMMIT_SHA') ?: '');
$mode = (string) (getenv('QA_MODE') ?: '');
$baseUrl = (string) (getenv('QA_BASE_URL') ?: getenv('STAGING_URL') ?: '');
$tests = [];
$seen = [];

$add = static function (array $entry) use (&$tests, &$seen): void {
    $id = (string) ($entry['id'] ?? '');
    if ($id === '') {
        return;
    }
    $key = $id . '|' . (string) ($entry['url'] ?? '');
    if (isset($seen[$key])) {
        // Повтор одного id в одном прогоне — не дублируем, оставляем последний статус.
        $tests[$seen[$key]] = $entry;
        return;
    }
    $seen[$key] = count($tests);
    $tests[] = $entry;
};

$normalize = static function (array $row, string $source) use ($commit, $mode, $baseUrl, $add): void {
    $status = (string) ($row['status'] ?? 'failed');
    if ($status === 'expected' || $status === 'unexpected') {
        $status = $status === 'expected' ? 'passed' : 'failed';
    }
    $error = (string) ($row['error'] ?? '');
    $expected = (string) ($row['expected'] ?? 'сценарий завершается без ошибок');
    $actual = (string) ($row['actual'] ?? ($status === 'passed' ? 'совпадает с ожидаемым' : ($error !== '' ? $error : $status)));
    $screenshots = [];
    $traces = [];
    foreach (($row['screenshots'] ?? []) as $item) {
        if (is_string($item)) {
            $screenshots[] = ['file' => basename($item), 'url' => $item];
        } elseif (is_array($item)) {
            $screenshots[] = ['file' => (string) ($item['file'] ?? ''), 'url' => (string) ($item['url'] ?? '')];
        }
    }
    foreach (($row['traces'] ?? []) as $item) {
        if (is_string($item)) {
            $traces[] = ['file' => basename($item), 'url' => $item];
        } elseif (is_array($item)) {
            $traces[] = ['file' => (string) ($item['file'] ?? ''), 'url' => (string) ($item['url'] ?? '')];
        }
    }
    $add([
        'id' => (string) ($row['id'] ?? ''),
        'title' => (string) ($row['title'] ?? $row['id'] ?? ''),
        'file' => (string) ($row['file'] ?? $source),
        'commit' => (string) ($row['commit'] ?? $commit),
        'mode' => (string) ($row['mode'] ?? $mode),
        'url' => (string) ($row['url'] ?? $baseUrl),
        'expected' => $expected,
        'actual' => $actual,
        'status' => $status,
        'duration_ms' => (int) ($row['duration_ms'] ?? 0),
        'error' => $error,
        'screenshots' => $screenshots,
        'traces' => $traces,
        'run_url' => (string) ($row['run_url'] ?? ''),
    ]);
};

/** @param list<array<string,mixed>> $suites */
$walkPlaywrightSuites = static function (array $suites, string $source) use (&$walkPlaywrightSuites, $normalize, $commit, $baseUrl): void {
    foreach ($suites as $suite) {
        foreach (($suite['specs'] ?? []) as $spec) {
            $title = (string) ($spec['title'] ?? '');
            $tags = array_values(array_filter(
                array_map(static fn (mixed $t): string => (string) $t, $spec['tags'] ?? []),
                static fn (string $t): bool => str_starts_with($t, '@')
            ));
            $id = $tags !== [] ? ltrim($tags[0], '@') : $title;
            foreach (($spec['tests'] ?? []) as $test) {
                foreach (($test['results'] ?? []) as $result) {
                    $status = (string) ($result['status'] ?? 'failed');
                    $error = (string) ($result['error']['message'] ?? '');
                    $screenshots = [];
                    $traces = [];
                    foreach (($result['attachments'] ?? []) as $attachment) {
                        $name = (string) ($attachment['name'] ?? '');
                        $path = (string) ($attachment['path'] ?? '');
                        if ($path === '') {
                            continue;
                        }
                        $item = ['file' => basename($path), 'url' => $path];
                        if ($name === 'trace' || str_ends_with($path, '.zip')) {
                            $traces[] = $item;
                        } elseif ((string) ($attachment['contentType'] ?? '') === 'image/png') {
                            $screenshots[] = $item;
                        }
                    }
                    $normalize([
                        'id' => $id,
                        'title' => $title,
                        'file' => (string) ($spec['file'] ?? $source),
                        'commit' => $commit,
                        'url' => $baseUrl,
                        'expected' => 'Playwright-сценарий проходит без ошибок',
                        'actual' => $status === 'passed' ? 'совпадает с ожидаемым' : ($error !== '' ? $error : $status),
                        'status' => $status,
                        'duration_ms' => (int) ($result['duration'] ?? 0),
                        'error' => $error,
                        'screenshots' => $screenshots,
                        'traces' => $traces,
                    ], $source);
                }
            }
        }
        if (isset($suite['suites']) && is_array($suite['suites'])) {
            $walkPlaywrightSuites($suite['suites'], $source);
        }
    }
};

foreach ($args as $input) {
    if (! is_file($input)) {
        fwrite(STDERR, "missing input: {$input}\n");
        continue;
    }
    $decoded = json_decode((string) file_get_contents($input), true);
    if (! is_array($decoded)) {
        fwrite(STDERR, "invalid JSON: {$input}\n");
        continue;
    }
    if (isset($decoded['format']) && $decoded['format'] === 'nabilet-qa-report-v1') {
        foreach (($decoded['tests'] ?? []) as $row) {
            if (is_array($row)) {
                $normalize($row, $input);
            }
        }
    } elseif (isset($decoded['suites']) && is_array($decoded['suites'])) {
        $walkPlaywrightSuites($decoded['suites'], $input);
    }
}

$passed = count(array_filter($tests, static fn (array $t): bool => $t['status'] === 'passed'));
$failed = count(array_filter($tests, static fn (array $t): bool => in_array($t['status'], ['failed', 'timedOut', 'unexpected'], true)));
$report = [
    'format' => 'nabilet-qa-report-v1',
    'generated_at' => gmdate('c'),
    'commit' => $commit,
    'mode' => $mode,
    'base_url' => $baseUrl,
    'summary' => ['total' => count($tests), 'passed' => $passed, 'failed' => $failed, 'skipped' => count($tests) - $passed - $failed],
    'tests' => $tests,
];
file_put_contents($output, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
printf("Merged QA report: %s (%d tests, %d passed, %d failed)\n", $output, count($tests), $passed, $failed);

exit($failed === 0 ? 0 : 1);
