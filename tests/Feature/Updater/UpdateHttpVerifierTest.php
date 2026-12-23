<?php

declare(strict_types=1);

namespace Tests\Feature\Updater;

use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Support\Facades\Http;
use Nabilet\Core\Errors\AppError;
use Nabilet\Modules\Updater\Services\UpdateHttpVerifier;
use Tests\TestCase;

final class UpdateHttpVerifierTest extends TestCase
{
    protected function tearDown(): void
    {
        app(MaintenanceMode::class)->deactivate();
        parent::tearDown();
    }

    public function test_checks_web_version_assets_and_discovery_with_private_maintenance_cookie(): void
    {
        config(['app.url' => 'https://site.example']);
        app(MaintenanceMode::class)->activate(['secret' => 'test-secret']);
        Http::fake([
            'https://site.example/api/v1/health' => Http::response(['version' => '1.18.0', 'status' => 'ok']),
            'https://site.example/.well-known/oauth-protected-resource' => Http::response(['resource' => 'https://site.example/mcp']),
            'https://site.example/.well-known/oauth-authorization-server' => Http::response(['issuer' => 'https://site.example']),
            'https://site.example/assets/app.js' => Http::response('/* app */', 200, ['Content-Type' => 'application/javascript']),
            '*' => Http::response('<script src="/assets/app.js"></script>'),
        ]);
        $checks = app(UpdateHttpVerifier::class)->verify('1.18.0');
        $this->assertContains('/admin', $checks);
        $this->assertContains('/assets/app.js', $checks);
        Http::assertSent(fn ($request) => $request->hasHeader('Cookie') && ! str_contains($request->url(), 'secret'));
        $this->assertTrue(app(MaintenanceMode::class)->active());
    }

    public function test_relative_assets_with_base_href_are_verified(): void
    {
        config(['app.url' => 'https://site.example']);
        app(MaintenanceMode::class)->deactivate();
        $shell = '<head><base href="/sub/" /></head><script src="./assets/app.js"></script>'
            . '<link rel="stylesheet" href="./assets/app.css" />';
        Http::fake([
            'https://site.example/api/v1/health' => Http::response(['version' => '1.18.0', 'status' => 'ok']),
            'https://site.example/.well-known/oauth-protected-resource' => Http::response(['resource' => 'https://site.example/mcp']),
            'https://site.example/.well-known/oauth-authorization-server' => Http::response(['issuer' => 'https://site.example']),
            'https://site.example/sub/assets/app.js' => Http::response('/* app */', 200, ['Content-Type' => 'application/javascript']),
            'https://site.example/sub/assets/app.css' => Http::response('/* css */', 200, ['Content-Type' => 'text/css']),
            '*' => Http::response($shell),
        ]);
        $checks = app(UpdateHttpVerifier::class)->verify('1.18.0');
        $this->assertContains('/sub/assets/app.js', $checks);
        $this->assertContains('/sub/assets/app.css', $checks);
    }

    public function test_old_web_runtime_is_rejected_even_if_cli_has_new_version(): void
    {
        config(['app.url' => 'https://site.example', 'nabilet.version' => '1.18.0']);
        app(MaintenanceMode::class)->deactivate();
        Http::fake(['*' => Http::response(['version' => '1.17.6', 'status' => 'ok'])]);
        $this->expectException(AppError::class);
        app(UpdateHttpVerifier::class)->verify('1.18.0');
    }

    public function test_web_runtime_must_serve_the_expected_commit(): void
    {
        config(['app.url' => 'https://site.example']);
        app(MaintenanceMode::class)->deactivate();
        Http::fake(['*' => Http::response([
            'version' => '1.18.0',
            'commit' => str_repeat('b', 40),
            'status' => 'ok',
        ])]);

        try {
            app(UpdateHttpVerifier::class)->verify('1.18.0', str_repeat('a', 40));
            $this->fail('Other build must not pass verification.');
        } catch (AppError $e) {
            $this->assertSame('UPDATE_HTTP_COMMIT_MISMATCH', $e->errorCode);
        }
    }
}
