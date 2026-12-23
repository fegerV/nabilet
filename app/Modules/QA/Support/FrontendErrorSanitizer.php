<?php

declare(strict_types=1);

namespace Nabilet\Modules\QA\Support;

use Nabilet\Core\Support\Text;

/**
 * Обезличивание ошибок фронтенда до записи в журнал QA.
 *
 * Браузер присылает `message`, `stack`, `source` и URL страницы — в них
 * попадают токены из URL, e-mail покупателя в тексте ошибки валидации,
 * телефоны, номера карт и куски query-string. Журнал QA читает администратор
 * и выгружает отчёт, поэтому правило одно: на диск попадает только
 * обезличенный текст. Санитайзер стоит НА СЕРВЕРЕ (клиентский — лишь
 * дублирующая защита), потому что клиент можно обойти.
 *
 * Правила намеренно консервативные и детерминированные (без БД, без Laravel):
 *   - управляющие символы вырезаются, длина ограничена;
 *   - приватные ключи, JWT, Bearer-токены, `token=…`, `password=…` и т.п.
 *     заменяются маркерами `[private-key]`, `[jwt]`, `[redacted]`;
 *   - e-mail → `[email]`, телефон → `[phone]`, длинные числа (карта) → `[number]`;
 *   - query-string и фрагмент из URL выбрасываются: остаётся только путь;
 *   - `request_id` пропускается только в формате идентификатора запроса.
 */
final class FrontendErrorSanitizer
{
    public const MAX_MESSAGE = 500;
    public const MAX_STACK = 2000;
    public const MAX_BATCH = 20;
    public const MAX_PATH = 200;

    /** Допустимые типы записей: ошибки окна, отклонённые промисы, ошибки HTTP. */
    public const TYPES = ['error', 'unhandledrejection', 'http'];

    /**
     * Нормализовать одну запись. Возвращает null, если запись непригодна
     * (неизвестный тип или пустое сообщение у не-HTTP ошибки).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>|null
     */
    public static function entry(array $input): ?array
    {
        $type = strtolower(trim((string) ($input['type'] ?? '')));
        if (! in_array($type, self::TYPES, true)) {
            return null;
        }

        $message = self::text((string) ($input['message'] ?? ''), self::MAX_MESSAGE);
        if ($type !== 'http' && $message === '') {
            return null;
        }

        $method = strtoupper((string) preg_replace('/[^A-Za-z]/', '', (string) ($input['method'] ?? '')));
        $method = substr($method, 0, 8);

        return [
            'type' => $type,
            'message' => $message,
            'page' => self::path((string) ($input['page'] ?? '')),
            'source' => self::path((string) ($input['source'] ?? '')),
            'line' => self::boundedInt($input['line'] ?? null),
            'column' => self::boundedInt($input['column'] ?? null),
            'stack' => self::text((string) ($input['stack'] ?? ''), self::MAX_STACK),
            'method' => $method,
            'status' => self::boundedInt($input['status'] ?? null),
            'code' => self::text((string) ($input['code'] ?? ''), 64),
            'request_id' => self::requestId((string) ($input['request_id'] ?? '')),
            'at' => self::text((string) ($input['at'] ?? ''), 40),
        ];
    }

    /**
     * Обезличить произвольный текст.
     */
    public static function text(string $raw, int $limit): string
    {
        // Управляющие символы (кроме обычных пробелов/переводов строк) не нужны
        // и мешают читать журнал; \r\n нормализуем в \n.
        $value = str_replace(["\r\n", "\r"], "\n", $raw);
        // Класс управляющих символов — единственный владелец `Text`.
        // Байтовый режим (unicode=false), как в MatrixMessage: не падает на
        // невалидной UTF-8 из браузерного сообщения.
        $value = Text::stripControlChars($value, false);

        // Приватный ключ целиком (многострочный блок) — до построчных правил.
        $value = (string) preg_replace(
            '/-----BEGIN [A-Z ]*PRIVATE KEY-----.*?(?:-----END [A-Z ]*PRIVATE KEY-----|$)/s',
            '[private-key]',
            $value
        );

        // JWT (три base64url-сегмента) — заголовок/полезная нагрузка не должны утечь.
        $value = (string) preg_replace('/\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\b/', '[jwt]', $value);

        // Authorization: Bearer <token> и голый Bearer.
        $value = (string) preg_replace('/\bBearer\s+[A-Za-z0-9._~+\/=-]{8,}/i', 'Bearer [redacted]', $value);

        // Параметры «секрет = значение» (query-string, JSON, текст ошибки).
        $value = (string) preg_replace(
            '/\b(access_token|refresh_token|id_token|token|password|passwd|secret|api[_-]?key|apikey|authorization|session|cookie|x-cart-token|x-install-key|x-xsrf-token)\b(\s*[:=]\s*)("[^"]*"|\'[^\']*\'|[^\s&,;"\']+)/i',
            '$1$2[redacted]',
            $value
        );

        // URL с query-string: оставляем путь, query отбрасываем.
        $value = (string) preg_replace('#(https?://[^\s?\#]+)[?\#][^\s]*#i', '$1?[query-redacted]', $value);

        // E-mail, телефон, длинные числа (номер карты/длинный идентификатор).
        $value = (string) preg_replace('/\b[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}\b/u', '[email]', $value);
        $value = (string) preg_replace('/(?:\+7|\b8)[\s\-()]*\d{3}[\s\-()]*\d{3}[\s\-]*\d{2}[\s\-]*\d{2}\b/u', '[phone]', $value);
        $value = (string) preg_replace('/\b\d{13,19}\b/', '[number]', $value);

        // Схлопываем повторяющиеся пустые строки и хвостовые пробелы.
        $value = trim((string) preg_replace("/\n{3,}/", "\n\n", $value));

        if (mb_strlen($value) > $limit) {
            $value = mb_substr($value, 0, $limit) . '…';
        }

        return $value;
    }

    /**
     * Только путь URL/скрипта: без схемы, хоста, query и фрагмента.
     */
    public static function path(string $raw): string
    {
        $value = trim($raw);
        if ($value === '') {
            return '';
        }
        $parts = parse_url($value);
        $path = is_array($parts) && isset($parts['path']) ? (string) $parts['path'] : $value;
        // Если parse_url не нашёл путь (например, «/event/foo?x=1» без схемы),
        // отрезаем query и фрагмент вручную.
        $path = (string) preg_replace('/[?#].*$/', '', $path);
        if ($path === '' || $path[0] !== '/') {
            $path = '/' . ltrim($path, '/');
        }
        $path = self::text($path, self::MAX_PATH);

        return $path;
    }

    public static function requestId(string $raw): string
    {
        $value = trim($raw);
        if ($value === '' || preg_match('/^[A-Za-z0-9._-]{8,64}$/', $value) !== 1) {
            return '';
        }
        // Похоже на e-mail или содержит секретоподобный префикс — не принимаем.
        if (str_contains($value, '@')) {
            return '';
        }

        return $value;
    }

    private static function boundedInt(mixed $raw): ?int
    {
        if ($raw === null || $raw === '' || ! is_numeric($raw)) {
            return null;
        }
        $value = (int) $raw;

        return max(0, min(1_000_000, $value));
    }
}
