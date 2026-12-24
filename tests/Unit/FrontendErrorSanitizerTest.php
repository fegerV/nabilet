<?php

declare(strict_types=1);

namespace Nabilet\Tests\Unit;

use Nabilet\Modules\QA\Support\FrontendErrorSanitizer;
use Nabilet\Tests\Support\TestCase;

/**
 * Серверное обезличивание ошибок фронтенда.
 *
 * Журнал QA читает администратор и выгружает в отчёт, поэтому в запись не
 * должны попадать токены, e-mail, телефоны, номера карт, приватные ключи и
 * query-string. Правила детерминированные и проверяются без Laravel/БД.
 */
final class FrontendErrorSanitizerTest extends TestCase
{
    private function assertAbsent(string $needle, string $haystack): void
    {
        $this->assertFalse(str_contains($haystack, $needle), 'Найдено запрещённое значение: ' . $needle);
    }

    public function testTextRedactsSecretsAndPersonalData(): void
    {
        // Синтетический JWT собирается из частей, чтобы исходник не содержал
        // ни одного реального токена (сторож verify-secrets.php).
        $jwt = 'eyJhbGciOiJIUzI1NiJ9' . '.eyJzdWIiOiIxMjM0NTY3ODkwIn0' . '.abcdefghijkl';
        $raw = 'Failed GET https://site.test/event/1?token=abc123&email=buyer@example.test '
            . 'user buyer@example.test phone +7 (900) 123-45-67 card 4111111111111111 '
            . 'Authorization: Bearer ' . $jwt . ' '
            . 'password=hunter2 api_key: sk-live-12345 jwt ' . $jwt;

        $clean = FrontendErrorSanitizer::text($raw, FrontendErrorSanitizer::MAX_MESSAGE);

        $this->assertAbsent('buyer@example.test', $clean);
        $this->assertAbsent('900', $clean);
        $this->assertAbsent('4111111111111111', $clean);
        $this->assertAbsent('hunter2', $clean);
        $this->assertAbsent('sk-live-12345', $clean);
        $this->assertAbsent('token=abc123', $clean);
        $this->assertAbsent('eyJhbGciOiJIUzI1NiJ9', $clean);
        $this->assertStringContainsString('[email]', $clean);
        $this->assertStringContainsString('[phone]', $clean);
        $this->assertStringContainsString('[number]', $clean);
        $this->assertStringContainsString('[redacted]', $clean);
        $this->assertStringContainsString('[jwt]', $clean);
        $this->assertStringContainsString('[query-redacted]', $clean);
    }

    public function testPrivateKeyBlockIsReplacedWholesale(): void
    {
        // Заголовок PEM собирается из частей: это фикстура, а не приватный ключ.
        $begin = '-----BEGIN ' . 'PRIVATE KEY-----';
        $raw = "before\n{$begin}\nMIIEvQIBADANBgkqhkiG9w0BAQEFAASC\n-----END PRIVATE KEY-----\nafter";
        $clean = FrontendErrorSanitizer::text($raw, FrontendErrorSanitizer::MAX_MESSAGE);

        $this->assertStringContainsString('[private-key]', $clean);
        $this->assertAbsent('MIIEvQIBADANBgkqhkiG9w0BAQEFAASC', $clean);
        $this->assertAbsent('BEGIN PRIVATE KEY', $clean);
        $this->assertStringContainsString('before', $clean);
        $this->assertStringContainsString('after', $clean);
    }

    public function testTextIsBoundedAndStripsControlCharacters(): void
    {
        $clean = FrontendErrorSanitizer::text("bad\x00\x07 text " . str_repeat('x', 900), 100);

        $this->assertAbsent("\x00", $clean);
        $this->assertTrue(mb_strlen($clean) <= 101, 'length=' . mb_strlen($clean));
        $this->assertStringContainsString('…', $clean);
    }

    public function testPathKeepsOnlyPathnameWithoutQueryOrFragment(): void
    {
        $this->assertSame('/event/concert', FrontendErrorSanitizer::path('https://site.test/event/concert?token=abc#frag'));
        $this->assertSame('/admin/orders', FrontendErrorSanitizer::path('/admin/orders?page=2'));
        $this->assertSame('/assets/app.js', FrontendErrorSanitizer::path('https://cdn.site.test/assets/app.js?v=1'));
        $this->assertAbsent('buyer@example.test', FrontendErrorSanitizer::path('/buyer@example.test'));
        $this->assertStringContainsString('[email]', FrontendErrorSanitizer::path('/buyer@example.test'));
    }

    public function testEntryValidatesTypeMessageAndNormalizesFields(): void
    {
        $this->assertNull(FrontendErrorSanitizer::entry(['type' => 'unknown', 'message' => 'x']));
        $this->assertNull(FrontendErrorSanitizer::entry(['type' => 'error', 'message' => '   ']));

        $http = FrontendErrorSanitizer::entry([
            'type' => 'http',
            'method' => 'post',
            'path' => 'ignored',
            'status' => 500,
            'code' => 'INTERNAL',
            'request_id' => 'req-12345678',
            'page' => 'https://site.test/admin/orders?token=secret',
            'source' => '/api/v1/orders',
        ]);
        $this->assertNotNull($http);
        $this->assertSame('http', $http['type']);
        $this->assertSame('POST', $http['method']);
        $this->assertSame(500, $http['status']);
        $this->assertSame('req-12345678', $http['request_id']);
        $this->assertSame('/admin/orders', $http['page']);
        $this->assertSame('/api/v1/orders', $http['source']);

        $badId = FrontendErrorSanitizer::entry(['type' => 'error', 'message' => 'boom', 'request_id' => 'buyer@example.test']);
        $this->assertNotNull($badId);
        $this->assertSame('', $badId['request_id']);

        $bounded = FrontendErrorSanitizer::entry(['type' => 'error', 'message' => 'boom', 'line' => 99999999, 'column' => -5]);
        $this->assertNotNull($bounded);
        $this->assertSame(1_000_000, $bounded['line']);
        $this->assertSame(0, $bounded['column']);
    }

    public function testErrorEntryCarriesStackAndSource(): void
    {
        $entry = FrontendErrorSanitizer::entry([
            'type' => 'unhandledrejection',
            'message' => 'TypeError: x is undefined',
            'source' => 'https://site.test/assets/index-abc.js',
            'line' => 12,
            'column' => 34,
            'stack' => "TypeError: x is undefined\n    at https://site.test/assets/index-abc.js?token=abc:12:34",
        ]);

        $this->assertNotNull($entry);
        $this->assertSame('unhandledrejection', $entry['type']);
        $this->assertSame('/assets/index-abc.js', $entry['source']);
        $this->assertSame(12, $entry['line']);
        $this->assertSame(34, $entry['column']);
        $this->assertStringContainsString('[query-redacted]', $entry['stack']);
        $this->assertAbsent('token=abc', $entry['stack']);
    }
}
