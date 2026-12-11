<?php

declare(strict_types=1);

namespace Nabilet\Tests\Unit;

use Nabilet\Modules\Updater\Domain\ReleaseManifest;
use Nabilet\Modules\Updater\Domain\UpdateStatus;
use Nabilet\Tests\Support\TestCase;

/**
 * Чистая часть self-update: формат подписи и правила переходов.
 *
 * Эти правила проверяются без Laravel и БД — ровно поэтому они и вынесены в
 * Domain. Ошибка в канонической строке ломает все ранее подписанные релизы,
 * а ошибка в переходах позволяет тику применить один шаг дважды.
 */
final class UpdateDomainTest extends TestCase
{
    /** @return array<string, mixed> */
    private function payload(): array
    {
        return [
            'version' => '1.17.0',
            'released_at' => '2026-11-25T12:00:00Z',
            'channel' => 'stable',
            'artifact' => 'nabilet-hosting-v1.17.0.zip',
            'sha256' => str_repeat('a', 64),
            'size_bytes' => 17406336,
            'php' => [
                'min' => '8.3.0',
                'max_exclusive' => '9.0.0',
                'extensions' => ['zip', 'pdo', 'openssl'],
            ],
            'from_versions' => ['1.16.0'],
            'migrations' => 2,
            'signature' => 'c2lnbmF0dXJl',
        ];
    }

    public function testCanonicalStringMatchesReleaseBuilderOrder(): void
    {
        $manifest = ReleaseManifest::fromArray($this->payload());

        $expected = implode("\n", [
            'NABILET-UPDATE-V1',
            'schema=1',
            'version=1.17.0',
            'released_at=2026-11-25T12:00:00Z',
            'channel=stable',
            'artifact=nabilet-hosting-v1.17.0.zip',
            'sha256=' . str_repeat('a', 64),
            'size_bytes=17406336',
            'php_min=8.3.0',
            'php_max=9.0.0',
            // Сборщик сортирует расширения, и домен обязан делать то же самое.
            'extensions=openssl,pdo,zip',
            'from_versions=1.16.0',
            'migrations=2',
        ]);

        $this->assertSame($expected, $manifest->canonical());
    }

    public function testDowngradeAndUnknownVersionAreRejected(): void
    {
        $manifest = ReleaseManifest::fromArray($this->payload());

        $this->assertTrue($manifest->appliesTo('1.16.0'));
        $this->assertFalse($manifest->appliesTo('1.17.0'));
        $this->assertFalse($manifest->appliesTo('1.18.0'));
        $this->assertFalse($manifest->appliesTo('1.15.0'));
    }

    public function testEmptyFromVersionsAllowsAnyOlderVersionButNotDowngrade(): void
    {
        $payload = $this->payload();
        $payload['from_versions'] = [];
        $manifest = ReleaseManifest::fromArray($payload);

        $this->assertTrue($manifest->appliesTo('1.0.0'));
        $this->assertFalse($manifest->appliesTo('1.17.0'));
    }

    public function testMalformedChecksumIsRejected(): void
    {
        $payload = $this->payload();
        $payload['sha256'] = '../etc/passwd';

        $thrown = false;
        try {
            ReleaseManifest::fromArray($payload);
        } catch (\InvalidArgumentException) {
            $thrown = true;
        }

        $this->assertTrue($thrown);
    }

    /** @return array<string, mixed> */
    private function embeddedPayload(): array
    {
        return [
            'schema' => 2,
            'version' => '1.18.0',
            'released_at' => '2026-12-11T10:00:00Z',
            'channel' => 'stable',
            'php' => [
                'min' => '8.3.0',
                'max_exclusive' => '9.0.0',
                'extensions' => ['zip', 'openssl'],
            ],
            'from_versions' => [],
            'migrations' => 4,
            'commit_sha' => 'ABCDEF0123456789',
            'description' => "Что изменилось\r\nв обновлении",
            // Специально не отсортировано: подпись обязана не зависеть от порядка.
            'files' => [
                'vendor/autoload.php' => str_repeat('c', 64),
                'app/Modules/Demo/New.php' => str_repeat('d', 64),
            ],
        ];
    }

    public function testSchemaTwoCanonicalBytesAreDeterministicAndSorted(): void
    {
        $manifest = ReleaseManifest::fromArray($this->embeddedPayload());

        $sorted = [
            'app/Modules/Demo/New.php' => str_repeat('d', 64),
            'vendor/autoload.php' => str_repeat('c', 64),
        ];
        $digest = hash('sha256', "app/Modules/Demo/New.php\0" . str_repeat('d', 64) . "\n"
            . "vendor/autoload.php\0" . str_repeat('c', 64) . "\n");

        $expected = implode("\n", [
            'NABILET-UPDATE-V2',
            'schema=2',
            'version=1.18.0',
            'released_at=2026-12-11T10:00:00Z',
            'channel=stable',
            'php_min=8.3.0',
            'php_max=9.0.0',
            'extensions=openssl,zip',
            'from_versions=',
            'migrations=4',
            'files_digest=' . $digest,
            'changes_sha256=' . hash('sha256', "Что изменилось\r\nв обновлении"),
        ]);

        $this->assertSame($expected, $manifest->canonical());
        $this->assertSame($digest, $manifest->filesDigest());
        $this->assertSame($sorted, $manifest->files, 'Карта файлов хранится в стабильном порядке');
        $this->assertTrue($manifest->hasFiles());
        $this->assertSame(str_repeat('c', 64), $manifest->fileHash('vendor/autoload.php'));
        $this->assertNull($manifest->fileHash('not/in/manifest.php'));
        // commit_sha не входит в подписываемые байты, но сохраняется для сверки.
        $this->assertSame('abcdef0123456789', $manifest->commit);
    }

    public function testSchemaTwoRejectsManifestAndUnsafeFilePaths(): void
    {
        $payload = $this->embeddedPayload();
        $payload['files']['manifest.json'] = str_repeat('e', 64);
        $this->assertThrows(\InvalidArgumentException::class, static fn () => ReleaseManifest::fromArray($payload));

        $payload = $this->embeddedPayload();
        $payload['files']['../etc/passwd'] = str_repeat('e', 64);
        $this->assertThrows(\InvalidArgumentException::class, static fn () => ReleaseManifest::fromArray($payload));

        $payload = $this->embeddedPayload();
        $payload['files']['app/x.php'] = 'not-a-hash';
        $this->assertThrows(\InvalidArgumentException::class, static fn () => ReleaseManifest::fromArray($payload));

        $payload = $this->embeddedPayload();
        $payload['files'] = [];
        $this->assertThrows(\InvalidArgumentException::class, static fn () => ReleaseManifest::fromArray($payload));
    }

    public function testRecoveryRequiredIsTerminalAndReachableFromFailedRollbackStates(): void
    {
        $this->assertTrue(UpdateStatus::canTransition(UpdateStatus::APPLYING, UpdateStatus::RECOVERY_REQUIRED));
        $this->assertTrue(UpdateStatus::canTransition(UpdateStatus::ROLLING_BACK, UpdateStatus::RECOVERY_REQUIRED));
        $this->assertTrue(UpdateStatus::canTransition(UpdateStatus::FAILED_AFTER_SWAP, UpdateStatus::RECOVERY_REQUIRED));
        $this->assertTrue(UpdateStatus::isTerminal(UpdateStatus::RECOVERY_REQUIRED));
        // Автоматический повторный тик не должен «выехать» из ручного состояния.
        $this->assertFalse(UpdateStatus::canTransition(UpdateStatus::RECOVERY_REQUIRED, UpdateStatus::DONE));
        $this->assertFalse(UpdateStatus::isActive(UpdateStatus::RECOVERY_REQUIRED));
    }

    public function testStateMachineAllowsOnlyDeclaredTransitions(): void
    {
        $this->assertTrue(UpdateStatus::canTransition(UpdateStatus::PREPARING, UpdateStatus::READY));
        $this->assertTrue(UpdateStatus::canTransition(UpdateStatus::READY, UpdateStatus::APPLYING));
        $this->assertTrue(UpdateStatus::canTransition(UpdateStatus::APPLYING, UpdateStatus::MIGRATING));
        $this->assertTrue(UpdateStatus::canTransition(UpdateStatus::MIGRATING, UpdateStatus::VERIFYING));
        $this->assertTrue(UpdateStatus::canTransition(UpdateStatus::VERIFYING, UpdateStatus::DONE));
        $this->assertTrue(UpdateStatus::canTransition(UpdateStatus::DONE, UpdateStatus::ROLLING_BACK));

        // Повтор тика не может «перепрыгнуть» шаг или обратить обновление вспять.
        $this->assertFalse(UpdateStatus::canTransition(UpdateStatus::READY, UpdateStatus::MIGRATING));
        $this->assertFalse(UpdateStatus::canTransition(UpdateStatus::DONE, UpdateStatus::PREPARING));
        $this->assertFalse(UpdateStatus::canTransition(UpdateStatus::ROLLED_BACK, UpdateStatus::DONE));
        $this->assertTrue(UpdateStatus::isActive(UpdateStatus::APPLYING));
        $this->assertFalse(UpdateStatus::isActive(UpdateStatus::DONE));
    }
}
