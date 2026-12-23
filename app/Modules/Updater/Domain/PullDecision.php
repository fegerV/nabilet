<?php

declare(strict_types=1);

namespace Nabilet\Modules\Updater\Domain;

/**
 * Решение одного запуска pull-обновления (HTTPS Pull Deploy, без входящего SSH).
 *
 * Чистый домен: никаких Illuminate, сети, БД и файлов. Всё, что нужно для
 * решения, передаётся снаружи одним массивом — поэтому каждая ветка проверяется
 * обычным unit-тестом без vendor/ и без MySQL.
 *
 * Три действия:
 *   - `apply`  — поставить обновление в очередь конечного автомата;
 *   - `skip`   — ничего не делать (нечего обновлять, занято, на паузе, dry-run);
 *   - `refuse` — обновление запрещено/небезопасно; вызывающий обязан завершиться
 *                с ошибкой, чтобы мониторинг и журнал это увидели.
 *
 * Порядок проверок — от «жёстких» запретов к «мягким» причинам не делать.
 */
final class PullDecision
{
    public const ACTION_APPLY = 'apply';

    public const ACTION_SKIP = 'skip';

    public const ACTION_REFUSE = 'refuse';

    public const CODE_PULL_DISABLED = 'PULL_DISABLED';

    public const CODE_PAUSED = 'PULL_PAUSED';

    public const CODE_PRODUCTION_REFUSED = 'PULL_PRODUCTION_REFUSED';

    public const CODE_LOCK_BUSY = 'PULL_LOCK_BUSY';

    public const CODE_UPDATE_ACTIVE = 'PULL_UPDATE_ACTIVE';

    public const CODE_FEED_UNAVAILABLE = 'PULL_FEED_UNAVAILABLE';

    public const CODE_MANIFEST_MISSING = 'PULL_MANIFEST_MISSING';

    public const CODE_SIGNATURE_INVALID = 'PULL_SIGNATURE_INVALID';

    public const CODE_CHANNEL_MISMATCH = 'PULL_CHANNEL_MISMATCH';

    public const CODE_INCOMPATIBLE = 'PULL_MANIFEST_INCOMPATIBLE';

    public const CODE_ALREADY_INSTALLED = 'PULL_ALREADY_INSTALLED';

    public const CODE_ROLLBACK_REFUSED = 'PULL_ROLLBACK_REFUSED';

    public const CODE_BASE_VERSION_MISMATCH = 'PULL_BASE_VERSION_MISMATCH';

    public const CODE_NOT_APPLICABLE = 'PULL_NOT_APPLICABLE';

    public const CODE_READINESS_FAILED = 'PULL_READINESS_FAILED';

    public const CODE_DRY_RUN_READY = 'PULL_DRY_RUN_READY';

    public const CODE_APPLY = 'PULL_APPLY';

    private function __construct(
        public readonly string $action,
        public readonly string $code,
        public readonly string $message,
    ) {
    }

    /**
     * @param array{
     *   environment?: string,
     *   channel?: string,
     *   pull_enabled?: bool,
     *   paused?: bool,
     *   lock_busy?: bool,
     *   active_update?: bool,
     *   feed_error?: string|null,
     *   signature_ok?: bool,
     *   platform_ok?: bool,
     *   dry_run?: bool,
     *   manifest?: ReleaseManifest|null,
     *   installed?: array{version: string, build_number: int, channel: string, commit: string},
     *   readiness_problems?: list<string>
     * } $context
     */
    public static function decide(array $context): self
    {
        $environment = (string) ($context['environment'] ?? 'production');
        $channel = (string) ($context['channel'] ?? ReleaseManifest::CHANNEL_STABLE);
        $manifest = $context['manifest'] ?? null;
        $manifest = $manifest instanceof ReleaseManifest ? $manifest : null;

        // 1. Development-сборки на production запрещены безусловно — до сети и
        //    до любых проверок: даже ошибочная конфигурация канала не должна
        //    приводить к установке тестовой сборки на боевой сайт.
        if ($environment === 'production'
            && ($channel === ReleaseManifest::CHANNEL_STAGING
                || ($manifest !== null && $manifest->isDevelopment()))) {
            return self::refuse(
                self::CODE_PRODUCTION_REFUSED,
                'Установка development-сборок на production запрещена.',
            );
        }

        if (! (bool) ($context['pull_enabled'] ?? false)) {
            return self::skip(self::CODE_PULL_DISABLED, 'Автоматическая подтяжка обновлений выключена.');
        }

        if ((bool) ($context['paused'] ?? false)) {
            return self::skip(self::CODE_PAUSED, 'Автоматические обновления приостановлены администратором.');
        }

        // 2. Параллельный запуск: занятая блокировка или активное обновление —
        //    не ошибка, а повод подождать следующего запуска крона.
        if ((bool) ($context['lock_busy'] ?? false)) {
            return self::skip(self::CODE_LOCK_BUSY, 'Другой процесс уже работает с обновлением.');
        }
        if ((bool) ($context['active_update'] ?? false)) {
            return self::skip(self::CODE_UPDATE_ACTIVE, 'Обновление уже выполняется.');
        }

        $feedError = (string) ($context['feed_error'] ?? '');
        if ($feedError !== '') {
            return self::refuse(self::CODE_FEED_UNAVAILABLE, 'Сервер обновлений недоступен: ' . $feedError);
        }

        if ($manifest === null) {
            return self::refuse(self::CODE_MANIFEST_MISSING, 'Подписанный манифест обновления не получен.');
        }

        // 3. Подпись, канал и совместимость — до любых действий с архивом.
        if (! (bool) ($context['signature_ok'] ?? false)) {
            return self::refuse(self::CODE_SIGNATURE_INVALID, 'Подпись манифеста не прошла проверку.');
        }
        if (! hash_equals($channel, $manifest->channel)) {
            return self::refuse(
                self::CODE_CHANNEL_MISMATCH,
                sprintf('Манифест канала %s не подходит для канала сайта %s.', $manifest->channel, $channel),
            );
        }
        if (! (bool) ($context['platform_ok'] ?? true)) {
            return self::refuse(self::CODE_INCOMPATIBLE, 'Манифест не совместим с текущим хостингом (PHP/расширения).');
        }

        // 4. Применимость к установленной сборке: повтор и откат запрещены.
        $installed = $context['installed'] ?? ['version' => '', 'build_number' => 0, 'channel' => '', 'commit' => ''];
        if (! $manifest->appliesToBuild(
            (string) $installed['version'],
            (int) $installed['build_number'],
            (string) $installed['channel'],
            (string) $installed['commit'],
        )) {
            return self::notApplicable($manifest, $installed);
        }

        // 5. Готовность хостинга: место, права, возможность бэкапа.
        $problems = [];
        foreach (($context['readiness_problems'] ?? []) as $problem) {
            $problems[] = (string) $problem;
        }
        if ($problems !== []) {
            return self::refuse(self::CODE_READINESS_FAILED, 'Хостинг не готов к обновлению: ' . implode(' ', $problems));
        }

        if ((bool) ($context['dry_run'] ?? false)) {
            return self::skip(
                self::CODE_DRY_RUN_READY,
                sprintf('Dry-run: обновление до сборки #%d (%s) готово к установке.', $manifest->buildNumber, $manifest->commit),
            );
        }

        return new self(
            self::ACTION_APPLY,
            self::CODE_APPLY,
            sprintf('Обновление до сборки #%d (%s) ставится в очередь.', $manifest->buildNumber, $manifest->commit),
        );
    }

    /**
     * @param array{version: string, build_number: int, channel: string, commit: string} $installed
     */
    private static function notApplicable(ReleaseManifest $manifest, array $installed): self
    {
        if ($manifest->isDevelopment()) {
            if (! hash_equals($manifest->version, (string) $installed['version'])) {
                return self::skip(
                    self::CODE_BASE_VERSION_MISMATCH,
                    sprintf(
                        'Базовая версия продукта не совпадает: манифест %s, установлена %s.',
                        $manifest->version,
                        (string) $installed['version'],
                    ),
                );
            }
            if ($manifest->buildNumber === (int) $installed['build_number']) {
                return self::skip(
                    self::CODE_ALREADY_INSTALLED,
                    sprintf('Сборка #%d уже установлена — повторное применение запрещено.', $manifest->buildNumber),
                );
            }
            if ($manifest->buildNumber < (int) $installed['build_number']) {
                return self::skip(
                    self::CODE_ROLLBACK_REFUSED,
                    sprintf(
                        'Откат на более старую сборку запрещён: манифест #%d, установлена #%d.',
                        $manifest->buildNumber,
                        (int) $installed['build_number'],
                    ),
                );
            }
        }

        return self::skip(self::CODE_NOT_APPLICABLE, 'Доступных обновлений для установленной сборки нет.');
    }

    public static function skip(string $code, string $message): self
    {
        return new self(self::ACTION_SKIP, $code, $message);
    }

    public static function refuse(string $code, string $message): self
    {
        return new self(self::ACTION_REFUSE, $code, $message);
    }

    /**
     * Конфликт постановки в очередь после принятого решения — не ошибка запуска.
     *
     * Между `PullDecision` и `UpdateOrchestrator::start()` другой процесс может
     * занять глобальную блокировку или успеть создать активное обновление.
     * Оркестратор сообщает причину в `ConflictError::$context['reason']`;
     * параллельный запуск обязан завершиться штатным `skip` (код выхода 0),
     * а не `refuse` (код выхода 1), иначе каждый пересекающийся крон выглядит
     * как поломка обновления. Неизвестная причина остаётся `null` и
     * обрабатывается вызывающим как настоящая ошибка запуска.
     */
    public static function fromStartConflict(string $reason): ?self
    {
        return match ($reason) {
            'lock_busy' => self::skip(
                self::CODE_LOCK_BUSY,
                'Другой процесс уже работает с обновлением.',
            ),
            'active_update' => self::skip(
                self::CODE_UPDATE_ACTIVE,
                'Обновление уже выполняется.',
            ),
            default => null,
        };
    }
}
