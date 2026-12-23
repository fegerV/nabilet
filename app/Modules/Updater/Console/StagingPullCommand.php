<?php

declare(strict_types=1);

namespace Nabilet\Modules\Updater\Console;

use Illuminate\Console\Command;
use Nabilet\Core\Errors\AppError;
use Nabilet\Core\Errors\ConflictError;
use Nabilet\Modules\System\Services\InstalledRelease;
use Nabilet\Modules\Updater\Domain\PullDecision;
use Nabilet\Modules\Updater\Domain\ReleaseManifest;
use Nabilet\Modules\Updater\Domain\UpdateStatus;
use Nabilet\Modules\Updater\Models\SystemUpdate;
use Nabilet\Modules\Updater\Services\HostingReadiness;
use Nabilet\Modules\Updater\Services\ManifestVerifier;
use Nabilet\Modules\Updater\Services\PullState;
use Nabilet\Modules\Updater\Services\UpdateFeed;
use Nabilet\Modules\Updater\Services\UpdateOrchestrator;
use Nabilet\Modules\Updater\Services\UpdateStorage;

/**
 * HTTPS Pull Deploy: проверить канал обновлений и поставить подписанное
 * обновление в очередь конечного автомата — без входящего SSH и без публичных
 * эндпоинтов, исполняющих команды.
 *
 * Команда НЕ дублирует обновление: она лишь решает «применять ли» (чистый
 * `PullDecision`) и вызывает тот же `UpdateOrchestrator::start()`, что и
 * админка. Скачивание, проверка подписи архива, бэкап, подмена файлов,
 * миграции, проверка и откат выполняет `nabilet:update:tick` отдельными
 * процессами — поэтому команда укладывается в лимит времени виртуального
 * хостинга.
 *
 * Коды выхода: 0 — применено или пропущено (нечего делать/занято/пауза),
 * 1 — отказ (небезопасно/не готово), чтобы мониторинг это увидел.
 */
final class StagingPullCommand extends Command
{
    /** @var string */
    protected $signature = 'nabilet:update:pull
        {--dry-run : Проверить готовность хостинга и применимость, ничего не меняя}
        {--check-only : Проверить только ленту и применимость (без проверок хостинга)}
        {--json : Вывести результат в JSON}';

    /** @var string */
    protected $description = 'Проверить канал обновлений по HTTPS и поставить подписанное обновление в очередь';

    public function handle(
        UpdateFeed $feed,
        ManifestVerifier $verifier,
        InstalledRelease $installedRelease,
        HostingReadiness $readiness,
        PullState $pullState,
        UpdateStorage $storage,
        UpdateOrchestrator $orchestrator,
    ): int {
        $dryRun = (bool) $this->option('dry-run');
        $checkOnly = (bool) $this->option('check-only');
        $diagnostic = $dryRun || $checkOnly;

        $lock = $this->acquirePullLock($storage);
        if ($lock === null) {
            return $this->finish(PullDecision::decide([
                'environment' => (string) config('app.env', 'production'),
                'channel' => (string) config('updates.channel', 'stable'),
                'pull_enabled' => true,
                'paused' => false,
                'lock_busy' => true,
            ]), null, []);
        }

        try {
            $manifest = null;
            $feedError = '';
            $signatureOk = false;
            $platformOk = true;

            try {
                $manifest = $feed->fetch();
                $verifier->verifySignature($manifest);
                $signatureOk = true;
            } catch (AppError $e) {
                $feedError = $e->errorCode === 'UPDATE_SIGNATURE_INVALID' || $e->errorCode === 'UPDATE_SIGNATURE_MISSING'
                    ? ''
                    : $e->getMessage();
                if ($feedError === '') {
                    $signatureOk = false;
                }
            } catch (\Throwable $e) {
                report($e);
                $feedError = 'не удалось получить манифест: ' . mb_substr($e->getMessage(), 0, 200);
            }

            if ($manifest !== null && $signatureOk) {
                try {
                    $verifier->verifyPlatform($manifest);
                } catch (AppError) {
                    $platformOk = false;
                }
            }

            // Предварительное решение без проверок хостинга: тяжёлую пробу
            // квоты (запись требуемого объёма) выполняем только для реального
            // кандидата на установку, а не на каждом пятиминутном кроне, когда
            // обновление уже идёт, подтяжка выключена или лента недоступна.
            $decisionContext = [
                'environment' => (string) config('app.env', 'production'),
                'channel' => (string) config('updates.channel', 'stable'),
                // Диагностические режимы работают и на паузе/при выключенной
                // подтяжке: оператор должен видеть готовность, ничего не меняя.
                'pull_enabled' => $diagnostic || (bool) config('updates.pull_enabled', false),
                'paused' => ! $diagnostic && $pullState->paused(),
                'lock_busy' => false,
                'active_update' => SystemUpdate::query()->whereIn('status', UpdateStatus::ACTIVE)->exists(),
                'feed_error' => $feedError,
                'signature_ok' => $signatureOk,
                'platform_ok' => $platformOk,
                'dry_run' => $diagnostic,
                'manifest' => $manifest,
                'installed' => $installedRelease->identity(),
                'readiness_problems' => [],
            ];
            $decision = PullDecision::decide($decisionContext);

            $readinessReport = [];
            $readinessProblems = [];
            $candidate = $decision->action === PullDecision::ACTION_APPLY
                || ($diagnostic && $decision->code === PullDecision::CODE_DRY_RUN_READY);
            if (! $checkOnly && $candidate) {
                $readinessReport = $readiness->check($manifest);
                foreach ($readinessReport['problems'] as $problem) {
                    $readinessProblems[] = (string) $problem;
                }
                if ($readinessProblems !== []) {
                    $decision = PullDecision::decide(
                        ['readiness_problems' => $readinessProblems] + $decisionContext,
                    );
                }
            }

            $updateId = null;
            if ($decision->action === PullDecision::ACTION_APPLY && $manifest instanceof ReleaseManifest) {
                try {
                    $update = $orchestrator->start([
                        'version' => $manifest->version,
                        'source' => SystemUpdate::SOURCE_FEED,
                    ], 0);
                    $updateId = (int) $update->id;
                } catch (ConflictError $e) {
                    // Гонка между решением и `start()`: другой процесс занял
                    // глобальный лок или успел создать активное обновление.
                    // Это штатный `skip`, а не `PULL_START_FAILED`: иначе кроны
                    // каждые 5 минут загораживали бы друг друга ошибкой.
                    $conflict = $e->errorCode === 'UPDATE_IN_PROGRESS'
                        ? PullDecision::fromStartConflict((string) ($e->context['reason'] ?? ''))
                        : null;
                    if ($conflict !== null) {
                        return $this->finish($conflict, $manifest, $readinessReport);
                    }

                    report($e);

                    return $this->finish(PullDecision::refuse(
                        'PULL_START_FAILED',
                        'Не удалось поставить обновление в очередь: ' . mb_substr($e->getMessage(), 0, 300),
                    ), $manifest, $readinessReport);
                } catch (\Throwable $e) {
                    report($e);

                    return $this->finish(PullDecision::refuse(
                        'PULL_START_FAILED',
                        'Не удалось поставить обновление в очередь: ' . mb_substr($e->getMessage(), 0, 300),
                    ), $manifest, $readinessReport);
                }
            }

            return $this->finish($decision, $manifest, $readinessReport, $updateId);
        } finally {
            $this->releasePullLock($lock);
        }
    }

    /**
     * Собственная блокировка pull-запуска: глобальный лок обновления нельзя
     * держать снаружи `UpdateOrchestrator::start()` (он не реентрантен).
     *
     * @return resource|null
     */
    private function acquirePullLock(UpdateStorage $storage)
    {
        $path = $storage->root() . '/pull.lock';
        $dir = dirname($path);
        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            return null;
        }
        $handle = @fopen($path, 'c+b');
        if ($handle === false) {
            return null;
        }
        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return null;
        }

        return $handle;
    }

    /** @param resource|null $handle */
    private function releasePullLock($handle): void
    {
        if (is_resource($handle)) {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * @param array<string, mixed> $readiness
     */
    private function finish(PullDecision $decision, ?ReleaseManifest $manifest, array $readiness, ?int $updateId = null): int
    {
        $payload = [
            'command' => 'nabilet:update:pull',
            'action' => $decision->action,
            'code' => $decision->code,
            'message' => $decision->message,
            'checked_at' => now()->toIso8601String(),
            'channel' => (string) config('updates.channel', 'stable'),
            'installed' => app(InstalledRelease::class)->identity(),
            'available' => $manifest?->toArray(),
            'update_id' => $updateId,
            'readiness' => $readiness === [] ? null : [
                'ok' => (bool) ($readiness['ok'] ?? false),
                'problems' => $readiness['problems'] ?? [],
                'warnings' => $readiness['warnings'] ?? [],
            ],
        ];

        if ((bool) $this->option('json')) {
            // Этот вывод НЕ подписывается, поэтому канонизация подписываемых
            // байтов здесь не нужна: берём пару «не падать на ошибке + читаемая
            // кириллица», а не флаги владельца подписи.
            $this->line((string) json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        } else {
            $this->line(sprintf('[%s] %s (%s)', strtoupper($decision->action), $decision->message, $decision->code));
            foreach (($readiness['warnings'] ?? []) as $warning) {
                $this->warn('warning: ' . (string) $warning);
            }
            if ($updateId !== null) {
                $this->info('Обновление #' . $updateId . ' поставлено в очередь: шаги выполняет nabilet:update:tick.');
            }
        }

        return $decision->action === PullDecision::ACTION_REFUSE ? self::FAILURE : self::SUCCESS;
    }
}
