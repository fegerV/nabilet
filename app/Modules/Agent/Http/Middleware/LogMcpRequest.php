<?php

declare(strict_types=1);

namespace Nabilet\Modules\Agent\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Nabilet\Core\Support\Sha256Hex;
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

        // Этапы MCP в OAuth-журнале: authenticated (статус < 400), initialize,
        // tools/list, tools/call.
        if ($status < 400) {
            $method = $this->rpcMethod($request);
            $event = match ($method) {
                'initialize' => 'mcp.initialized',
                'tools/list' => 'mcp.tools_list',
                'tools/call' => 'mcp.tools_call',
                default => null,
            };
            if ($event !== null) {
                $this->recordOAuthAudit($event, $method, $request);
            }
            $this->recordOAuthAudit('mcp.authenticated', $method, $request);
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

    private function recordOAuthAudit(string $event, ?string $method, Request $request): void
    {
        try {
            DB::table('oauth_audit')->insert([
                'user_id' => $request->user()?->getAuthIdentifier(),
                'client_id_hash' => null,
                'event' => mb_substr($event, 0, 48),
                'details' => json_encode(['method' => $method]),
                'ip' => mb_substr((string) $request->ip(), 0, 64),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 512),
                'created_at' => now(),
            ]);
        } catch (\Throwable) {
            // Лог не должен ронять запрос.
        }
    }

    private function hash(string $value): string
    {
        return $value === '' ? '' : Sha256Hex::of($value);
    }
}
