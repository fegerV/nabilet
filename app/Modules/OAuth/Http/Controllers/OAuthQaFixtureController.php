<?php

declare(strict_types=1);

namespace Nabilet\Modules\OAuth\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Nabilet\Core\Errors\ValidationError;
use Nabilet\Modules\OAuth\Domain\RedirectUri;
use Nabilet\Modules\OAuth\Support\OAuthAuditService;
use Nabilet\Modules\OAuth\Support\OAuthIssuer;

/**
 * Эфемерная QA-фикстура CIMD/JWKS для staging-теста private_key_jwt.
 *
 * Документ и JWKS создаются только системным администратором и только вне
 * production. Хранятся в кеше ограниченное время (TTL 30 минут) по
 * случайному 128-битному идентификатору; приватный ключ на сервер не
 * попадает — только публичный JWK, сгенерированный в CI. Содержимое
 * фикстуры — тестовый CIMD-документ и публичный ключ, без секретов.
 */
final class OAuthQaFixtureController extends Controller
{
    private const TTL_SECONDS = 1800;
    private const ID_PATTERN = '/^[a-f0-9]{32}$/';

    public function create(Request $request): JsonResponse
    {
        if (app()->environment('production')) {
            throw new ValidationError(['environment' => ['QA-фикстуры OAuth запрещены на production.']]);
        }

        $validated = $request->validate([
            'stamp' => ['required', 'string', 'regex:/^[A-Za-z0-9-]{6,40}$/'],
            'redirect_uris' => ['required', 'array', 'min:1', 'max:5'],
            'redirect_uris.*' => ['required', 'string', 'max:2048'],
            'jwks' => ['required', 'array', 'min:1', 'max:10'],
        ]);
        foreach ((array) $validated['redirect_uris'] as $uri) {
            if (! RedirectUri::wellFormed((string) $uri)) {
                throw new ValidationError(['redirect_uris' => ['Некорректный redirect_uri.']]);
            }
        }
        $keys = [];
        foreach ((array) $validated['jwks'] as $key) {
            $keys[] = self::publicJwk($key);
        }

        $id = bin2hex(random_bytes(16));
        $base = OAuthIssuer::base();
        $clientId = $base . '/oauth/qa-fixtures/' . $id . '/client.json';
        $jwksUri = $base . '/oauth/qa-fixtures/' . $id . '/jwks.json';
        $stamp = (string) $validated['stamp'];

        $document = [
            'client_id' => $clientId,
            'client_name' => 'QA Staging OAuth CIMD ' . $stamp,
            'redirect_uris' => array_values(array_map('strval', (array) $validated['redirect_uris'])),
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'private_key_jwt',
            'token_endpoint_auth_methods_supported' => ['private_key_jwt'],
            'jwks_uri' => $jwksUri,
        ];

        Cache::put(self::cacheKey($id), [
            'stamp' => $stamp,
            'document' => $document,
            'jwks' => ['keys' => $keys],
        ], self::TTL_SECONDS);

        OAuthAuditService::record('qa.oauth_fixture.created', (int) $request->user()->getAuthIdentifier(), null, [
            'result' => 'ok',
            'fixture_id' => $id,
            'expires_in' => self::TTL_SECONDS,
        ], $request);

        return response()->json(['data' => [
            'id' => $id,
            'client_id' => $clientId,
            'jwks_uri' => $jwksUri,
            'expires_in' => self::TTL_SECONDS,
        ]], 201)->withHeaders(['Cache-Control' => 'no-store']);
    }

    public function delete(Request $request, string $id): JsonResponse
    {
        if (! preg_match(self::ID_PATTERN, $id)) {
            return $this->notFound();
        }
        if (app()->environment('production')) {
            throw new ValidationError(['environment' => ['QA-фикстуры OAuth запрещены на production.']]);
        }
        $existed = Cache::forget(self::cacheKey($id));
        OAuthAuditService::record('qa.oauth_fixture.deleted', (int) $request->user()->getAuthIdentifier(), null, [
            'result' => $existed ? 'ok' : 'noop',
            'fixture_id' => $id,
        ], $request);

        return response()->json(['data' => ['deleted' => $existed, 'id' => $id]])
            ->withHeaders(['Cache-Control' => 'no-store']);
    }

    public function clientDocument(string $id): JsonResponse
    {
        $fixture = $this->fixture($id);
        if ($fixture === null) {
            return $this->notFound();
        }

        return response()->json($fixture['document'])->withHeaders([
            'Cache-Control' => 'no-store',
            'Content-Type' => 'application/json',
        ]);
    }

    public function jwks(string $id): JsonResponse
    {
        $fixture = $this->fixture($id);
        if ($fixture === null) {
            return $this->notFound();
        }

        return response()->json($fixture['jwks'])->withHeaders([
            'Cache-Control' => 'no-store',
            'Content-Type' => 'application/json',
        ]);
    }

    /**
     * Принимаем только публичный RSA JWK: приватные компоненты (d, p, q,
     * dp, dq, qi) и любые лишние поля отклоняются.
     *
     * @return array{kty: string, kid: string, alg: string, use: string, n: string, e: string}
     */
    private static function publicJwk(mixed $key): array
    {
        if (! is_array($key) || ($key['kty'] ?? null) !== 'RSA') {
            throw new ValidationError(['jwks' => ['Ожидается публичный RSA JWK.']]);
        }
        foreach (['d', 'p', 'q', 'dp', 'dq', 'qi', 'oth'] as $private) {
            if (array_key_exists($private, $key)) {
                throw new ValidationError(['jwks' => ['Приватные компоненты JWK запрещены.']]);
            }
        }
        $kid = (string) ($key['kid'] ?? '');
        $n = (string) ($key['n'] ?? '');
        $e = (string) ($key['e'] ?? '');
        if ($kid === '' || preg_match('/^[A-Za-z0-9._-]{1,128}$/', $kid) !== 1
            || preg_match('/^[A-Za-z0-9_-]{32,1024}$/', $n) !== 1
            || preg_match('/^[A-Za-z0-9_-]{1,32}$/', $e) !== 1) {
            throw new ValidationError(['jwks' => ['Некорректные параметры публичного ключа.']]);
        }

        return ['kty' => 'RSA', 'kid' => $kid, 'alg' => 'RS256', 'use' => 'sig', 'n' => $n, 'e' => $e];
    }

    /** @return array{document: array<string, mixed>, jwks: array<string, mixed>}|null */
    private function fixture(string $id): ?array
    {
        if (! preg_match(self::ID_PATTERN, $id)) {
            return null;
        }
        $fixture = Cache::get(self::cacheKey($id));
        if (! is_array($fixture)
            || ! is_array($fixture['document'] ?? null)
            || ! is_array($fixture['jwks'] ?? null)) {
            return null;
        }

        /** @var array{document: array<string, mixed>, jwks: array<string, mixed>} $fixture */
        return $fixture;
    }

    private function notFound(): JsonResponse
    {
        return response()->json([
            'error' => ['code' => 'NOT_FOUND', 'message' => 'QA fixture not found.'],
        ], 404)->withHeaders(['Cache-Control' => 'no-store']);
    }

    private static function cacheKey(string $id): string
    {
        return 'qa_oauth_fixture:' . $id;
    }
}
