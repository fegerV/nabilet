<?php

declare(strict_types=1);

namespace Nabilet\Tests\Unit;

use Nabilet\Modules\Updater\Domain\DownloadPlan;
use Nabilet\Modules\Updater\Domain\MigrationState;
use Nabilet\Modules\Updater\Domain\PullDecision;
use Nabilet\Modules\Updater\Domain\ReleaseManifest;
use Nabilet\Modules\Updater\Domain\SpaceRequirement;
use Nabilet\Tests\Support\TestCase;

/**
 * HTTPS Pull Deploy: решение о подтягивании обновления и его опоры.
 *
 * Всё, что здесь проверяется, — чистый домен: ни сети, ни файловой системы,
 * ни БД, ни vendor/. Именно поэтому сценарии из требований к Pull Deploy
 * (прерванное скачивание, неверная подпись, нехватка места, параллельный
 * запуск, упавшие миграции, недоступный GitHub, повторное применение той же
 * сборки) доказуемы в песочнице без Composer и без MySQL.
 *
 * Правило «одно решение — один владелец» проверяется косвенно: `PullDecision`
 * сам различает повтор/откат/чужую базовую версию, а не делегирует это
 * вызывающему, поэтому у CLI-команды нет возможности ошибиться в трактовке.
 */
final class PullDeployDomainTest extends TestCase
{
    private const BASE = '1.17.17';

    private const COMMIT_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const COMMIT_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    /** @return array<string, mixed> */
    private function devPayload(int $buildNumber, string $commit = self::COMMIT_B): array
    {
        return [
            'version' => self::BASE,
            'base_version' => self::BASE,
            'released_at' => '2026-12-23T12:00:00Z',
            'channel' => ReleaseManifest::CHANNEL_STAGING,
            'artifact' => 'nabilet-update-safe-' . self::BASE . '-staging-b' . $buildNumber . '.zip',
            'sha256' => str_repeat('c', 64),
            'size_bytes' => 20 * 1024 * 1024,
            'php' => [
                'min' => '8.3.0',
                'max_exclusive' => '9.0.0',
                'extensions' => ['openssl', 'zip', 'pdo'],
            ],
            // Пустой список: staging-сборка применяется к своей базовой версии
            // продукта, а не к списку «с каких версий можно обновиться».
            'from_versions' => [],
            'migrations' => 0,
            'commit_sha' => $commit,
            'build_number' => $buildNumber,
            'signature' => 'c2lnbmF0dXJl',
        ];
    }

    private function manifest(int $buildNumber, string $commit = self::COMMIT_B): ReleaseManifest
    {
        return ReleaseManifest::fromArray($this->devPayload($buildNumber, $commit));
    }

    /**
     * Контекст «всё хорошо»: staging-окружение, канал staging, подтяжка
     * включена, подпись и платформа в порядке, хостинг готов.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function context(array $overrides = []): array
    {
        return $overrides + [
            'environment' => 'staging',
            'channel' => ReleaseManifest::CHANNEL_STAGING,
            'pull_enabled' => true,
            'paused' => false,
            'lock_busy' => false,
            'active_update' => false,
            'feed_error' => '',
            'signature_ok' => true,
            'platform_ok' => true,
            'dry_run' => false,
            'manifest' => $this->manifest(102),
            'installed' => [
                'version' => self::BASE,
                'build_number' => 101,
                'channel' => ReleaseManifest::CHANNEL_STAGING,
                'commit' => self::COMMIT_A,
            ],
            'readiness_problems' => [],
        ];
    }

    // ── Применение ───────────────────────────────────────────────────────────

    public function testApplicableSignedBuildIsQueued(): void
    {
        $decision = PullDecision::decide($this->context());

        $this->assertSame(PullDecision::ACTION_APPLY, $decision->action);
        $this->assertSame(PullDecision::CODE_APPLY, $decision->code);
        $this->assertStringContainsString('#102', $decision->message);
    }

    public function testFirstStagingBuildOverStableInstallIsApplicable(): void
    {
        $decision = PullDecision::decide($this->context([
            'manifest' => $this->manifest(1),
            'installed' => [
                'version' => self::BASE,
                'build_number' => 0,
                'channel' => ReleaseManifest::CHANNEL_STABLE,
                'commit' => self::COMMIT_A,
            ],
        ]));

        $this->assertSame(PullDecision::ACTION_APPLY, $decision->action);
    }

    // ── Запреты, которые нельзя обойти конфигурацией ─────────────────────────

    public function testDevelopmentBuildIsRefusedOnProductionBeforeAnythingElse(): void
    {
        // Даже при недоступной ленте и выключенной подтяжке production обязан
        // получить отказ: порядок проверок — от жёстких запретов к мягким.
        $decision = PullDecision::decide($this->context([
            'environment' => 'production',
            'pull_enabled' => false,
            'feed_error' => 'github недоступен',
        ]));

        $this->assertSame(PullDecision::ACTION_REFUSE, $decision->action);
        $this->assertSame(PullDecision::CODE_PRODUCTION_REFUSED, $decision->code);
    }

    public function testProductionWithStableChannelButDevelopmentManifestIsRefused(): void
    {
        // Ошибочная конфигурация канала не должна приводить к установке
        // development-сборки: запрет смотрит и на манифест, а не только на канал.
        $decision = PullDecision::decide($this->context([
            'environment' => 'production',
            'channel' => ReleaseManifest::CHANNEL_STABLE,
        ]));

        $this->assertSame(PullDecision::ACTION_REFUSE, $decision->action);
        $this->assertSame(PullDecision::CODE_PRODUCTION_REFUSED, $decision->code);
    }

    public function testInvalidSignatureIsRefused(): void
    {
        $decision = PullDecision::decide($this->context(['signature_ok' => false]));

        $this->assertSame(PullDecision::ACTION_REFUSE, $decision->action);
        $this->assertSame(PullDecision::CODE_SIGNATURE_INVALID, $decision->code);
    }

    public function testChannelMismatchIsRefused(): void
    {
        $decision = PullDecision::decide($this->context([
            'channel' => ReleaseManifest::CHANNEL_STABLE,
        ]));

        $this->assertSame(PullDecision::ACTION_REFUSE, $decision->action);
        $this->assertSame(PullDecision::CODE_CHANNEL_MISMATCH, $decision->code);
    }

    public function testIncompatiblePlatformIsRefused(): void
    {
        $decision = PullDecision::decide($this->context(['platform_ok' => false]));

        $this->assertSame(PullDecision::ACTION_REFUSE, $decision->action);
        $this->assertSame(PullDecision::CODE_INCOMPATIBLE, $decision->code);
    }

    public function testMissingManifestIsRefused(): void
    {
        $decision = PullDecision::decide($this->context(['manifest' => null]));

        $this->assertSame(PullDecision::ACTION_REFUSE, $decision->action);
        $this->assertSame(PullDecision::CODE_MANIFEST_MISSING, $decision->code);
    }

    // ── GitHub недоступен ────────────────────────────────────────────────────

    public function testUnavailableFeedIsRefusedNotSkipped(): void
    {
        // Недоступность ленты — не «нечего обновлять»: мониторинг обязан увидеть
        // ненулевой код выхода, иначе сломанный канал выглядит как «актуально».
        $decision = PullDecision::decide($this->context([
            'manifest' => null,
            'feed_error' => 'Сервер обновлений недоступен.',
        ]));

        $this->assertSame(PullDecision::ACTION_REFUSE, $decision->action);
        $this->assertSame(PullDecision::CODE_FEED_UNAVAILABLE, $decision->code);
        $this->assertStringContainsString('недоступен', $decision->message);
    }

    // ── Параллельный запуск и пауза ──────────────────────────────────────────

    public function testParallelRunIsSkippedNotFailed(): void
    {
        $busy = PullDecision::decide($this->context(['lock_busy' => true]));
        $this->assertSame(PullDecision::ACTION_SKIP, $busy->action);
        $this->assertSame(PullDecision::CODE_LOCK_BUSY, $busy->code);

        $active = PullDecision::decide($this->context(['active_update' => true]));
        $this->assertSame(PullDecision::ACTION_SKIP, $active->action);
        $this->assertSame(PullDecision::CODE_UPDATE_ACTIVE, $active->code);
    }

    public function testStartConflictRaceIsSkippedWithItsOwnCode(): void
    {
        // Гонка после решения: лок/активное обновление появились до `start()`.
        // Оба случая — штатный skip с кодом выхода 0, а не PULL_START_FAILED.
        $busy = PullDecision::fromStartConflict('lock_busy');
        $this->assertNotNull($busy);
        $this->assertSame(PullDecision::ACTION_SKIP, $busy->action);
        $this->assertSame(PullDecision::CODE_LOCK_BUSY, $busy->code);

        $active = PullDecision::fromStartConflict('active_update');
        $this->assertNotNull($active);
        $this->assertSame(PullDecision::ACTION_SKIP, $active->action);
        $this->assertSame(PullDecision::CODE_UPDATE_ACTIVE, $active->code);

        // Неизвестная причина не маскируется под параллельный запуск.
        $this->assertNull(PullDecision::fromStartConflict(''));
        $this->assertNull(PullDecision::fromStartConflict('unexpected'));
    }

    public function testPausedAndDisabledPullDoNothing(): void
    {
        $paused = PullDecision::decide($this->context(['paused' => true]));
        $this->assertSame(PullDecision::ACTION_SKIP, $paused->action);
        $this->assertSame(PullDecision::CODE_PAUSED, $paused->code);

        $disabled = PullDecision::decide($this->context(['pull_enabled' => false]));
        $this->assertSame(PullDecision::ACTION_SKIP, $disabled->action);
        $this->assertSame(PullDecision::CODE_PULL_DISABLED, $disabled->code);
    }

    // ── Повтор, откат, чужая базовая версия ──────────────────────────────────

    public function testRepeatedApplicationOfTheSameBuildIsSkipped(): void
    {
        $decision = PullDecision::decide($this->context([
            'manifest' => $this->manifest(101, self::COMMIT_A),
            'installed' => [
                'version' => self::BASE,
                'build_number' => 101,
                'channel' => ReleaseManifest::CHANNEL_STAGING,
                'commit' => self::COMMIT_A,
            ],
        ]));

        $this->assertSame(PullDecision::ACTION_SKIP, $decision->action);
        $this->assertSame(PullDecision::CODE_ALREADY_INSTALLED, $decision->code);
    }

    public function testRollbackToOlderBuildIsSkipped(): void
    {
        $decision = PullDecision::decide($this->context([
            'manifest' => $this->manifest(100),
        ]));

        $this->assertSame(PullDecision::ACTION_SKIP, $decision->action);
        $this->assertSame(PullDecision::CODE_ROLLBACK_REFUSED, $decision->code);
    }

    public function testBuildOfAnotherProductVersionIsSkipped(): void
    {
        $decision = PullDecision::decide($this->context([
            'installed' => [
                'version' => '1.17.16',
                'build_number' => 50,
                'channel' => ReleaseManifest::CHANNEL_STAGING,
                'commit' => self::COMMIT_A,
            ],
        ]));

        $this->assertSame(PullDecision::ACTION_SKIP, $decision->action);
        $this->assertSame(PullDecision::CODE_BASE_VERSION_MISMATCH, $decision->code);
    }

    public function testSameCommitWithHigherBuildNumberIsNotApplicable(): void
    {
        // Дополнительный барьер против «пересборки того же коммита под новым
        // номером»: подпись связывает сборку с коммитом, и повтор запрещён.
        $decision = PullDecision::decide($this->context([
            'manifest' => $this->manifest(102, self::COMMIT_A),
        ]));

        $this->assertSame(PullDecision::ACTION_SKIP, $decision->action);
        $this->assertSame(PullDecision::CODE_NOT_APPLICABLE, $decision->code);
    }

    // ── Готовность хостинга и dry-run ────────────────────────────────────────

    public function testInsufficientSpaceBlocksUpdate(): void
    {
        $decision = PullDecision::decide($this->context([
            'readiness_problems' => [SpaceRequirement::describe(20 * 1024 * 1024)],
        ]));

        $this->assertSame(PullDecision::ACTION_REFUSE, $decision->action);
        $this->assertSame(PullDecision::CODE_READINESS_FAILED, $decision->code);
    }

    public function testDryRunNeverAppliesButReportsReadiness(): void
    {
        $decision = PullDecision::decide($this->context(['dry_run' => true]));

        $this->assertSame(PullDecision::ACTION_SKIP, $decision->action);
        $this->assertSame(PullDecision::CODE_DRY_RUN_READY, $decision->code);
        $this->assertStringContainsString('#102', $decision->message);
    }

    public function testDryRunStillRefusesBrokenSignature(): void
    {
        // Диагностический режим не должен превращаться в «всё хорошо»: он
        // отличается только тем, что ничего не меняет.
        $decision = PullDecision::decide($this->context([
            'dry_run' => true,
            'signature_ok' => false,
        ]));

        $this->assertSame(PullDecision::ACTION_REFUSE, $decision->action);
        $this->assertSame(PullDecision::CODE_SIGNATURE_INVALID, $decision->code);
    }

    // ── Прерванное скачивание ────────────────────────────────────────────────

    public function testInterruptedDownloadIsResumedFromPartialSize(): void
    {
        $plan = DownloadPlan::decide(1000, 400, 5000);

        $this->assertSame(DownloadPlan::ACTION_RESUME, $plan->action);
        $this->assertSame(400, $plan->resumeFrom);
        $this->assertTrue($plan->shouldResume());
        $this->assertFalse($plan->shouldDiscardPartial());
    }

    public function testFreshDownloadStartsFromZero(): void
    {
        $plan = DownloadPlan::decide(1000, 0, 5000);

        $this->assertSame(DownloadPlan::ACTION_START, $plan->action);
        $this->assertSame(0, $plan->resumeFrom);
        $this->assertFalse($plan->shouldResume());
    }

    public function testUnusablePartialFileIsDiscarded(): void
    {
        // «Почти полный» файл доверять нельзя: хэш всё равно проверяется после,
        // но склеивать неизвестно что с докачкой нельзя.
        foreach ([1000, 1500] as $partial) {
            $plan = DownloadPlan::decide(1000, $partial, 5000);
            $this->assertSame(DownloadPlan::ACTION_DISCARD, $plan->action);
            $this->assertTrue($plan->shouldDiscardPartial());
        }

        // Неизвестный ожидаемый размер — частичный файл не переиспользуется.
        $unknown = DownloadPlan::decide(0, 400, 5000);
        $this->assertSame(DownloadPlan::ACTION_DISCARD, $unknown->action);
    }

    public function testOversizedArchiveIsRejected(): void
    {
        $expected = DownloadPlan::decide(6000, 0, 5000);
        $this->assertSame(DownloadPlan::ACTION_REJECT, $expected->action);
        $this->assertTrue($expected->shouldDiscardPartial());

        $partial = DownloadPlan::decide(1000, 6000, 5000);
        $this->assertSame(DownloadPlan::ACTION_REJECT, $partial->action);
    }

    // ── Место на диске ───────────────────────────────────────────────────────

    public function testSpaceRequirementOwnsTheTripleRule(): void
    {
        $archive = 10 * 1024 * 1024;

        $this->assertSame($archive * 3, SpaceRequirement::requiredBytes($archive));
        $this->assertTrue(SpaceRequirement::isEnough($archive * 3, $archive));
        $this->assertFalse(SpaceRequirement::isEnough($archive * 3 - 1, $archive));
        $this->assertSame(0, SpaceRequirement::requiredBytes(-5));
        $this->assertStringContainsString('МБ', SpaceRequirement::describe($archive));
    }

    // ── Миграции и откат ─────────────────────────────────────────────────────

    public function testMigrationStatesControlRollbackAndVerification(): void
    {
        $this->assertNull(MigrationState::fromJournalStatus('pending'));
        $this->assertSame(MigrationState::STARTED, MigrationState::fromJournalStatus('started'));
        $this->assertSame(MigrationState::PARTIAL, MigrationState::fromJournalStatus('partial'));
        $this->assertSame(MigrationState::COMPLETED, MigrationState::fromJournalStatus('done'));
        $this->assertSame(MigrationState::COMPLETED, MigrationState::fromJournalStatus('completed'));
        $this->assertSame(MigrationState::UNCERTAIN, MigrationState::fromJournalStatus('uncertain'));
        $this->assertNull(MigrationState::fromJournalStatus('что-то ещё'));

        // Откат файлов безопасен только пока миграции не начались: DDL в MySQL
        // не транзакционен, и после него код окажется несовместим со схемой.
        $this->assertTrue(MigrationState::allowsFilesRollback(MigrationState::NOT_STARTED));
        foreach ([MigrationState::STARTED, MigrationState::PARTIAL, MigrationState::COMPLETED, MigrationState::UNCERTAIN] as $state) {
            $this->assertFalse(MigrationState::allowsFilesRollback($state), $state);
        }

        // Проверка после подмены файлов блокируется при неопределённом состоянии.
        $this->assertTrue(MigrationState::blocksVerification(MigrationState::STARTED));
        $this->assertTrue(MigrationState::blocksVerification(MigrationState::PARTIAL));
        $this->assertTrue(MigrationState::blocksVerification(MigrationState::UNCERTAIN));
        $this->assertFalse(MigrationState::blocksVerification(MigrationState::NOT_STARTED));
        $this->assertFalse(MigrationState::blocksVerification(MigrationState::COMPLETED));
    }

    public function testFailedMigrationStateIsUncertainAndBlocksVerification(): void
    {
        // Именно этот сценарий описан в требованиях: миграция упала — состояние
        // нельзя назвать ни «применено», ни «не применялось».
        $state = MigrationState::fromJournalStatus('uncertain');

        $this->assertSame(MigrationState::UNCERTAIN, $state);
        $this->assertFalse(MigrationState::allowsFilesRollback((string) $state));
        $this->assertTrue(MigrationState::blocksVerification((string) $state));
    }
}
