<?php

declare(strict_types=1);

/**
 * Инварианты подписанных development-сборок (без vendor/ и без Laravel).
 *
 * Usage: php tools/verify-dev-build.php
 *
 * Проверяет, что разделение стабильной версии продукта и идентификатора
 * тестовой сборки не ослаблено:
 *   1. V1-канон стабильных релизов не изменён (старые подписи действительны);
 *   2. V2-канон сборки staging подписывает build_number, commit_sha, base_version;
 *   3. последовательные обновления в рамках одной версии разрешены, повтор и
 *      откат сборки запрещены;
 *   4. development-сборки на production запрещены;
 *   5. неподписанные dev-сборки и --sha256-фолбэк отсутствуют.
 */

require __DIR__ . '/../app/Modules/Updater/Domain/ReleaseManifest.php';

use Nabilet\Modules\Updater\Domain\ReleaseManifest;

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

echo "\nNABILET — signed development build invariants\n";
echo str_repeat('-', 70), "\n\n";

$builder = (string) @file_get_contents($root . '/scripts/build-hosting-zip.php');
$verifier = (string) @file_get_contents($root . '/tools/verify-release-artifact.php');
$manifestVerifier = (string) @file_get_contents($root . '/app/Modules/Updater/Services/ManifestVerifier.php');
$applyCommand = (string) @file_get_contents($root . '/app/Modules/Updater/Console/UpdateApplyCommand.php');
$installed = (string) @file_get_contents($root . '/app/Modules/System/Services/InstalledRelease.php');
$deploy = (string) @file_get_contents($root . '/.github/workflows/deploy-staging.yml');
$continuous = (string) @file_get_contents($root . '/.github/workflows/staging-continuous.yml');
$applyScript = (string) @file_get_contents($root . '/scripts/deploy/apply-on-server.sh');

// ── 1. V1 stable canonical is unchanged ─────────────────────────────────────
$stable = ReleaseManifest::fromArray([
    'version' => '1.17.17',
    'released_at' => '2026-11-25T12:00:00Z',
    'channel' => 'stable',
    'artifact' => 'nabilet-update-safe-v1.17.17.zip',
    'sha256' => str_repeat('a', 64),
    'size_bytes' => 1000,
    'php' => ['min' => '8.3.0', 'max_exclusive' => '9.0.0', 'extensions' => ['openssl']],
    'from_versions' => [],
    'migrations' => 2,
    'commit_sha' => str_repeat('b', 40),
    'signature' => 'c2ln',
]);
check('V1 stable prefix is unchanged', str_starts_with($stable->canonical(), "NABILET-UPDATE-V1\nschema=1\n"));
check('V1 stable canonical does not include build_number', ! str_contains($stable->canonical(), 'build_number='));
check('stable build_number is 0', $stable->buildNumber === 0 && ! $stable->isDevelopment());
check('builder keeps V1 canonical for stable', str_contains($builder, "'NABILET-UPDATE-V1'") && str_contains($builder, "'schema=1'"));
check('artifact verifier keeps V1 canonical for stable', str_contains($verifier, "'NABILET-UPDATE-V1'") && str_contains($verifier, "'schema=1'"));

// ── 2. V2 dev canonical binds build identity ────────────────────────────────
$dev = ReleaseManifest::fromArray([
    'version' => '1.17.17',
    'base_version' => '1.17.17',
    'build_number' => 101,
    'channel' => 'staging',
    'released_at' => '2026-11-25T12:00:00Z',
    'artifact' => 'nabilet-update-safe-v1.17.17-staging-b101.zip',
    'sha256' => str_repeat('a', 64),
    'size_bytes' => 1000,
    'php' => ['min' => '8.3.0', 'max_exclusive' => '9.0.0', 'extensions' => ['openssl']],
    'from_versions' => [],
    'migrations' => 2,
    'commit_sha' => str_repeat('c', 40),
    'signature' => 'c2ln',
]);
check('V2 dev prefix is NABILET-UPDATE-V2', str_starts_with($dev->canonical(), "NABILET-UPDATE-V2\nschema=2\n"));
foreach (['version=', 'base_version=', 'build_number=', 'commit_sha=', 'sha256='] as $line) {
    check('V2 canonical signs ' . rtrim($line, '='), str_contains($dev->canonical(), "\n" . $line));
}
check('V2 canonical includes exact build number', str_contains($dev->canonical(), 'build_number=101'));
check('V2 canonical includes exact commit', str_contains($dev->canonical(), 'commit_sha=' . str_repeat('c', 40)));
check('builder produces V2 canonical', str_contains($builder, "'NABILET-UPDATE-V2'") && str_contains($builder, "'schema=2'"));
check('artifact verifier checks V2 canonical', str_contains($verifier, "'NABILET-UPDATE-V2'") && str_contains($verifier, "'schema=2'"));
check('builder requires signing key for staging', str_contains($builder, 'Development-сборка требует ключ подписи'));

// ── 3. Sequential staging updates, no rollback / replay ────────────────────
$commitA = str_repeat('a', 40);
$commitB = str_repeat('b', 40);
$build1 = ReleaseManifest::fromArray(['version' => '1.17.17', 'base_version' => '1.17.17', 'build_number' => 1, 'channel' => 'staging', 'released_at' => '2026-12-01T00:00:00Z', 'artifact' => 'a.zip', 'sha256' => str_repeat('a', 64), 'size_bytes' => 1, 'php' => ['min' => '8.3.0', 'max_exclusive' => '9.0.0', 'extensions' => []], 'from_versions' => [], 'migrations' => 0, 'commit_sha' => $commitA]);
$build2 = ReleaseManifest::fromArray(['version' => '1.17.17', 'base_version' => '1.17.17', 'build_number' => 2, 'channel' => 'staging', 'released_at' => '2026-12-01T00:00:00Z', 'artifact' => 'b.zip', 'sha256' => str_repeat('b', 64), 'size_bytes' => 1, 'php' => ['min' => '8.3.0', 'max_exclusive' => '9.0.0', 'extensions' => []], 'from_versions' => [], 'migrations' => 0, 'commit_sha' => $commitB]);
check('first staging build installs over stable same version', $build1->appliesToBuild('1.17.17', 0, 'stable', $commitA));
check('sequential staging build is allowed without version bump', $build2->appliesToBuild('1.17.17', 1, 'staging', $commitA));
check('replay of same build number is rejected', ! $build2->appliesToBuild('1.17.17', 2, 'staging', $commitA));
check('rollback to older build number is rejected', ! $build2->appliesToBuild('1.17.17', 3, 'staging', $commitA));
check('staging build cannot change base product version', ! $build2->appliesToBuild('1.17.16', 1, 'staging', $commitA));
check('installed identity carries build_number', str_contains($installed, "'build_number'") && str_contains($installed, 'function accepts('));
check('orchestrator verifies build number after swap', str_contains((string) @file_get_contents($root . '/app/Modules/Updater/Services/UpdateOrchestrator.php'), 'expectedBuildNumber'));

// ── 4. Production ban ───────────────────────────────────────────────────────
check('verifier bans dev builds on production', str_contains($manifestVerifier, "UPDATE_DEV_BUILD_ON_PRODUCTION") && str_contains($manifestVerifier, "app()->environment('production')"));
check('apply command bans dev builds on production', str_contains($applyCommand, 'Установка development-сборок на production запрещена'));
check('apply command requires signature for dev builds', str_contains($applyCommand, 'Development-сборка требует --require-signature'));
check('remote apply script blocks production env', str_contains($applyScript, 'APP_ENV=production') || str_contains($applyScript, 'production'));

// ── 5. Workflows and signs ──────────────────────────────────────────────────
check('deploy-staging builds staging channel with build number', str_contains($deploy, '--channel=staging') && str_contains($deploy, '--build-number='));
check('deploy-staging verifies channel and build number', str_contains($deploy, '--expected-channel=staging') && str_contains($deploy, '--expected-build-number='));
check('staging-continuous workflow exists', $continuous !== '');
check('staging-continuous builds signed dev build', str_contains($continuous, '--channel=staging') && str_contains($continuous, '--check-signature'));
check('CI wires dev-build gate', str_contains((string) @file_get_contents($root . '/.github/workflows/ci.yml'), 'php tools/verify-dev-build.php'));
check('deploy-staging never uses --sha256', ! str_contains($deploy, '--sha256'));

echo "\n", str_repeat('-', 70), "\n";
printf("Passed: %d, failed: %d\n", $passed, $failed);
if ($failed > 0) {
    echo "FAILED:\n";
    foreach ($failures as $failure) {
        echo "  - {$failure}\n";
    }
    exit(1);
}
echo "OK — signed development build invariants hold.\n";
exit(0);
