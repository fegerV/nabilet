<?php

declare(strict_types=1);

namespace Tests\Feature\QA;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Nabilet\Modules\QA\Support\FrontendErrorStore;
use Nabilet\Tests\Support\StaffAuth;
use Tests\TestCase;

/**
 * Приём ошибок фронтенда (window.onerror, unhandledrejection, HTTP-ошибки).
 *
 * Проверяется: публичный приём пачки, серверное обезличивание (e-mail, токены,
 * query-string не попадают в журнал), отказ на некорректные пачки, доступ к
 * журналу только у платформенного администратора и наличие раздела в QA-отчёте.
 */
final class FrontendErrorTest extends TestCase
{
    use RefreshDatabase;
    use StaffAuth;

    protected function setUp(): void
    {
        parent::setUp();
        FrontendErrorStore::clear();
    }

    protected function tearDown(): void
    {
        FrontendErrorStore::clear();
        parent::tearDown();
    }

    public function test_public_endpoint_sanitizes_and_stores_batch(): void
    {
        $response = $this->postJson('/api/v1/qa/frontend-errors', ['errors' => [
            [
                'type' => 'error',
                'message' => 'TypeError at https://site.test/x?token=abc for buyer@example.test',
                'source' => 'https://site.test/assets/app.js?v=1',
                'line' => 10,
                'column' => 2,
                'stack' => "at https://site.test/assets/app.js?token=abc:10:2",
            ],
            [
                'type' => 'unhandledrejection',
                'message' => 'Rejected: password=secret123',
                'page' => 'https://site.test/checkout?token=zzz',
            ],
            [
                'type' => 'http',
                'method' => 'post',
                'message' => 'HTTP 500',
                'status' => 500,
                'code' => 'INTERNAL',
                'request_id' => 'req-abcdef123456',
                'page' => '/admin/orders',
            ],
        ]]);

        $response->assertStatus(202)->assertJsonPath('data.accepted', 3);

        $recent = FrontendErrorStore::recent(10);
        $this->assertCount(3, $recent);
        $json = (string) json_encode($recent, JSON_UNESCAPED_UNICODE);

        $this->assertStringNotContainsString('buyer@example.test', $json);
        $this->assertStringNotContainsString('secret123', $json);
        $this->assertStringNotContainsString('token=abc', $json);
        $this->assertStringNotContainsString('token=zzz', $json);
        $this->assertStringNotContainsString('v=1', $json);
        $this->assertStringContainsString('[email]', $json);
        $this->assertStringContainsString('[redacted]', $json);

        // Новые записи первыми; поля нормализованы.
        $this->assertSame('http', $recent[0]['type']);
        $this->assertSame('/admin/orders', $recent[0]['page']);
        $this->assertSame(500, $recent[0]['status']);
        $this->assertSame('req-abcdef123456', $recent[0]['request_id']);
        $this->assertSame('/checkout', $recent[1]['page']);
        $this->assertSame('/assets/app.js', $recent[2]['source']);
    }

    public function test_endpoint_rejects_invalid_batches(): void
    {
        $this->postJson('/api/v1/qa/frontend-errors', [])->assertStatus(422);
        $this->postJson('/api/v1/qa/frontend-errors', ['errors' => []])->assertStatus(422);
        $this->postJson('/api/v1/qa/frontend-errors', ['errors' => 'nope'])->assertStatus(422);

        $tooMany = array_fill(0, 21, ['type' => 'error', 'message' => 'x']);
        $this->postJson('/api/v1/qa/frontend-errors', ['errors' => $tooMany])->assertStatus(422);

        $this->postJson('/api/v1/qa/frontend-errors', [
            'errors' => [['type' => 'bogus', 'message' => 'x']],
        ])->assertStatus(422);

        $this->assertCount(0, FrontendErrorStore::recent());
    }

    public function test_admin_endpoint_requires_platform_admin_and_returns_entries(): void
    {
        $this->getJson('/api/v1/admin/qa/frontend-errors')->assertStatus(401);

        $orgId = (int) DB::table('organizations')->insertGetId([
            'public_id' => (string) Str::ulid()->toBase32(),
            'name' => 'Org',
            'slug' => 'org-' . Str::random(6),
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $plainUserId = (int) DB::table('users')->insertGetId([
            'public_id' => (string) Str::ulid()->toBase32(),
            'email' => 'customer-' . Str::random(6) . '@example.test',
            'password' => bcrypt('secret-pass'),
            'status' => 'active',
            'locale' => 'ru',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->actingAs(\Nabilet\Modules\Core\Users\Models\User::query()->findOrFail($plainUserId), 'api')
            ->getJson('/api/v1/admin/qa/frontend-errors')
            ->assertStatus(403);

        $this->postJson('/api/v1/qa/frontend-errors', ['errors' => [
            ['type' => 'error', 'message' => 'boom', 'page' => '/'],
        ]])->assertStatus(202);

        $this->actingAsStaff($orgId);
        $response = $this->getJson('/api/v1/admin/qa/frontend-errors?limit=10')->assertOk();
        $this->assertCount(1, $response->json('data'));
        $this->assertSame('boom', $response->json('data.0.message'));

        // Тот же журнал попадает в экспортируемый QA-отчёт.
        $report = $this->getJson('/api/v1/admin/qa/report')->assertOk()->json();
        $this->assertArrayHasKey('frontend_errors', $report);
        $this->assertCount(1, $report['frontend_errors']);
    }
}
