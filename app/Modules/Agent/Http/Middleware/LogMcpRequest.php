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

        return $response;
    }

    private function hash(string $value): string
    {
        return $value === '' ? '' : Sha256Hex::of($value);
    }
}
