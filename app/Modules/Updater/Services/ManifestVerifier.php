<?php

declare(strict_types=1);

namespace Nabilet\Modules\Updater\Services;

use Nabilet\Core\Errors\AppError;
use Nabilet\Modules\Updater\Domain\ReleaseManifest;

/**
 * Проверка манифеста до того, как будет скачан или распакован сам архив.
 *
 * Подпись — через `ext-openssl`, который уже обязателен в composer.json. На
 * `ext-sodium` опираться нельзя: его в зависимостях проекта нет, а на шаред-
 * хостинге расширение может быть отключено. Публичный ключ зашит в конфиге —
 * компрометация сервера раздачи не позволяет подсунуть подменённый релиз.
 */
final class ManifestVerifier
{
    public function verify(ReleaseManifest $manifest): void
    {
        $this->verifySignature($manifest);
        $this->verifyPlatform($manifest);

        // Development-сборки (channel=staging) на production запрещены безусловно:
        // даже если на продакшн-сервере ошибочно выставят NABILET_UPDATE_CHANNEL=staging,
        // подписанный dev-артефакт будет отвергнут. Защита не зависит от конфигурации.
        if ($manifest->isDevelopment() && app()->environment('production')) {
            throw new AppError(
                'Установка development-сборок на production запрещена.',
                'UPDATE_DEV_BUILD_ON_PRODUCTION',
                422,
            );
        }

        if ($manifest->channel !== (string) config('updates.channel', 'stable')) {
            throw new AppError(
                'Релиз предназначен для другого канала обновлений.',
                'UPDATE_CHANNEL_MISMATCH',
                422,
            );
        }

        if ($manifest->sizeBytes > (int) config('updates.max_bytes', 64 * 1024 * 1024)) {
            throw new AppError('Архив обновления слишком большой.', 'UPDATE_TOO_LARGE', 422);
        }
    }

    /** Подпись нужна только для ленты; ручная загрузка проверяется по sha256. */
    public function verifySignature(ReleaseManifest $manifest): void
    {
        if ($manifest->signature === '') {
            throw new AppError(
                'Манифест релиза не подписан. Используйте ручную загрузку архива.',
                'UPDATE_SIGNATURE_MISSING',
                422,
            );
        }

        $signature = base64_decode($manifest->signature, true);
        if ($signature === false || $signature === '') {
            throw new AppError('Некорректная подпись манифеста.', 'UPDATE_SIGNATURE_INVALID', 422);
        }

        // Ротация: принимать подпись, если её подтверждает хотя бы один из
        // доверенных ключей (текущий + предыдущие). Это позволяет безопасно
        // сменить ключ подписи без необходимости мгновенно обновлять все сайты.
        foreach ($this->publicKeys() as $pem) {
            $key = openssl_pkey_get_public($pem);
            if ($key === false) {
                continue;
            }
            if (openssl_verify($manifest->canonical(), $signature, $key, OPENSSL_ALGO_SHA256) === 1) {
                return;
            }
        }

        throw new AppError('Подпись манифеста не прошла проверку.', 'UPDATE_SIGNATURE_INVALID', 422);
    }

    public function verifyPlatform(ReleaseManifest $manifest): void
    {
        if (version_compare(PHP_VERSION, $manifest->phpMin, '<')
            || version_compare(PHP_VERSION, $manifest->phpMax, '>=')) {
            throw new AppError(
                sprintf('Релиз требует PHP %s … %s, текущая версия %s.', $manifest->phpMin, $manifest->phpMax, PHP_VERSION),
                'UPDATE_PHP_INCOMPATIBLE',
                422,
            );
        }

        foreach ($manifest->extensions as $extension) {
            if (! extension_loaded($extension)) {
                throw new AppError(
                    sprintf('На сервере отсутствует расширение PHP %s.', $extension),
                    'UPDATE_EXTENSION_MISSING',
                    422,
                );
            }
        }
    }

    /**
     * Полный набор доверенных публичных ключей: из `public_keys` + `public_key`.
     * Каждый возвращается как готовый PEM. Пустой набор → ключ не настроен.
     *
     * @return list<string>
     */
    private function publicKeys(): array
    {
        $keys = array_values(array_filter(
            array_map('strval', (array) config('updates.public_keys', [])),
            static fn (string $k): bool => trim($k) !== '',
        ));

        $primary = trim((string) config('updates.public_key', ''));
        if ($primary !== '') {
            array_unshift($keys, $primary);
        }

        if ($keys === []) {
            throw new AppError(
                'Ключ проверки обновлений не настроен. Доступна только ручная загрузка архива.',
                'UPDATE_KEY_NOT_CONFIGURED',
                503,
            );
        }

        $pem = [];
        foreach ($keys as $raw) {
            $key = $this->toPem($raw);
            if ($key !== null) {
                $pem[] = $key;
            }
        }

        if ($pem === []) {
            throw new AppError('Некорректный ключ проверки обновлений.', 'UPDATE_KEY_INVALID', 503);
        }

        return $pem;
    }

    /**
     * Нормализует любой из трёх форматов (литерал "\n", base64 DER, PEM) в PEM.
     * Возвращает null для явно некорректного входа.
     */
    private function toPem(string $raw): ?string
    {
        // .env не любит переводы строк: разрешаем и "\n" как литерал, и base64
        // DER, и уже готовый PEM — любая из трёх форм приводит к одному PEM.
        $raw = str_replace('\\n', "\n", $raw);
        if (str_contains($raw, 'BEGIN PUBLIC KEY')) {
            return $raw;
        }

        $decoded = base64_decode($raw, true);
        if ($decoded === false || $decoded === '') {
            return null;
        }

        if (str_contains($decoded, 'BEGIN PUBLIC KEY')) {
            return $decoded;
        }

        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($decoded), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }
}
