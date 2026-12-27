<?php

declare(strict_types=1);

namespace Nabilet\Modules\OAuth\Support;

use Illuminate\Http\Request;
use Nabilet\Core\Http\Middleware\AssignRequestId;
use Nabilet\Modules\OAuth\Models\OAuthAudit;

/**
 * Журнал OAuth-решений. В details попадают только whitelisted поля:
 * клиент (по хэшу), scopes, код ошибки, тип grant, ресурс, transaction_id и
 * request_id для сквозной корреляции. Токены, authorization code,
 * client_secret, code_verifier и state в журнал НЕ пишутся.
 */
final class OAuthAuditService
{
    private const ALLOWED = [
        'client_id_hash', 'scopes', 'error', 'reason', 'grant_type', 'resource',
        'result', 'transaction_id', 'request_id', 'method', 'endpoint', 'http_status',
    ];

    public static function record(
        string $event,
        ?int $userId,
        ?string $clientIdHash,
        array $details,
        ?Request $request = null,
    ): void {
        // Сквозная корреляция: один X-Request-Id связывает authorize, token и
        // MCP-вызовы в журнале. Значение уже санитизировано AssignRequestId.
        if ($request !== null && ! isset($details['request_id'])) {
            $requestId = $request->attributes->get(AssignRequestId::ATTRIBUTE);
            if (is_string($requestId) && $requestId !== '') {
                $details['request_id'] = $requestId;
            }
        }

        $safe = [];
        foreach (array_intersect_key($details, array_flip(self::ALLOWED)) as $key => $value) {
            $safe[$key] = is_scalar($value) ? mb_substr((string) $value, 0, 512) : $value;
        }

        try {
            OAuthAudit::query()->create([
                'user_id' => $userId,
                'client_id_hash' => $clientIdHash,
                'event' => mb_substr($event, 0, 48),
                'details' => $safe,
                'ip' => $request === null ? null : mb_substr((string) $request->ip(), 0, 64),
                'user_agent' => $request === null ? null : mb_substr((string) $request->userAgent(), 0, 512),
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            // Сбой журналирования не должен ломать авторизацию.
            \Illuminate\Support\Facades\Log::warning('OAuth audit write failed', [
                'event' => $event,
                'error' => get_class($e),
            ]);
        }
    }
}
