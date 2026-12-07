<?php

declare(strict_types=1);

namespace Tests\Feature\Media;

use Illuminate\Support\Facades\Storage;
use Nabilet\Modules\Media\Services\MediaSignedUrl;
use Tests\TestCase;

/**
 * Подписанные capability-ссылки на медиа (AUD-023, первый этап).
 */
final class MediaSignedUrlTest extends TestCase
{
    public function test_signature_covers_path_and_expiry(): void
    {
        $signer = app(MediaSignedUrl::class);
        $link = $signer->make('events/posters/a.jpg', 600);

        $query = [];
        parse_str((string) parse_url($link['url'], PHP_URL_QUERY), $query);
        $this->assertSame('events/posters/a.jpg', $query['path']);
        $this->assertTrue($signer->verify($link['path'], $link['expires'], $link['signature']));
        $this->assertFalse($signer->verify('events/posters/b.jpg', $link['expires'], $link['signature']));
        $this->assertFalse($signer->verify($link['path'], $link['expires'] + 1, $link['signature']));
        $this->assertFalse($signer->verify($link['path'], time() - 10, $link['signature']));
    }

    public function test_traversal_is_normalized_before_signing(): void
    {
        $signer = app(MediaSignedUrl::class);
        $this->assertSame('posters/a.jpg', $signer->normalizePath('/storage/posters/a.jpg'));
        $this->assertSame('a.jpg', $signer->normalizePath('../..\\a.jpg'));
    }

    public function test_signed_url_serves_bytes_and_rejects_a_tampered_one(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('posters/a.jpg', 'JPEG-BYTES');

        $link = app(MediaSignedUrl::class)->make('posters/a.jpg', 600);
        $this->get($link['url'])->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg')
            ->assertSee('JPEG-BYTES', false);

        $this->get($link['url'] . '&signature=deadbeef')->assertStatus(422)
            ->assertJsonPath('error.code', 'MEDIA_LINK_INVALID');
        $this->get('/api/v1/media/file?path=posters%2Fa.jpg&expires=' . (time() - 5) . '&signature=x')
            ->assertStatus(422);
    }

    public function test_missing_file_is_not_found(): void
    {
        Storage::fake('public');
        $link = app(MediaSignedUrl::class)->make('posters/missing.jpg', 600);

        $this->get($link['url'])->assertNotFound();
    }
}
