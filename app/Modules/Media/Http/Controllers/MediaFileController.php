<?php

declare(strict_types=1);

namespace Nabilet\Modules\Media\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Storage;
use Nabilet\Core\Errors\NotFoundError;
use Nabilet\Core\Errors\ValidationError;
use Nabilet\Modules\Media\Services\MediaSignedUrl;

/**
 * Выдача байтов медиа по подписанной capability-ссылке.
 *
 * Пока не заменяет статический `/storage/...`: добавляет контролируемый канал
 * с TTL, который можно постепенно включить для витрины и писем.
 */
final class MediaFileController extends Controller
{
    public function __construct(private readonly MediaSignedUrl $signer) {}

    public function show(Request $request): Response
    {
        $data = $request->validate([
            'path' => ['required', 'string', 'max:2048'],
            'expires' => ['required', 'integer'],
            'signature' => ['required', 'string', 'max:128'],
        ]);

        if (! $this->signer->verify((string) $data['path'], (int) $data['expires'], (string) $data['signature'])) {
            throw new ValidationError(
                ['signature' => ['Ссылка недействительна или истекла.']],
                'Ссылка на файл недействительна.',
                [],
                'MEDIA_LINK_INVALID',
            );
        }

        $path = $this->signer->normalizePath((string) $data['path']);
        if ($path === '' || str_contains($path, '..')) {
            throw new NotFoundError('MediaAsset', $path);
        }

        $disk = Storage::disk('public');
        if (! $disk->exists($path) || (int) $disk->size($path) > 20 * 1024 * 1024) {
            throw new NotFoundError('MediaAsset', $path);
        }

        $bytes = $disk->get($path);
        if (! is_string($bytes)) {
            throw new NotFoundError('MediaAsset', $path);
        }

        // MIME определяется по расширению: Storage::disk() возвращает контракт
        // Filesystem без mimeType(), а статический анализ это ловит.
        $mime = $this->mimeFor($path);
        if (! str_starts_with($mime, 'image/') && ! str_starts_with($mime, 'application/pdf')) {
            throw new ValidationError(
                ['path' => ['Разрешены только изображения и PDF.']],
                'Недопустимый тип файла.',
                [],
                'MEDIA_TYPE_INVALID',
            );
        }

        return response($bytes, 200, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'private, max-age=' . max(60, (int) config('nabilet.media.signed_url_ttl_seconds', 3600)),
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function mimeFor(string $path): string
    {
        return match (strtolower((string) pathinfo($path, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'svg' => 'image/svg+xml',
            'pdf' => 'application/pdf',
            default => 'application/octet-stream',
        };
    }
}
