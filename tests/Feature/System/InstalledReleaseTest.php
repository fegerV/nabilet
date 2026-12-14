<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Nabilet\Modules\System\Services\InstalledRelease;
use Tests\TestCase;

final class InstalledReleaseTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/nabilet-release-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0775, true);
    }

    protected function tearDown(): void
    {
        @unlink($this->dir . '/release.json');
        @rmdir($this->dir);
        parent::tearDown();
    }

    public function test_release_file_supplies_version_and_commit(): void
    {
        file_put_contents($this->dir . '/release.json', json_encode([
            'version' => '1.18.0',
            'commit_sha' => str_repeat('a', 40),
            'build_date' => '2026-12-08T00:00:00Z',
            'channel' => 'stable',
        ]));

        $identity = (new InstalledRelease())->read($this->dir);

        $this->assertNotNull($identity);
        $this->assertSame('1.18.0', $identity['version']);
        $this->assertSame(str_repeat('a', 40), $identity['commit']);
    }

    public function test_missing_or_corrupt_release_file_is_unknown_not_a_guess(): void
    {
        $this->assertNull((new InstalledRelease())->read($this->dir));

        file_put_contents($this->dir . '/release.json', '{"version":"not-a-version","commit_sha":"x"}');
        $this->assertNull((new InstalledRelease())->read($this->dir));
    }

    public function test_invalid_commit_is_not_reported_as_verified(): void
    {
        file_put_contents($this->dir . '/release.json', json_encode([
            'version' => '1.18.0',
            'commit_sha' => 'main',
        ]));

        $identity = (new InstalledRelease())->read($this->dir);
        $this->assertNotNull($identity);
        $this->assertSame('', $identity['commit']);
    }
}
