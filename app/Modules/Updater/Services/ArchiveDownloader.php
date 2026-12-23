<?php

declare(strict_types=1);

namespace Nabilet\Modules\Updater\Services;

use Illuminate\Support\Facades\Http;
use Nabilet\Core\Errors\AppError;
use Nabilet\Modules\Updater\Domain\DownloadPlan;

/**
 * Скачивание и приём архива обновления.
 *
 * URL всегда выводится из настроенного адреса ленты — манифест не может
 * указать произвольный адрес (иначе это готовый SSRF из админки). Хэш проверяется
 * ПОСЛЕ записи: проверка «по обещанию» до скачивания ничего не доказывает.
 *
 * Прерванное скачивание не выбрасывается целиком: `.part` докачивается с
 * `Range`, если сервер отвечает 206; любой другой ответ означает перезапуск.
 * Решение о докачивании принимает `DownloadPlan` (чистый домен, покрыт тестами).
 */
final class ArchiveDownloader
{
    public function artifactUrl(string $artifact, ?string $version = null): string
    {
        $feed = (string) config('updates.feed_url', '');
        if ($version !== null && $feed === 'https://github.com/fegerV/nabilet/releases/latest/download/manifest.json') {
            return 'https://github.com/fegerV/nabilet/releases/download/v' . rawurlencode($version) . '/' . rawurlencode(basename($artifact));
        }
        $parts = parse_url($feed);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ! isset($parts['host'])) {
            throw new AppError('Лента обновлений не настроена.', 'UPDATE_FEED_NOT_CONFIGURED', 503);
        }

        $path = (string) ($parts['path'] ?? '');
        $slash = strrpos($path, '/');
        $dir = $slash === false ? '' : substr($path, 0, $slash);

        return 'https://' . $parts['host']
            . (isset($parts['port']) ? ':' . (int) $parts['port'] : '')
            . $dir . '/' . basename($artifact);
    }

    /**
     * @param int $expectedSize размер из подписанного манифеста (0 — неизвестен)
     */
    public function download(string $url, string $target, string $expectedSha, int $expectedSize = 0): int
    {
        if (parse_url($url, PHP_URL_SCHEME) !== 'https') {
            throw new AppError('Архив обновления доступен только по HTTPS.', 'UPDATE_INSECURE_SOURCE', 422);
        }
        $this->assertHostAllowed((string) parse_url($url, PHP_URL_HOST));

        $dir = dirname($target);
        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new AppError('Не удалось создать каталог архива обновления.', 'UPDATE_ARCHIVE_SAVE_FAILED', 500);
        }
        $tmp = $target . '.part';
        $limit = (int) config('updates.max_bytes', 64 * 1024 * 1024);
        $partial = is_file($tmp) ? (int) filesize($tmp) : 0;
        $plan = DownloadPlan::decide($expectedSize, $partial, $limit);
        if ($plan->action === DownloadPlan::ACTION_REJECT) {
            if (is_file($tmp)) {
                @unlink($tmp);
            }

            throw new AppError($plan->message, 'UPDATE_TOO_LARGE', 422);
        }
        if ($plan->shouldDiscardPartial() && is_file($tmp)) {
            @unlink($tmp);
        }

        $status = $this->fetch($url, $tmp, $plan->shouldResume() ? $plan->resumeFrom : null, $limit);
        // Сервер мог проигнорировать Range и отдать файл с начала: тогда
        // докачанный кусок нельзя склеивать с уже имеющимся.
        if ($plan->shouldResume() && $status !== 206) {
            @unlink($tmp);
            $status = $this->fetch($url, $tmp, null, $limit);
        }

        if ($status < 200 || $status >= 300) {
            @unlink($tmp);

            throw new AppError('Сервер обновлений не отдал архив.', 'UPDATE_DOWNLOAD_FAILED', 502);
        }

        try {
            clearstatcache(true, $tmp);
            $size = (int) filesize($tmp);
            if ($size > $limit) {
                throw new AppError('Архив обновления слишком большой.', 'UPDATE_TOO_LARGE', 422);
            }
            if ($expectedSize > 0 && $size !== $expectedSize) {
                throw new AppError('Размер скачанного архива не совпадает с манифестом.', 'UPDATE_SIZE_MISMATCH', 422);
            }
            $this->verifyHash($tmp, $expectedSha);
            if (! rename($tmp, $target)) {
                throw new AppError('Не удалось сохранить архив обновления.', 'UPDATE_ARCHIVE_SAVE_FAILED', 500);
            }

            return $size;
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    /**
     * Один HTTP-запрос. `$resumeFrom > 0` включает Range и дозапись в `.part`.
     */
    private function fetch(string $url, string $tmp, ?int $resumeFrom, int $limit): int
    {
        $handle = @fopen($tmp, $resumeFrom !== null && $resumeFrom > 0 ? 'ab' : 'wb');
        if ($handle === false) {
            throw new AppError('Не удалось открыть файл для скачивания.', 'UPDATE_ARCHIVE_SAVE_FAILED', 500);
        }

        try {
            $request = Http::timeout((int) config('updates.timeout_seconds', 15))
                ->withOptions([
                    'sink' => $handle,
                    'allow_redirects' => [
                        'max' => 3,
                        'protocols' => ['https'],
                        'on_redirect' => function ($request, $response, $uri): void {
                            $this->assertHostAllowed((string) $uri->getHost());
                        },
                    ],
                    'on_headers' => static function (\Psr\Http\Message\ResponseInterface $response) use ($limit): void {
                        if ((int) $response->getHeaderLine('Content-Length') > $limit) {
                            throw new \RuntimeException('Update archive exceeds size limit');
                        }
                    },
                ]);
            if ($resumeFrom !== null && $resumeFrom > 0) {
                $request = $request->withHeaders(['Range' => 'bytes=' . $resumeFrom . '-']);
            }

            $response = $request->get($url);
        } catch (\Throwable $e) {
            @unlink($tmp);
            report($e);

            throw new AppError('Не удалось скачать архив обновления.', 'UPDATE_DOWNLOAD_FAILED', 502);
        } finally {
            fclose($handle);
        }

        return (int) $response->status();
    }

    /**
     * Ограничение хостов скачивания (защита от SSRF и от «перенаправили на
     * чужой сервер»). Пустой список означает «только HTTPS, без allowlist».
     */
    private function assertHostAllowed(string $host): void
    {
        $allowed = array_values(array_filter(
            array_map('strval', (array) config('updates.allowed_download_hosts', [])),
            static fn (string $h): bool => trim($h) !== '',
        ));
        if ($allowed === []) {
            return;
        }
        foreach ($allowed as $candidate) {
            if (hash_equals(strtolower(trim($candidate)), strtolower($host))) {
                return;
            }
        }

        throw new AppError('Хост скачивания обновления не входит в список разрешённых.', 'UPDATE_HOST_NOT_ALLOWED', 422);
    }

    /**
     * Ручная загрузка: файл уже лежит в storage/app/updates/uploads.
     * Копируем в рабочий каталог обновления, чтобы исходник можно было удалить.
     */
    public function import(string $source, string $target, string $expectedSha): int
    {
        if (! is_file($source)) {
            throw new AppError('Загруженный архив не найден.', 'UPDATE_ARCHIVE_MISSING', 422);
        }

        $size = (int) filesize($source);
        if ($size > (int) config('updates.max_bytes', 64 * 1024 * 1024)) {
            throw new AppError('Архив обновления слишком большой.', 'UPDATE_TOO_LARGE', 422);
        }

        $this->verifyHash($source, $expectedSha);

        if (! copy($source, $target)) {
            throw new AppError('Не удалось сохранить архив обновления.', 'UPDATE_ARCHIVE_SAVE_FAILED', 500);
        }

        return $size;
    }

    public function verifyHash(string $path, string $expectedSha): void
    {
        $expected = strtolower(trim($expectedSha));
        if (preg_match('/^[a-f0-9]{64}$/', $expected) !== 1) {
            throw new AppError('Некорректная контрольная сумма архива.', 'UPDATE_CHECKSUM_INVALID', 422);
        }

        $actual = hash_file('sha256', $path);
        if ($actual === false || ! hash_equals($expected, $actual)) {
            throw new AppError('Контрольная сумма архива не совпала.', 'UPDATE_CHECKSUM_MISMATCH', 422);
        }
    }

}
