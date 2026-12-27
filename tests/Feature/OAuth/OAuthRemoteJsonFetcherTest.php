<?php

declare(strict_types=1);

namespace Tests\Feature\OAuth;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Nabilet\Modules\OAuth\Support\CimdNetworkPolicy;
use Nabilet\Modules\OAuth\Support\OAuthRemoteJsonFetcher;
use Tests\TestCase;

/**
 * Защищённый загрузчик CIMD/JWKS: SSRF, редиректы, лимиты, ошибки сети и
 * закрепление проверенного IP (защита от DNS rebinding).
 */
final class OAuthRemoteJsonFetcherTest extends TestCase
{
    private int $policyCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $calls = &$this->policyCalls;
        $this->app->instance(CimdNetworkPolicy::class, new class($calls) extends CimdNetworkPolicy {
            /** @param int $calls */
            public function __construct(private int &$calls) {}

            public function addresses(string $host): array
            {
                $this->calls++;
                $host = strtolower(trim($host, '[]'));
                if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
                    return parent::addresses($host);
                }

                return str_ends_with($host, '.invalid') ? [] : ['93.184.216.34'];
            }
        });
    }

    public function test_only_https_port_443_is_allowed(): void
    {
        Http::fake();

        foreach ([
            'http://public.test/client.json',
            'https://public.test:8443/client.json',
            'https://user:pass@public.test/client.json',
            'https://public.test/client.json#frag',
            'https://127.0.0.1/client.json',
            'https://10.0.0.1/client.json',
            'https://169.254.169.254/latest/meta-data',
            'ftp://public.test/client.json',
        ] as $url) {
            $result = OAuthRemoteJsonFetcher::fetchJson($url, 4096, 2);
            $this->assertFalse($result['ok'], $url);
            $this->assertSame('unsafe_host', $result['reason'] ?? null, $url);
        }
        Http::assertNothingSent();
    }

    public function test_dns_failure_is_closed_without_request(): void
    {
        Http::fake();

        $result = OAuthRemoteJsonFetcher::fetchJson('https://unresolvable.invalid/client.json', 4096, 2);
        $this->assertFalse($result['ok']);
        $this->assertSame('dns_or_transport_unavailable', $result['reason'] ?? null);
        Http::assertNothingSent();
    }

    public function test_redirect_to_internal_address_is_rejected_before_second_request(): void
    {
        Http::fakeSequence()
            ->push('', 302, ['Location' => 'http://127.0.0.1/admin/secret.json'])
            ->push(['client_id' => 'https://public.test/client.json'], 200);

        $result = OAuthRemoteJsonFetcher::fetchJson('https://public.test/client.json', 4096, 2);
        $this->assertFalse($result['ok']);
        $this->assertSame('unsafe_host', $result['reason'] ?? null);
        Http::assertSentCount(1);
    }

    public function test_public_redirect_is_followed(): void
    {
        Http::fakeSequence()
            ->push('', 302, ['Location' => '/moved.json'])
            ->push(['ok' => true], 200);

        $result = OAuthRemoteJsonFetcher::fetchJson('https://public.test/client.json', 4096, 2);
        $this->assertTrue($result['ok']);
        $this->assertSame(['ok' => true], $result['json'] ?? null);
        Http::assertSentCount(2);
    }

    public function test_too_many_redirects_are_rejected(): void
    {
        $sequence = Http::fakeSequence();
        for ($i = 0; $i < 6; $i++) {
            $sequence->push('', 302, ['Location' => 'https://public.test/loop' . $i . '.json']);
        }

        $result = OAuthRemoteJsonFetcher::fetchJson('https://public.test/start.json', 4096, 2);
        $this->assertFalse($result['ok']);
        $this->assertSame('too_many_redirects', $result['reason'] ?? null);
        Http::assertSentCount(4);
    }

    public function test_invalid_location_header_is_rejected(): void
    {
        Http::fakeSequence()
            ->push('', 302, ['Location' => ''])
            ->push(['ok' => true], 200);

        $result = OAuthRemoteJsonFetcher::fetchJson('https://public.test/client.json', 4096, 2);
        $this->assertFalse($result['ok']);
        $this->assertSame('unsafe_redirect', $result['reason'] ?? null);
        Http::assertSentCount(1);
    }

    public function test_invalid_json_is_rejected(): void
    {
        Http::fake(['https://public.test/client.json' => Http::response('not-json', 200)]);

        $result = OAuthRemoteJsonFetcher::fetchJson('https://public.test/client.json', 4096, 2);
        $this->assertFalse($result['ok']);
        $this->assertSame('invalid_json', $result['reason'] ?? null);
    }

    public function test_response_larger_than_limit_is_rejected(): void
    {
        Http::fake(['https://public.test/big.json' => Http::response(str_repeat('a', 5000), 200)]);

        $result = OAuthRemoteJsonFetcher::fetchJson('https://public.test/big.json', 2048, 2);
        $this->assertFalse($result['ok']);
        $this->assertSame('too_large', $result['reason'] ?? null);
    }

    public function test_non_success_status_is_reported_without_body(): void
    {
        Http::fake(['https://public.test/client.json' => Http::response('secret-body', 503)]);

        $result = OAuthRemoteJsonFetcher::fetchJson('https://public.test/client.json', 4096, 2);
        $this->assertFalse($result['ok']);
        $this->assertSame('http_503', $result['reason'] ?? null);
        $this->assertStringNotContainsString('secret-body', (string) json_encode($result));
    }

    public function test_timeout_and_connection_errors_are_controlled(): void
    {
        Http::fake(static function (): never {
            throw new ConnectionException('cURL error 28: Operation timed out');
        });

        $result = OAuthRemoteJsonFetcher::fetchJson('https://public.test/client.json', 4096, 2);
        $this->assertFalse($result['ok']);
        $this->assertSame('network_error', $result['reason'] ?? null);
    }

    public function test_host_is_resolved_once_and_pinned_to_checked_ip(): void
    {
        Http::fake(['https://public.test/client.json' => Http::response(['ok' => true], 200)]);

        $result = OAuthRemoteJsonFetcher::fetchJson('https://public.test/client.json', 4096, 2);
        $this->assertTrue($result['ok']);
        $this->assertSame(1, $this->policyCalls, 'DNS проверяется один раз за запрос');

        // Закрепление соединения: cURL не резолвит host заново (DNS rebinding).
        $this->assertSame(
            ['public.test:443:93.184.216.34'],
            OAuthRemoteJsonFetcher::curlResolveOption('public.test', '93.184.216.34')[CURLOPT_RESOLVE],
        );
        $this->assertSame(
            ['public.test:443:[2606:4700:4700::1111]'],
            OAuthRemoteJsonFetcher::curlResolveOption('public.test', '2606:4700:4700::1111')[CURLOPT_RESOLVE],
        );
        Http::assertSent(static fn ($request): bool => parse_url($request->url(), PHP_URL_HOST) === 'public.test');
    }
}
