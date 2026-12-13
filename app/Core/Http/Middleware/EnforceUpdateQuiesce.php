<?php

declare(strict_types=1);

namespace Nabilet\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Nabilet\Core\Errors\AppError;
use Nabilet\Modules\Updater\Services\UpdateCheckpoint;
use Symfony\Component\HttpFoundation\Response;

/**
 * Останавливает НОВЫЕ коммерческие операции записи на время обновления.
 *
 * Проверка состояния БД без этого middleware лишь смотрит на момент времени:
 * между «окно чистое» и «файлы заменены» успевает прийти оплата. Пока активна
 * отметка обновления:
 *   - POST/PUT/PATCH/DELETE вне списка исключений получает 503 с кодом
 *     `UPDATE_IN_PROGRESS`;
 *   - платёжные вебхуки, вход, админка обновления и health остаются доступны,
 *     поэтому деньги и уведомления не теряются.
 *
 * Отметка самоистекает (см. `UpdateCheckpoint::gatedUntil`), поэтому падение
 * процесса не блокирует продажи навсегда.
 */
final class EnforceUpdateQuiesce
{
    public function __construct(private readonly UpdateCheckpoint $checkpoint)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->checkpoint->gateActive()) {
            return $next($request);
        }

        if (in_array(strtoupper($request->getMethod()), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return $next($request);
        }

        foreach ((array) config('updates.quiesce_exempt_prefixes', []) as $prefix) {
            if ($prefix !== '' && $request->is((string) $prefix)) {
                return $next($request);
            }
        }

        throw new AppError(
            'Идёт обновление системы. Операция не выполнена — повторите её через минуту; данные не потеряны.',
            'UPDATE_IN_PROGRESS',
            503,
        );
    }
}
