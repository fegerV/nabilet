/**
 * Раскладка зоны танцпола на координатной карте зала.
 *
 * Повод: рамка зоны была ЖЁСТКО 150×90 px, а подписи внутри — переменной длины
 * («5 000 ₽ · 150 билетов»). При крупных ценах и больших остатках строка
 * вылезала за пунктирную рамку: текст рисовался поверх мест и соседних
 * подписей. Проверено на банкетном зале (52 билета) — подпись цены и остатка
 * шире рамки уже там.
 *
 * Здесь размер рамки считается ПО ТЕКСТУ: сначала оценивается ширина самой
 * длинной строки, затем рамка растягивается под неё. Плюс цена и остаток
 * разнесены по отдельным строкам — так ширина перестаёт зависеть от разрядности
 * чисел (раньше «9 000 ₽ · 52 билетов» была одной строкой, а «1 200 000 ₽ ·
 * 100 000 билетов» — уже вдвое длиннее).
 *
 * Модуль чистый (никаких Vue/Konva), поэтому раскладка покрыта юнит-тестами.
 */

import { projectPoint, type FittedViewport } from './seatViewport'

/** Вертикальные смещения базовых линий строк от верхнего края рамки (px). */
export const DANCE_LINE_Y = {
  title: 25,
  price: 43,
  count: 60,
  hint: 78,
} as const

/** Размеры шрифтов строк — те же, что в шаблоне CoordSeatMap. */
export const DANCE_FONT = {
  title: 14,
  price: 12,
  count: 12,
  hint: 11,
} as const

/** Высота рамки: последняя строка (hint, 78) + запас на выносные элементы. */
export const DANCE_BOX_HEIGHT = 90

/** Горизонтальные внутренние отступы рамки (px с каждой стороны). */
export const DANCE_BOX_PAD_X = 18

/** Минимальная ширина рамки (px) — чтобы короткая подпись не выглядела обрезанной. */
export const DANCE_BOX_MIN_WIDTH = 150

/** Ниже этой высоты подсказка «клик — выбрать билеты» не помещается и скрывается. */
export const DANCE_ZONE_HINT_MIN_HEIGHT = DANCE_LINE_Y.hint + 4

/**
 * Оценка ширины строки в пикселях.
 *
 * Точное измерение требует canvas-метрик (`measureText`), недоступных до
 * монтирования, и зависит от фактически загруженного шрифта — рамка «прыгала»
 * бы между кадрами. Поэтому берём детерминированную оценку СВЕРХУ: средняя
 * ширина глифа кириллицы/цифры в системном sans-serif ≈ 0.62em. Оценка сверху
 * безопасна — рамка окажется чуть шире текста, но текст в неё гарантированно
 * поместится.
 */
export function estimateTextWidth(text: string, fontSize: number): number {
  return text.length * fontSize * 0.62
}

export interface DanceZoneText {
  title: string
  price: string
  count: string
  hint: string
}

export interface DanceZoneBox {
  x: number
  y: number
  w: number
  h: number
  /** Базовые линии строк в координатах холста. */
  titleY: number
  priceY: number
  countY: number
  hintY: number
  /** Ширина самой длинной строки — нужна тестам и диагностике. */
  textWidth: number
}

export interface DanceZoneOptions {
  /** Ширина холста: рамка не может быть шире него. */
  canvasWidth: number
  /** Верхний край рамки в координатах холста. */
  y: number
  padX?: number
  minWidth?: number
}

export interface DanceZonesOptions extends DanceZoneOptions {
  /** Горизонтальный зазор между рамками соседних зон (px). */
  gap?: number
}

/**
 * Рамки НЕСКОЛЬКИХ стоячих зон в одной нижней полосе.
 *
 * У события бывает больше одной admission-категории: у «Вавилона» это
 * «Танцпол + ранний вход» и обычный «Танцпол» — разные цены, разные остатки,
 * обе зоны продаются. Витрина же умела рисовать ровно одну (`inventory.find`)
 * и вторую категорию не показывала вовсе, то есть её билеты нельзя было
 * купить. Здесь полоса делится на равные слоты, а рамка каждой зоны
 * растягивается под свой текст и центрируется в своём слоте — при одной зоне
 * результат совпадает с `danceZoneLayout`.
 */
export function danceZonesLayout(texts: DanceZoneText[], options: DanceZonesOptions): DanceZoneBox[] {
  const n = texts.length
  if (n === 0) {
    return []
  }
  const gap = options.gap ?? 10
  const slot = (options.canvasWidth - gap * (n - 1)) / n
  const minWidth = Math.min(options.minWidth ?? DANCE_BOX_MIN_WIDTH, slot)
  return texts.map((text, i) => {
    const box = danceZoneLayout(text, {
      canvasWidth: slot,
      y: options.y,
      padX: options.padX,
      minWidth,
    })
    // x внутри слота → x на холсте.
    return { ...box, x: i * (slot + gap) + box.x }
  })
}


/**
 * Рамка зоны в точке, пришедшей из схемы зала (аудит 2026-11-25, 5.2).
 *
 * Легаси-версия витрины прибивала все standing-зоны к нижней полосе и
 * перекомпоновывала их поровну. Здесь положение берётся из нормализованных
 * координат схемы; размер по-прежнему считается по тексту, а рамка --
 * по центру заданной точки и не выходит за холст.
 */
export function danceZoneBoxAt(
  text: DanceZoneText,
  center: { x: number; y: number },
  options: { canvasWidth: number; canvasHeight: number; pad?: number },
): DanceZoneBox {
  const pad = options.pad ?? 12
  const sized = danceZoneLayout(text, {
    canvasWidth: options.canvasWidth,
    y: Math.max(pad, Math.min(options.canvasHeight - pad - DANCE_BOX_HEIGHT, center.y - DANCE_BOX_HEIGHT / 2)),
  })
  const x = Math.max(sized.w / 2 + pad, Math.min(options.canvasWidth - sized.w / 2 - pad, center.x))
  return { ...sized, x: x - sized.w / 2 }
}

/**
 * Рамка standing-зоны по ЕЁ ПРЯМОУГОЛЬНИКУ из схемы, а не по центру.
 *
 * В `metadata_json.standing_zone` x/y — верхний левый угол, а width/height —
 * размеры зоны (те же поля, что у статичного объекта в редакторе). Раньше
 * витрина читала только x/y и считала их центром, затем рисовала
 * текстовую рамку 180×90: на «Вавилоне» она съезжала влево-вверх и накрывала
 * столы 57–62 с их местами. Ширина/высота здесь обязательны: резерв для
 * текста больше не двигает физическую зону.
 */
export interface DanceZoneRect {
  x: number
  y: number
  w: number
  h: number
}

/**
 * Рамка из уже спроецированного прямоугольника. Размеры сохраняются, пока
 * помещаются в холст; текст центрируется по этой рамке.
 *
 * Подсказка рисуется только при достаточной высоте (`DANCE_ZONE_HINT_MIN_HEIGHT`):
 * у реальной зоны «Танцпол» высота ~78 px, и строка-подсказка уже не влезает.
 */
export function danceZoneBoxInRect(
  text: DanceZoneText,
  rect: DanceZoneRect,
  options: { canvasWidth: number; canvasHeight: number; pad?: number },
): DanceZoneBox {
  const pad = options.pad ?? 12
  const maxW = Math.max(1, options.canvasWidth - 2 * pad)
  const maxH = Math.max(1, options.canvasHeight - 2 * pad)
  const w = Math.min(Math.max(1, rect.w), maxW)
  const h = Math.min(Math.max(1, rect.h), maxH)
  const x = Math.min(Math.max(pad, rect.x), Math.max(pad, options.canvasWidth - pad - w))
  const y = Math.min(Math.max(pad, rect.y), Math.max(pad, options.canvasHeight - pad - h))
  const textWidth = Math.max(
    estimateTextWidth(text.title, DANCE_FONT.title),
    estimateTextWidth(text.price, DANCE_FONT.price),
    estimateTextWidth(text.count, DANCE_FONT.count),
    estimateTextWidth(text.hint, DANCE_FONT.hint),
  )

  return {
    x,
    y,
    w,
    h,
    titleY: y + DANCE_LINE_Y.title,
    priceY: y + DANCE_LINE_Y.price,
    countY: y + DANCE_LINE_Y.count,
    hintY: y + DANCE_LINE_Y.hint,
    textWidth,
  }
}

/** Геометрия standing-зоны из metadata_json (верхний левый угол + размеры). */
export interface DanceZoneGeometry {
  x: number
  y: number
  width: number
  height: number
}

/**
 * Спроецировать прямоугольник зоны тем же `fit`, что и места.
 *
 * Возвращает null, если ширина/высота не заданы (старые снимки metadata):
 * тогда компонент сохраняет прежнее поведение по центру.
 */
export function danceZoneBoxFromGeometry(
  text: DanceZoneText,
  geometry: DanceZoneGeometry,
  fit: FittedViewport,
  options: { canvasWidth: number; canvasHeight: number; pad?: number },
): DanceZoneBox | null {
  if (geometry.width <= 0 || geometry.height <= 0) return null

  const topLeft = projectPoint(geometry.x, geometry.y, fit)
  const bottomRight = projectPoint(geometry.x + geometry.width, geometry.y + geometry.height, fit)

  return danceZoneBoxInRect(
    text,
    { x: topLeft.x, y: topLeft.y, w: bottomRight.x - topLeft.x, h: bottomRight.y - topLeft.y },
    options,
  )
}

/**
 * Рамка зоны танцпола, растянутая под фактический текст.
 *
 * Рамка центрируется по холсту и ограничена его шириной: на узком холсте
 * подпись может не поместиться целиком, но за границы холста рамка не выйдет.
 */
export function danceZoneLayout(text: DanceZoneText, options: DanceZoneOptions): DanceZoneBox {
  const padX = options.padX ?? DANCE_BOX_PAD_X
  const minWidth = options.minWidth ?? DANCE_BOX_MIN_WIDTH

  const textWidth = Math.max(
    estimateTextWidth(text.title, DANCE_FONT.title),
    estimateTextWidth(text.price, DANCE_FONT.price),
    estimateTextWidth(text.count, DANCE_FONT.count),
    estimateTextWidth(text.hint, DANCE_FONT.hint),
  )

  const maxWidth = Math.max(minWidth, options.canvasWidth - padX * 2)
  // ceil, а не round: рамка не имеет права оказаться УЖЕ текста — ради этого
  // модуль и существует. Дробная ширина для SVG нормальна.
  const w = Math.ceil(Math.min(maxWidth, Math.max(minWidth, textWidth + padX * 2)))
  const y = options.y

  return {
    // Без округления: при нечётной ширине round смещал центр на 0.5 px, и
    // рамка переставала быть симметричной относительно холста.
    x: (options.canvasWidth - w) / 2,
    y,
    w,
    h: DANCE_BOX_HEIGHT,
    titleY: y + DANCE_LINE_Y.title,
    priceY: y + DANCE_LINE_Y.price,
    countY: y + DANCE_LINE_Y.count,
    hintY: y + DANCE_LINE_Y.hint,
    textWidth,
  }
}
