<?php

declare(strict_types=1);

namespace Nabilet\Modules\Venues\Halls\Domain;

/**
 * Универсальный геометрический валидатор схемы зала.
 *
 * Проверяет реальные габариты объектов (x/y + width/height, место — квадрат
 * 16×16 px), а не только координаты их центров:
 *
 *  - ошибки (сохранение блокируется):
 *      · посадочное место пересекает танцпол (standing-зону) или другой
 *        твёрдый объект (сцена, стол);
 *      · место или объект выходит за границы холста;
 *      · танцпол пересекается с другим твёрдым объектом;
 *  - предупреждения (сохранение не блокируют):
 *      · проход между местом и танцполом уже допустимого минимума
 *        (`nabilet.hall.min_passage_px`, по умолчанию 24 px).
 *
 * Валидатор чистый: не читает БД и не меняет payload. Он работает только с
 * редакторским форматом (координаты мест — локальные внутри сектора +
 * смещение сектора), потому что только там есть однозначная геометрия
 * в пикселях холста.
 */
final class HallGeometryValidator
{
    /** Размер места на холсте (совпадает с SEAT в seatGeometry.ts). */
    public const SEAT_SIZE = 16.0;

    /** Минимальный проход по умолчанию, px холста. */
    public const DEFAULT_MIN_PASSAGE = 24.0;

    /** Виды объектов, которые нельзя пересекать местам и танцполу. */
    private const SOLID_KINDS = ['standing', 'stage', 'table'];

    /**
     * @param  array<string, mixed>  $payload
     * @return array{
     *     errors: array<string, list<string>>,
     *     warnings: array<string, list<string>>,
     *     objects: list<array{id: string, field: string}>
     * }
     */
    public function validate(array $payload, ?float $minPassage = null): array
    {
        if ($minPassage === null) {
            // Валидатор вызывается и вне загруженного Laravel-приложения
            // (например, из чистых PHPUnit-тестов конвертера), поэтому
            // конфигурация читается только если контейнер её содержит.
            $configured = self::DEFAULT_MIN_PASSAGE;
            try {
                if (function_exists('app') && app()->bound('config')) {
                    $configured = app()->make('config')->get('nabilet.hall.min_passage_px', self::DEFAULT_MIN_PASSAGE);
                }
            } catch (\Throwable) {
                $configured = self::DEFAULT_MIN_PASSAGE;
            }
            $minPassage = is_numeric($configured) ? (float) $configured : self::DEFAULT_MIN_PASSAGE;
        }
        if ($minPassage < 0.0) {
            $minPassage = 0.0;
        }

        $errors = [];
        $warnings = [];
        $objects = [];

        $canvas = is_array($payload['canvas'] ?? null) ? $payload['canvas'] : [];
        $canvasW = is_numeric($canvas['width'] ?? null) && (float) $canvas['width'] > 0
            ? (float) $canvas['width']
            : null;
        $canvasH = is_numeric($canvas['height'] ?? null) && (float) $canvas['height'] > 0
            ? (float) $canvas['height']
            : null;

        $staticObjects = is_array($payload['staticObjects'] ?? null) ? $payload['staticObjects'] : [];
        $solids = [];
        $zones = [];

        foreach ($staticObjects as $i => $object) {
            if (! is_array($object)) {
                continue;
            }
            $kind = (string) ($object['kind'] ?? '');
            if (! in_array($kind, self::SOLID_KINDS, true)) {
                continue;
            }
            $rect = $this->rectOf($object);
            if ($rect === null) {
                continue;
            }
            $solid = [
                'index' => $i,
                'kind' => $kind,
                'id' => (string) ($object['id'] ?? "index:$i"),
                'rect' => $rect,
            ];
            $solids[] = $solid;
            if ($kind === 'standing') {
                $zones[] = $solid;
            }

            if ($canvasW !== null && $canvasH !== null && ! $this->inside($rect, $canvasW, $canvasH)) {
                $field = "staticObjects.$i.bounds";
                $errors[$field] = ['Объект выходит за границы зала.'];
                $objects[] = ['id' => $solid['id'], 'field' => $field];
            }
        }

        // Танцпол не должен пересекаться с другими твёрдыми объектами.
        $solidCount = count($solids);
        for ($a = 0; $a < $solidCount; $a++) {
            for ($b = $a + 1; $b < $solidCount; $b++) {
                if ($solids[$a]['kind'] !== 'standing' && $solids[$b]['kind'] !== 'standing') {
                    continue;
                }
                if (! $this->intersects($solids[$a]['rect'], $solids[$b]['rect'])) {
                    continue;
                }
                $later = $solids[$b];
                $field = "staticObjects.{$later['index']}.overlap";
                $errors[$field] = [sprintf(
                    'Объект «%s» пересекает %s.',
                    $later['kind'],
                    $solids[$a]['kind'] === 'standing' ? 'танцпол' : $solids[$a]['kind'],
                )];
                $objects[] = ['id' => $later['id'], 'field' => $field];
            }
        }

        $sectors = is_array($payload['sectors'] ?? null) ? $payload['sectors'] : [];
        foreach ($sectors as $i => $sector) {
            if (! is_array($sector) || ! is_array($sector['seats'] ?? null)) {
                continue;
            }
            $offsetX = is_numeric($sector['x'] ?? null) ? (float) $sector['x'] : 0.0;
            $offsetY = is_numeric($sector['y'] ?? null) ? (float) $sector['y'] : 0.0;

            foreach ($sector['seats'] as $j => $seat) {
                if (! is_array($seat)
                    || ! is_numeric($seat['x'] ?? null)
                    || ! is_numeric($seat['y'] ?? null)
                    || ! is_finite((float) $seat['x'])
                    || ! is_finite((float) $seat['y'])) {
                    continue;
                }
                $rect = [
                    'x0' => $offsetX + (float) $seat['x'],
                    'y0' => $offsetY + (float) $seat['y'],
                    'x1' => $offsetX + (float) $seat['x'] + self::SEAT_SIZE,
                    'y1' => $offsetY + (float) $seat['y'] + self::SEAT_SIZE,
                ];
                $field = "sectors.$i.seats.$j.position";

                if ($canvasW !== null && $canvasH !== null && ! $this->inside($rect, $canvasW, $canvasH)) {
                    $errors[$field][] = 'Место выходит за границы зала.';
                    $objects[] = ['id' => (string) ($seat['id'] ?? $field), 'field' => $field];
                    continue;
                }

                $blocked = false;
                foreach ($solids as $solid) {
                    if (! $this->intersects($rect, $solid['rect'])) {
                        continue;
                    }
                    $label = $solid['kind'] === 'standing' ? 'танцпол' : $solid['kind'];
                    $errors[$field][] = sprintf(
                        'Место пересекает %s (%s).',
                        $label,
                        $solid['id'],
                    );
                    $objects[] = ['id' => (string) ($seat['id'] ?? $field), 'field' => $field];
                    $blocked = true;
                    break;
                }
                if ($blocked) {
                    continue;
                }

                // Предупреждение: проход до танцпола уже допустимого минимума.
                if ($minPassage > 0.0 && $zones !== []) {
                    $nearest = null;
                    foreach ($zones as $zone) {
                        $gap = $this->gap($rect, $zone['rect']);
                        if ($nearest === null || $gap < $nearest) {
                            $nearest = $gap;
                        }
                    }
                    if ($nearest !== null && $nearest > 0.0 && $nearest < $minPassage) {
                        $warnings[$field][] = sprintf(
                            'Слишком узкий проход до танцпола: %.1f px (минимум %.1f px).',
                            $nearest,
                            $minPassage,
                        );
                    }
                }
            }
        }

        return ['errors' => $errors, 'warnings' => $warnings, 'objects' => $objects];
    }

    /**
     * Прямоугольник объекта в координатах холста. Учитывает поворот:
     * берётся описывающий axis-aligned прямоугольник повёрнутой фигуры.
     *
     * @param  array<string, mixed>  $object
     * @return array{x0: float, y0: float, x1: float, y1: float}|null
     */
    private function rectOf(array $object): ?array
    {
        if (! is_numeric($object['x'] ?? null) || ! is_numeric($object['y'] ?? null)) {
            return null;
        }
        $width = is_numeric($object['width'] ?? null) ? (float) $object['width'] : 0.0;
        $height = is_numeric($object['height'] ?? null) ? (float) $object['height'] : 0.0;
        if ($width <= 0.0 || $height <= 0.0) {
            return null;
        }
        $x = (float) $object['x'];
        $y = (float) $object['y'];
        $rotation = is_numeric($object['rotation'] ?? null) ? (float) $object['rotation'] : 0.0;
        if (abs($rotation) > 0.0001) {
            $rad = deg2rad($rotation);
            $cos = abs(cos($rad));
            $sin = abs(sin($rad));
            $cx = $x + $width / 2.0;
            $cy = $y + $height / 2.0;
            $rotatedWidth = $width * $cos + $height * $sin;
            $rotatedHeight = $width * $sin + $height * $cos;
            $x = $cx - $rotatedWidth / 2.0;
            $y = $cy - $rotatedHeight / 2.0;
            $width = $rotatedWidth;
            $height = $rotatedHeight;
        }

        return ['x0' => $x, 'y0' => $y, 'x1' => $x + $width, 'y1' => $y + $height];
    }

    /** @param array{x0: float, y0: float, x1: float, y1: float} $rect */
    private function inside(array $rect, float $canvasW, float $canvasH): bool
    {
        $epsilon = 0.001;

        return $rect['x0'] >= -$epsilon
            && $rect['y0'] >= -$epsilon
            && $rect['x1'] <= $canvasW + $epsilon
            && $rect['y1'] <= $canvasH + $epsilon;
    }

    /**
     * @param array{x0: float, y0: float, x1: float, y1: float} $a
     * @param array{x0: float, y0: float, x1: float, y1: float} $b
     */
    private function intersects(array $a, array $b): bool
    {
        return $a['x0'] < $b['x1']
            && $a['x1'] > $b['x0']
            && $a['y0'] < $b['y1']
            && $a['y1'] > $b['y0'];
    }

    /**
     * Расстояние между непересекающимися прямоугольниками (0 — касание/пересечение).
     *
     * @param array{x0: float, y0: float, x1: float, y1: float} $a
     * @param array{x0: float, y0: float, x1: float, y1: float} $b
     */
    private function gap(array $a, array $b): float
    {
        $dx = max($b['x0'] - $a['x1'], $a['x0'] - $b['x1'], 0.0);
        $dy = max($b['y0'] - $a['y1'], $a['y0'] - $b['y1'], 0.0);

        return sqrt($dx * $dx + $dy * $dy);
    }
}
