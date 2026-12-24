<?php

declare(strict_types=1);

namespace Nabilet\Modules\QA\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Nabilet\Core\Errors\ValidationError;
use Nabilet\Modules\QA\Support\FrontendErrorSanitizer;
use Nabilet\Modules\QA\Support\FrontendErrorStore;

/**
 * Приём ошибок фронтенда (window.onerror, unhandledrejection, ошибки HTTP).
 *
 * Публичный эндпоинт: ошибка может случиться у гостя до входа, а токена у
 * браузера нет. Защита — частота (throttle в маршруте), лимит размера пачки и
 * серверное обезличивание: на диск не попадают ни токены, ни e-mail, ни
 * телефоны, ни query-string. Никаких команд, SQL или путей клиент не передаёт —
 * только текст ошибки и путь страницы.
 */
final class FrontendErrorController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $errors = $request->input('errors');
        if (! is_array($errors) || $errors === [] || count($errors) > FrontendErrorSanitizer::MAX_BATCH) {
            throw new ValidationError(['errors' => [
                'Ожидается массив от 1 до ' . FrontendErrorSanitizer::MAX_BATCH . ' записей.',
            ]]);
        }

        $clean = [];
        foreach ($errors as $raw) {
            if (! is_array($raw)) {
                continue;
            }
            $entry = FrontendErrorSanitizer::entry($raw);
            if ($entry !== null) {
                $clean[] = $entry;
            }
        }
        if ($clean === []) {
            throw new ValidationError(['errors' => ['Ни одной корректной записи об ошибке.']]);
        }

        $stored = FrontendErrorStore::append($clean);

        return response()->json([
            'data' => [
                'accepted' => count($clean),
                'stored' => $stored,
            ],
        ], 202);
    }
}
