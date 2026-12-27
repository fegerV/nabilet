<?php

declare(strict_types=1);

namespace Nabilet\Modules\Agent\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Nabilet\Core\Support\Sha256Hex;
use Nabilet\Modules\OAuth\Support\OAuthAuditService;
use Symfony\Component\HttpFoundation\Response;

/**
 * Безопасный журнал входящих MCP-запросов (диагностика внешних блокировок).
 *
 * Пишет только служебные сведения: маршрут, метод, статус, время обработки,
 * результат и хэши источника. НИКОГДА не пишет токены, секреты и тела
 * запросов. Хэши IP/user-agent дают возможность увидеть «всё с одного
 * источника» без хранения персональных данных.
 */
final class LogMcpRequest
{
    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route()?->uri();
        $start = hrtime(true);

        $response = $next($request);

        $durationMs = (int) ((hrtime(true) - $start) / 1_000_000);
        $status = $response->getStatusCode();
        $result = match (true) {
            $status >= 500 => 'failure',
            $status >= 400 => 'rejected',
            default => 'ok',
        };

        try {
            DB::table('mcp_request_logs')->insert([
                'route' => is_string($route) ? mb_substr($route, 0, 32) : null,
                'method' => $request->method(),
                'status' => $status,
                'duration_ms' => $durationMs,
                'result' => $result,
                'ip_hash' => $this->hash($request->ip() ?? ''),
                'user_agent_hash' => $this->hash((string) $request->userAgent()),
                'created_at' => now(),
            ]);
        } catch (\Throwable) {
            // Журнал не должен ронять сам MCP-запрос при недоступности БД.
        }

        // Этапы MCP в OAuth-журнале: authenticated, initialize, tools/list,
        // tools/call и отказ (без токена/прав). request_id и хэш клиента
        // связывают MCP-вызов с OAuth-выдачей токена без раскрытия секретов.
        // Только боевой /mcp: диагностический /mcp-test не работает с OAuth
        // и не должен создавать ложный статус «инструменты проверены».
        if ($route !== 'mcp') {
            return $response;
        }

        $method = $this->rpcMethod($request);
        $userId = $request->user()?->getAuthIdentifier();
        $clientHash = $this->oauthClientHash($request);

        if ($status < 400) {
            $safe = ['http_status' => $status, 'result' => 'ok'];
            if ($method !== null) {
                $safe['method'] = $method;
            }
            $event = match ($method) {
                'initialize' => 'mcp.initialized',
                'tools/list' => 'mcp.tools_list',
                'tools/call' => 'mcp.tools_call',
                default => null,
            };
            if ($event !== null) {
                OAuthAuditService::record($event, $userId !== null ? (int) $userId : null, $clientHash, $safe, $request);
            }
            OAuthAuditService::record('mcp.authenticated', $userId !== null ? (int) $userId : null, $clientHash, $safe, $request);
        } else {
            $safe = ['http_status' => $status, 'error' => $this->rejectionReason($status)];
            if ($method !== null) {
                $safe['method'] = $method;
            }
            OAuthAuditService::record('mcp.request_rejected', $userId !== null ? (int) $userId : null, $clientHash, $safe, $request);
        }

        return $response;
    }

    /** JSON-RPC метод из тела запроса (безопасно, без секретов). */
    private function rpcMethod(Request $request): ?string
    {
        $raw = (string) $request->getContent();
        $data = json_decode($raw, true);
        if (is_array($data) && isset($data['method']) && is_string($data['method'])) {
            return mb_substr($data['method'], 0, 64);
        }

        return null;
    }

    private function oauthClientHash(Request $request): ?string
    {
        $row = $request->attributes->get('oauth_access_token');
        if (is_object($row) && isset($row->client_id_hash) && is_string($row->client_id_hash) && $row->client_id_hash !== '') {
            return $row->client_id_hash;
        }

        return null;
    }

    private function rejectionReason(int $status): string
    {
        return match ($status) {
            401 => 'unauthenticated',
            403 => 'forbidden',
            404 => 'not_found',
            405 => 'method_not_allowed',
            419 => 'csrf_expired',
            429 => 'rate_limited',
            default => $status >= 500 ? 'server_error' : 'rejected',
        };
    }

    private function hash(string $value): string
    {
        return $value === '' ? '' : Sha256Hex::of($value);
    }
}
