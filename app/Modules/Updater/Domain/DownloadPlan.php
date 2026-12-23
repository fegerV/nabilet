<?php

declare(strict_types=1);

namespace Nabilet\Modules\Updater\Domain;

/**
 * Что делать с недокачанным архивом обновления (`.part` после прерванного
 * скачивания). Чистый домен: решение принимается по размеру, без сети и ФС.
 *
 * Правила:
 *   - превышение лимита (`max_bytes`) — отказ, а не «докачать и обрезать»;
 *   - частичный файл меньше ожидаемого размера — докачиваем с `Range`;
 *   - частичный файл не меньше ожидаемого — выбрасываем и качаем заново:
 *     доверять «почти полному» файлу нельзя, хэш всё равно проверяется после;
 *   - если ожидаемый размер неизвестен (0), частичный файл не переиспользуется.
 *
 * Хэш проверяется ПОСЛЕ докачивания в любом случае — план лишь экономит трафик
 * и место на диске виртуального хостинга.
 */
final class DownloadPlan
{
    public const ACTION_START = 'start';

    public const ACTION_RESUME = 'resume';

    public const ACTION_DISCARD = 'discard';

    public const ACTION_REJECT = 'reject';

    private function __construct(
        public readonly string $action,
        public readonly int $resumeFrom,
        public readonly string $message,
    ) {
    }

    public static function decide(int $expectedSize, int $partialSize, int $maxBytes): self
    {
        if ($expectedSize > $maxBytes || $partialSize > $maxBytes) {
            return new self(
                self::ACTION_REJECT,
                0,
                sprintf('Архив превышает лимит %d байт.', $maxBytes),
            );
        }

        if ($partialSize <= 0) {
            return new self(self::ACTION_START, 0, 'Скачивание с начала.');
        }

        if ($expectedSize <= 0 || $partialSize >= $expectedSize) {
            return new self(
                self::ACTION_DISCARD,
                0,
                'Частичный файл не пригоден для докачивания — скачивание с начала.',
            );
        }

        return new self(
            self::ACTION_RESUME,
            $partialSize,
            sprintf('Докачивание с %d байт.', $partialSize),
        );
    }

    public function shouldResume(): bool
    {
        return $this->action === self::ACTION_RESUME;
    }

    public function shouldDiscardPartial(): bool
    {
        return $this->action === self::ACTION_DISCARD || $this->action === self::ACTION_REJECT;
    }
}
