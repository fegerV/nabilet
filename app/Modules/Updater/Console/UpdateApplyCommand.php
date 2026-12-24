<?php

declare(strict_types=1);

namespace Nabilet\Modules\Updater\Console;

use Illuminate\Console\Command;
use Nabilet\Core\Errors\AppError;
use Nabilet\Modules\Updater\Domain\ReleaseManifest;
use Nabilet\Modules\Updater\Domain\UpdateStatus;
use Nabilet\Modules\System\Services\InstalledRelease;
use Nabilet\Modules\Updater\Services\ManifestVerifier;
use Nabilet\Modules\Updater\Services\UpdateOrchestrator;
use Nabilet\Modules\Updater\Services\UpdateStorage;

/**
 * Запуск обновления из локального архива без HTTP и без ручной загрузки.
 *
 * Нужен для автоматического развёртывания staging по SSH: на сервере нет
 * Composer/Node/Docker, а админская сессия для `POST /admin/system/update/upload`
 * в CI отсутствует. Команда НЕ заменяет конечный автомат: она лишь кладёт
 * проверенный архив в `storage/app/updates/uploads` и вызывает тот же
 * `UpdateOrchestrator::start()`, что и веб-загрузка. Бэкап, предполётные
 * проверки, подмена файлов, миграции, журнал, блокировка и откат остаются
 * единственным владельцем — `UpdateOrchestrator`.
 *
 * Шаги обновления выполняются ОТДЕЛЬНЫМИ процессами (`nabilet:update:tick`),
 * а не в этом же процессе: после подмены файлов старый autoload остаётся в
 * памяти, и миграции обязаны идти уже новым кодом. Поэтому команда только
 * ставит обновление в очередь и печатает его id.
 *
 * Без `--manifest` требуется `--sha256`: версия берётся из `release.json`
 * внутри архива (update-safe кладёт его в `config/release.json`), подпись не
 * проверяется — это тот же уровень доверия, что и ручная загрузка по SHA-256.
 * Для постоянного staging такой путь запрещён: `--require-signature` требует
 * подписанный манифест и доверенный ключ сайта, иначе команда отказывает до
 * постановки в очередь (никакого «тихого» отката к SHA-256).
 */
final class UpdateApplyCommand extends Command
{
    /** @var string */
    protected $signature = 'nabilet:update:apply
        {archive : Путь к update-safe ZIP-архиву релиза}
        {--manifest= : Путь к manifest.json (подписанный манифест)}
        {--sha256= : Ожидаемая SHA-256 архива, если манифеста нет}
        {--require-signature : Требовать подписанный манифест (staging; без него — отказ)}
        {--expected-channel= : Ожидаемый канал манифеста (stable|staging); при несовпадении — отказ}
        {--expected-build-number= : Ожидаемый номер тестовой сборки; при несовпадении — отказ}
        {--actor=0 : ID администратора-инициатора для журнала}';

    /** @var string */
    protected $description = 'Поставить обновление из локального ZIP-архива в очередь (шаги — nabilet:update:tick)';

    public function handle(
        UpdateOrchestrator $orchestrator,
        UpdateStorage $storage,
        ManifestVerifier $verifier,
    ): int {
        $archivePath = (string) $this->argument('archive');
        if (! is_file($archivePath) || strtolower(pathinfo($archivePath, PATHINFO_EXTENSION)) !== 'zip') {
            $this->error('Архив обновления не найден или не является ZIP: ' . $archivePath);

            return self::FAILURE;
        }

        $real = realpath($archivePath);
        if ($real === false) {
            $this->error('Не удалось получить реальный путь архива.');

            return self::FAILURE;
        }

        $checksum = hash_file('sha256', $real);
        if (! is_string($checksum) || preg_match('/^[a-f0-9]{64}$/', $checksum) !== 1) {
            $this->error('Не удалось вычислить SHA-256 архива.');

            return self::FAILURE;
        }

        $manifestOption = (string) ($this->option('manifest') ?? '');
        $requireSignature = (bool) $this->option('require-signature');
        $manifest = null;
        $manifestRaw = '';
        $version = '';

        if ($requireSignature && $manifestOption === '') {
            $this->error('Режим --require-signature требует --manifest: обновление без подписанного манифеста запрещено.');

            return self::FAILURE;
        }

        if ($manifestOption !== '') {
            if (! is_file($manifestOption)) {
                $this->error('Манифест не найден: ' . $manifestOption);

                return self::FAILURE;
            }
            $manifestRaw = (string) file_get_contents($manifestOption);
            $decoded = json_decode($manifestRaw, true);
            if (! is_array($decoded)) {
                $this->error('Манифест не является корректным JSON.');

                return self::FAILURE;
            }
            try {
                $manifest = ReleaseManifest::fromArray($decoded);
            } catch (\InvalidArgumentException $e) {
                $this->error('Манифест отклонён: ' . $e->getMessage());

                return self::FAILURE;
            }
            if ($requireSignature && $manifest->signature === '') {
                $this->error('Режим --require-signature: манифест не подписан, обновление отклонено.');

                return self::FAILURE;
            }
            try {
                $verifier->verify($manifest);
            } catch (AppError $e) {
                $this->error(sprintf('Манифест отклонён (%s): %s', $e->errorCode, $e->getMessage()));

                return self::FAILURE;
            }
            if (! hash_equals($manifest->sha256, $checksum)) {
                $this->error('SHA-256 архива не совпадает с подписанным манифестом.');

                return self::FAILURE;
            }
            if ((int) filesize($real) !== $manifest->sizeBytes) {
                $this->error('Размер архива не совпадает с манифестом.');

                return self::FAILURE;
            }
            if ($manifest->isDevelopment() && app()->environment('production')) {
                $this->error('Установка development-сборок на production запрещена.');

                return self::FAILURE;
            }
            if ($manifest->isDevelopment() && ! $requireSignature) {
                $this->error('Development-сборка требует --require-signature (подписанный манифест обязателен).');

                return self::FAILURE;
            }
            if ($requireSignature && $manifest->isDevelopment()
                && $manifest->channel !== (string) config('updates.channel', 'stable')) {
                $this->error(sprintf(
                    'Канал сборки (%s) не совпадает с настроенным каналом сайта (%s).',
                    $manifest->channel,
                    (string) config('updates.channel', 'stable'),
                ));

                return self::FAILURE;
            }
            $expectedChannel = (string) ($this->option('expected-channel') ?? '');
            if ($expectedChannel !== '' && ! hash_equals($expectedChannel, $manifest->channel)) {
                $this->error(sprintf('Канал манифеста (%s) не совпадает с ожидаемым (%s).', $manifest->channel, $expectedChannel));

                return self::FAILURE;
            }
            $expectedBuild = (string) ($this->option('expected-build-number') ?? '');
            if ($expectedBuild !== '' && (! ctype_digit($expectedBuild) || (int) $expectedBuild !== $manifest->buildNumber)) {
                $this->error('Номер сборки манифеста не совпадает с ожидаемым.');

                return self::FAILURE;
            }
            $installed = app(InstalledRelease::class)->identity();
            if (! $manifest->appliesToBuild(
                $installed['version'],
                $installed['build_number'],
                $installed['channel'],
                $installed['commit'],
            )) {
                $this->error(sprintf(
                    'Релиз не применим к установленной сборке (%s, build #%d, %s): разрешены только последовательные обновления без отката.',
                    $installed['version'],
                    $installed['build_number'],
                    $installed['channel'] !== '' ? $installed['channel'] : 'stable',
                ));

                return self::FAILURE;
            }
            $version = $manifest->version;
        } else {
            $expected = strtolower((string) ($this->option('sha256') ?? ''));
            if (preg_match('/^[a-f0-9]{64}$/', $expected) !== 1) {
                $this->error('Без --manifest обязателен корректный --sha256.');

                return self::FAILURE;
            }
            if (! hash_equals($expected, $checksum)) {
                $this->error('SHA-256 архива не совпадает с ожидаемым.');

                return self::FAILURE;
            }
            $version = $this->versionFromArchive($real);
            if ($version === '') {
                $this->error('В архиве нет release.json с версией (нужен update-safe или установочный архив).');

                return self::FAILURE;
            }
        }

        $storage->ensureDirectories(0);
        $target = $storage->uploads() . '/' . $checksum . '.zip';
        if (! is_file($target) && ! @copy($real, $target)) {
            $this->error('Не удалось сохранить архив в каталог обновлений.');

            return self::FAILURE;
        }
        if ($manifest !== null) {
            $storedManifest = $storage->uploads() . '/' . $checksum . '.manifest.json';
            if (file_put_contents($storedManifest, $manifestRaw) === false) {
                $this->error('Не удалось сохранить манифест рядом с архивом.');

                return self::FAILURE;
            }
        }

        try {
            $update = $orchestrator->start([
                'version' => $version,
                'source' => 'upload',
                'file' => $checksum . '.zip',
                'checksum' => $checksum,
            ], max(0, (int) ($this->option('actor') ?? 0)));
        } catch (\Throwable $e) {
            $this->error('Не удалось поставить обновление в очередь: ' . $e->getMessage());

            return self::FAILURE;
        }

        if ((string) $update->status === UpdateStatus::FAILED) {
            $this->error('Обновление отклонено: ' . (string) $update->error);

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Обновление #%d поставлено в очередь: %s → %s (%s). Шаги выполняет nabilet:update:tick.',
            (int) $update->id,
            (string) $update->from_version,
            (string) $update->to_version,
            (string) $update->status,
        ));

        return self::SUCCESS;
    }

    /**
     * Версия из release.json внутри архива. Читаем только один маленький файл
     * через ZipArchive, без распаковки — распаковка и проверки принадлежат
     * ReleaseExtractor/UpdateOrchestrator.
     */
    private function versionFromArchive(string $archive): string
    {
        if (! class_exists(\ZipArchive::class)) {
            return '';
        }
        $zip = new \ZipArchive();
        if ($zip->open($archive) !== true) {
            return '';
        }
        try {
            foreach (['config/release.json', 'release.json'] as $entry) {
                $raw = $zip->getFromName($entry);
                if (! is_string($raw) || $raw === '') {
                    continue;
                }
                $decoded = json_decode($raw, true);
                if (! is_array($decoded)) {
                    continue;
                }
                $version = isset($decoded['version']) && is_string($decoded['version']) ? trim($decoded['version']) : '';
                if (preg_match('/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$/', $version) === 1) {
                    return $version;
                }
            }
        } finally {
            $zip->close();
        }

        return '';
    }
}
