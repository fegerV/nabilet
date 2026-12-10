/**
 * Замеры по числу мест в схеме зала (AUD-025).
 *
 * Это НЕ замер Konva/браузера: измеряются чистые функции модели и
 * сериализации, которые можно воспроизводимо прогнать в CI. Замер
 * отрисовки сцены требует браузерного стенда и будет добавлен отдельно.
 */
import { bench, describe } from 'vitest'
import type { ESector } from '../../../resources/js/pages/hall-editor/editorTypes'
import { serializeSchema } from '../../../resources/js/pages/hall-editor/schemaSerialization'
import { buildGridSeats } from '../../../resources/js/pages/hall-editor/seatGeometry'

const SIZES = [500, 2000, 5000, 10000, 20000]

function sectorFor(count: number): ESector {
  const cols = Math.ceil(Math.sqrt(count))
  const rows = Math.ceil(count / cols)
  let seq = 0
  const seats = buildGridSeats(rows, cols, 0, () => `seat-${++seq}`).slice(0, count)
  return {
    id: 'bench-sector',
    name: 'Партер',
    priceMinor: 100000,
    x: 0,
    y: 0,
    seats,
    rowPrices: {},
    shape: 'grid',
    arcSpread: 120,
    arcBaseR: 200,
    arcRowGap: 24,
    arcOffsetX: 0,
    arcOffsetY: 0,
    type: 'seated',
  }
}

describe('seat model and serialization by seat count', () => {
  for (const size of SIZES) {
    const sector = sectorFor(size)
    const state = {
      canvasSize: { width: 4000, height: 4000 },
      sectors: [sector],
      statics: [],
      backgrounds: [],
    }

    bench(`serialize ${size} seats`, () => {
      serializeSchema(state)
    }, { iterations: 20 })
  }
})
