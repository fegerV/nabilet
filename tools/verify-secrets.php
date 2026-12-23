<?php

declare(strict_types=1);

/**
 * Гейт безопасности: в отслеживаемых файлах репозитория не должно быть
 * секретов и учётных данных.
 *
 * Что ловим:
 *   - приватные ключи (PEM), AWS access key, Stripe live-ключи, GitHub-токены;
 *   - JWT-токены (сессии/куки, OAuth);
 *   - Yandex/Google OAuth-токены;
 *   - куки сессий (`laravel_session`, `XSRF-TOKEN`, `remember_web_*`);
 *   - заголовки Authorization: Bearer с реальным токеном (не challenge-заголовок
 *     OAuth и не фикстуры тестов);
 *   - отслеживаемые `.env` (кроме шаблона `.env.example`);
 *   - имена файлов с сохранёнными куками/заголовками (`cookies.txt`, `csrf.txt`,
 *     `*_headers.txt`).
 *
 * Проверка идёт по `git ls-files` (текстовые файлы, без изображений/архивов),
 * поэтому локальные игнорируемые `.env`, `.shots/`, `outputs/` и `qa-scripts/`
 * не мешают, но любой случайно добавленный в индекс секрет остановит CI.
 *
 * Usage:
 *   php tools/verify-secrets.php
 */

$root = dirname(__DIR__);

/**
 * Осознанные исключения: путь => проверка => причина.
 * Каждое исключение — утверждение, что совпадение не является секретом.
 */
const ACCEPTED = [
    'app/Modules/OAuth/Http/Middleware/ResolveOAuthAccessToken.php#bearer' =>
        'WWW-Authenticate challenge: Bearer resource_metadata="...", scope="..." — параметры ответа, не токен.',
];

$patterns = [
    'private_key' => '/-----BEGIN [A-Z ]*PRIVATE KEY-----/',
    'aws_key' => '/\bAKIA[0-9A-Z]{16}\b/',
    'stripe_live' => '/\b(?:sk|rk)_live_[A-Za-z0-9]{10,}/',
    'github_token' => '/\b(?:ghp|gho|ghu|ghs|ghr)_[A-Za-z0-9]{20,}\b|\bgithub_pat_[A-Za-z0-9_]{20,}\b/',
    'jwt' => '/\beyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{8,}\b/',
    'yandex_oauth' => '/\bya29\.[A-Za-z0-9._-]{20,}/',
    'session_cookie' => '/(?:laravel_session|XSRF-TOKEN|phpsessid|nabilet_session|remember_web_[a-f0-9]+|session)=[A-Za-z0-9%._-]{16,}/',
    'bearer' => '/\bBearer\s+[A-Za-z0-9._~+\/=-]{24,}/',
];

/** Где проверка `bearer` не применяется: тесты используют заведомо фиктивные токены. */
$bearerSkipPrefixes = ['tests/'];

/** Запрещённые имена отслеживаемых файлов (сохранённые сессии/куки). */
function forbiddenName(string $path): ?string
{
    $base = basename($path);

    if (preg_match('/^\.env(?:\..+)?$/', $base) === 1 && $base !== '.env.example') {
        return 'tracked environment file';
    }
    if (preg_match('/^(?:cookies?|csrf)\.txt$/i', $base) === 1) {
        return 'saved cookies/CSRF token file';
    }
    if (preg_match('/_headers\.txt$/i', $base) === 1) {
        return 'saved HTTP headers with cookies';
    }

    return null;
}

$binaryExtensions = [
    'png', 'jpg', 'jpeg', 'gif', 'webp', 'ico', 'pdf', 'zip', 'gz', 'tgz', 'tar', '7z', 'rar',
    'woff', 'woff2', 'ttf', 'otf', 'eot', 'mp3', 'mp4', 'webm', 'mov', 'wav', 'ogg', 'bin',
    'so', 'dll', 'exe', 'phar', 'xlsx', 'docx', 'pptx', 'sqlite', 'db',
];

function trackedFiles(string $root): array
{
    $command = 'git -C ' . escapeshellarg($root) . ' -c core.quotepath=false ls-files';
    $output = @shell_exec($command);
    if (! is_string($output) || trim($output) === '') {
        return [];
    }

    return array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $output) ?: [])));
}

$files = trackedFiles($root);
if ($files === []) {
    fwrite(STDERR, "verify-secrets: git ls-files returned no files (run inside a git checkout).\n");
    exit(1);
}

$violations = [];
$scanned = 0;

foreach ($files as $relative) {
    $path = $root . '/' . $relative;
    if (! is_file($path)) {
        continue;
    }

    $nameIssue = forbiddenName($relative);
    if ($nameIssue !== null) {
        $violations[] = sprintf('  %s  forbidden tracked file: %s', $relative, $nameIssue);
        continue;
    }

    $extension = strtolower(pathinfo($relative, PATHINFO_EXTENSION));
    if (in_array($extension, $binaryExtensions, true)) {
        continue;
    }

    $contents = @file_get_contents($path);
    if (! is_string($contents) || str_contains($contents, "\0")) {
        continue;
    }
    $scanned++;

    foreach ($patterns as $name => $pattern) {
        if ($name === 'bearer') {
            foreach ($bearerSkipPrefixes as $prefix) {
                if (str_starts_with($relative, $prefix)) {
                    continue 2;
                }
            }
        }
        if (preg_match_all($pattern, $contents, $matches, PREG_OFFSET_CAPTURE) === 0) {
            continue;
        }
        $key = $relative . '#' . $name;
        if (array_key_exists($key, ACCEPTED)) {
            continue;
        }
        foreach ($matches[0] as [$match, $offset]) {
            $line = substr_count(substr($contents, 0, (int) $offset), "\n") + 1;
            $masked = strlen($match) > 12 ? substr($match, 0, 8) . '…' : $match;
            $violations[] = sprintf('  %s:%d  %s (%s)', $relative, $line, $name, $masked);
        }
    }
}

echo "verify-secrets: {$scanned} tracked text file(s) scanned\n";

if ($violations !== []) {
    echo "\nPossible secrets in tracked files:\n" . implode("\n", $violations) . "\n";
    echo "\nRemove the values, rotate the affected keys, and update .gitignore.\n";
    exit(1);
}

echo "OK — no secrets found in tracked files.\n";
exit(0);
