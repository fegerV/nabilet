<script setup lang="ts">
/**
 * Редактор схем залов.
 *
 * Здесь работают долго и кропотливо, поэтому интерфейс подчинён одной идее:
 * ни одно состояние схемы не должно оставаться «в голове». Отсюда решения:
 *
 *  1. Версия всегда видна. Опубликованная схема неизменяема (ТЗ §6) — статус
 *     «черновик / опубликовано» это не подпись, а режим работы: в опубликованной
 *     версии инструменты редактирования физически отключаются.
 *  2. Инструменты слева, свойства справа, холст посередине — раскладка из
 *     любого графического редактора, учить интерфейс заново не надо.
 *  3. Генератор рядов, а не расстановка мест руками: зал на 400 мест рисуется
 *     тремя числами, а не четырьмястами кликов.
 *  4. Каждое изменение автосохраняется через 500 ms (ТЗ §52) и обратимо:
 *     удаление сектора через отмену, а не «ой, сейчас перерисую».
 */
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import { onBeforeRouteLeave, onBeforeRouteUpdate, useRouter, useRoute } from 'vue-router'
import Konva from 'konva'
import NButton from '@/components/ui/NButton.vue'
import NInput from '@/components/ui/NInput.vue'
import NSelect from '@/components/ui/NSelect.vue'
import NBadge from '@/components/ui/NBadge.vue'
import NSegmented from '@/components/ui/NSegmented.vue'
import { useUiStore } from '@/stores/ui'
import { humanSize, money, plural, rowsLabel, seatsLabel, time } from '@/lib/format'
import { buildSeatPricePalette, effectiveSeatPrice } from '@/lib/hall'
import { minorToRub, rubToMinor } from '@/lib/money'
import { cn } from '@/lib/cn'
import { ApiError, get, send } from '@/lib/api'
import { usePersistedRef } from '@/lib/usePersistedRef'
import type {
  Autosave,
  EBackground,
  ESeat,
  ESector,
  EStatic,
  SeatKind,
  SectorShape,
  StaticKind,
  Tool,
} from './editorTypes'
import {
  GAP,
  ROW_GAP,
  SEAT,
  alignSeats,
  applySeatStep,
  appendRowToSector,
  arcLayoutParams,
  buildArcSeats,
  buildGridSeats,
  buildTableSeats,
  alignTableSeatsEvenly,
  arcSeatXY,
  deleteRow,
  distributeSeats,
  findFreeSeatPosition,
  insertRowAfter,
  rebuildTableSeats,
  reflowRowsAfterMove,
  renumberAllSeats,
  rowNumbers,
  rowStepOf,
  seatStepOf,
  seatsInRow,
  tableLayout,
  type AlignEdge,
} from './seatGeometry'
import { unwrapSchemaRoot } from './schemaImport'
import {
  bbox,
  danceZoneFor,
  parseSchemaPayload,
  serializeSchema,
  validateSchema,
} from './schemaSerialization'
import { useEditorHistory } from './useEditorHistory'
import { useEditorRequestToken } from './composables/useEditorRequestToken'
import {
  BACKGROUND_MAX_DATA_URL_BYTES,
  backgroundDataUrlBytes,
  clampFloatOrNull,
  clampIntOrNull,
  normalizeRotation,
  priceRubField,
  requiredNonNegativeError,
  roundOrNull,
  rowPriceError,
} from './hallEditorFields'

/* ── Константы ─────────────────────────────────────────────────────── */

const ui = useUiStore()

/** Границы масштаба холста: ниже 40 % места неразличимы, выше 240 % — избыточно. */
const MIN_ZOOM = 0.4
const MAX_ZOOM = 2.4

/* ── Инструменты (§47) ─────────────────────────────────────────────── */

/**
 * Инструменты (§47). `key` — одиночная горячая клавиша: набор из двенадцати
 * инструментов мышью — это двенадцать промахов; клавиша выбирает инструмент
 * мгновенно и не требует искать кнопку глазами.
 */
const TOOLS: { value: Tool; label: string; icon: string; hint: string; key?: string }[] = [
  { value: 'select', label: 'Выделение', icon: '↖', hint: 'Клик или рамка — выделить', key: 'V' },
  { value: 'pan', label: 'Панорама', icon: '✋', hint: 'Тяните холст, чтобы двигать вид', key: 'H' },
  { value: 'zoom', label: 'Масштаб', icon: '🔍', hint: 'Клик приближает, Alt+клик — отдаляет', key: 'Z' },
  { value: 'seat', label: 'Место', icon: '▪', hint: 'Клик в секторе — добавить место', key: 'S' },
  { value: 'row', label: 'Ряд', icon: '▤', hint: 'Добавить ряд к выбранному сектору', key: 'R' },
  { value: 'sector', label: 'Сектор', icon: '▣', hint: 'Тяните прямоугольник — создать сектор', key: 'B' },
  { value: 'table', label: 'Стол', icon: '◫', hint: 'Клик — создать банкетный стол с местами', key: 'T' },
  { value: 'standing', label: 'Standing', icon: '▦', hint: 'Тяните прямоугольник — стоячая зона', key: 'G' },
  { value: 'text', label: 'Текст', icon: 'T', hint: 'Клик — поставить подпись', key: 'X' },
  { value: 'image', label: 'Фон', icon: '🖼', hint: 'Загрузить PNG/JPG/WEBP/SVG под схемой', key: 'I' },
  { value: 'stage', label: 'Сцена', icon: '▬', hint: 'Клик — поставить сцену', key: 'C' },
  { value: 'entrance', label: 'Вход', icon: '↗', hint: 'Клик — поставить вход', key: 'E' },
]

/** Группы превращают длинный список значков в понятные шаги работы. */
const TOOL_GROUPS = [
  { label: 'Просмотр и выбор', values: ['select', 'pan', 'zoom'] as Tool[] },
  { label: 'Места и зоны', values: ['sector', 'row', 'seat', 'table', 'standing'] as Tool[] },
  { label: 'Подписи и ориентиры', values: ['stage', 'entrance', 'text', 'image'] as Tool[] },
].map((group) => ({ ...group, tools: TOOLS.filter((item) => group.values.includes(item.value)) }))

/** Выбранный инструмент одним объектом — для подписи в тулбаре холста. */
const currentTool = computed(() => TOOLS.find((t) => t.value === tool.value))

/** Выбор инструмента из панели: фон открывает диалог файла, остальные — нет. */
function selectTool(value: Tool): void {
  tool.value = value
  if (overlayPanels.value) {
    showTools.value = false
    showInspector.value = false
  }
  if (value === 'image') triggerImageUpload()
}

const generatorPanel = ref<HTMLElement | null>(null)
async function openSectorGenerator(): Promise<void> {
  tool.value = 'select'
  if (overlayPanels.value) showTools.value = false
  showInspector.value = true
  await nextTick()
  generatorPanel.value?.scrollIntoView({ block: 'nearest' })
}

const canvasInstruction = computed(() => {
  if (tool.value === 'select') return 'Чтобы переместить место, зажмите его мышью и перетащите. Несколько мест: обведите рамкой на пустом холсте и тяните за одно из выделенных. Клик по месту открывает его свойства.'
  if (tool.value === 'seat') return sectors.value.length
    ? 'Щёлкните в секторе там, где нужно новое место. Каждый клик добавляет ещё одно. Для перемещения вернитесь в «Выбрать / переместить».'
    : 'Сначала нажмите «Новый сектор» и задайте число рядов и мест. После этого можно добавлять отдельные места кликом.'
  if (tool.value === 'pan') return 'Зажмите пустую область и тяните, чтобы передвинуть вид схемы. Для перемещения самих мест выберите «Выбрать / переместить».'
  if (tool.value === 'row') return 'Выберите сектор по его названию в списке слева. Затем нажмите «Добавить ряд» над холстом.'
  return currentTool.value?.hint ?? ''
})

/** Подписи видов статики для панели свойств (§47). */
const STATIC_KIND_LABELS: Record<StaticKind, string> = {
  stage: 'Сцена',
  entrance: 'Вход',
  label: 'Текст',
  text: 'Текст',
  table: 'Стол',
  standing: 'Стоячая зона',
}

/** Кнопки выравнивания выделенных мест: край/центр по обеим осям. */
const ALIGN_ACTIONS: { edge: AlignEdge; label: string; hint: string }[] = [
  { edge: 'left', label: '⇤ Влево', hint: 'Прижать к левому краю выделения' },
  { edge: 'center-x', label: '↔ Центр X', hint: 'Выровнять по центру по горизонтали' },
  { edge: 'right', label: 'Вправо ⇥', hint: 'Прижать к правому краю выделения' },
  { edge: 'top', label: '⤒ Вверх', hint: 'Прижать к верхнему краю выделения' },
  { edge: 'center-y', label: '↕ Центр Y', hint: 'Выровнять по центру по вертикали' },
  { edge: 'bottom', label: 'Вниз ⤓', hint: 'Прижать к нижнему краю выделения' },
]

/* ── Состояние схемы ───────────────────────────────────────────────── */

const sectors = ref<ESector[]>([])
const statics = ref<EStatic[]>([])
const backgrounds = ref<EBackground[]>([])
// Размер документа не зависит от окна, сворачивания панелей и масштаба просмотра.
const canvasSize = ref({ width: 900, height: 520 })
const viewportSize = ref({ width: 900, height: 520 })
const isPublishing = ref(false)
const isLeaving = ref(false)
const isImporting = ref(false)
const importWarning = ref<string | null>(null)
/** Структурированный отчёт конвертера: точные/восстановленные места и предупреждения. */
const importReport = ref<Record<string, unknown> | null>(null)
/** Diff повторного импорта против текущего черновика (только чтение). */
const importDiff = ref<Record<string, unknown> | null>(null)
const editorBusy = computed(() => isPublishing.value || isLeaving.value || isImporting.value || hallLoadState.value !== 'ok')

const selectedSectorId = ref<string | null>(null)
const selectedSeatIds = ref<Set<string>>(new Set())
/** Статика выделяется мультивыбором (группа + рамка), как места (§48). */
const selectedStaticIds = ref<Set<string>>(new Set())
/** Выделение фоновых изображений: клик по фону → панель свойств (§51). */
const selectedBgIds = ref<Set<string>>(new Set())

const published = ref<number | null>(null)
const draftVersion = ref(1)
const autosave = ref<Autosave>('saved')
/** Детали отклонения черновика сервером (422): сообщения валидации по полям (§66). */
const autosaveErrors = ref<string[]>([])
type AutosaveErrorKind = 'validation' | 'conflict' | 'network'
const autosaveErrorKind = ref<AutosaveErrorKind | null>(null)
/** 409 SCHEMA_DRAFT_CONFLICT: требует перезагрузки, повторные сохранения бесполезны. */
const draftConflict = ref(false)
/** Строка с некорректно введённой ценой — подсвечиваем её, хотя модель не менялась. */
const rowPriceInvalidRow = ref<number | null>(null)
const lastSavedAt = ref<number | null>(null)
const lastSavedLabel = computed(() => {
  if (lastSavedAt.value === null) return ''
  return time(new Date(lastSavedAt.value).toISOString())
})

/* ── API-подключение: зал по publicId из роута ────────────────────── */

const route = useRoute()
const router = useRouter()
/** publicId зала берём из пути /admin/halls/:publicId/editor. */
const hallPublicId = ref<string | null>(null)
/** id черновика на сервере (null — ещё не создан). */
const draftVersionId = ref<number | null>(null)
/** Текущий published id (для отображения номера версии). */
const loadedPublished = ref<number | null>(null)
const hallLoadState = ref<'idle' | 'loading' | 'ok' | 'error'>('idle')

/* ── Сведения о зале ───────────────────────────────────────────────────
 * Отдельной панели «Сведения о зале» в редакторе больше нет: адрес,
 * описание и фото (снаружи/внутри) хранятся и правятся на страницах
 * «Площадки» и «Залы» админки, а конструктор посвящён только схеме мест.
 */

/** Реальный id версии и номер ревизии черновика для optimistic locking. */
let currentVersionId: number | null = null
let currentSchemaRevision: number | null = null

/**
 * Ответ сервера на последнюю попытку автосохранения. При 422 (валидация §50)
 * сюда попадают поля ошибки — их показываем в индикаторе, чтобы правка не
 * «молча» терялась на стороне клиента (B9: данные в UI не теряются).
 */
const lastSaveError = ref<string | null>(null)

/** Все текстовые сообщения последней ошибки автосохранения (для показа в шапке). */
watch(autosaveErrors, (list) => {
  lastSaveError.value = list.length > 0 ? list.join('; ') : null
}, { immediate: true })

const tool = ref<Tool>('select')
/** Space+тяга — панорама, как в графических редакторах (подсказка в футере). */
const spaceHeld = ref(false)

/*
 * Полоски панелей и их вид — ПРЕДПОЧТЕНИЕ человека, а не данные схемы, поэтому
 * живут в localStorage (usePersistedRef): свернул панель ради места — она
 * остаётся свёрнутой и после F5, и при переходе между разделами.
 *
 * По умолчанию панели РАЗВЁРНУТЫ независимо от ширины окна. Раньше видимость
 * зависела от window.innerWidth на момент монтирования, и это давало скрытые
 * панели там, где человек их ждал: ширина контейнера в SPA меняется при
 * сворачивании меню, а измерение делалось один раз. Предсказуемость важнее
 * одной сэкономленной полоски — панель сворачивается одной кнопкой.
 */
const showTools = usePersistedRef('hallEditor.tools.visible', true)
const showInspector = usePersistedRef('hallEditor.inspector.visible', true)
/** Развёрнутый вид панели инструментов: подписи к иконкам против узкой колонки. */
const toolsWide = usePersistedRef('hallEditor.tools.wide', true)

/*
 * Ширина считается по КОНТЕЙНЕРУ редактора, а не по окну. Медиазапросы Tailwind
 * (`md:static`) смотрят на вьюпорт, а в SPA у редактора уже отнято меню админки:
 * при окне 912 px рабочая область — около 650 px, и две статические панели
 * (232 + 320) оставляли холсту 100 px. Конструктор при этом выглядел сломанным:
 * рисовать в полосе шириной в ладонь невозможно.
 *
 * Поэтому панели статические только когда места действительно хватает
 * (≥1280 px контейнера); ниже — они выезжают ПОВЕРХ холста. Холст в этом
 * режиме занимает всю ширину, а инструменты и свойства открываются кнопками
 * в тулбаре и закрываются крестиком/кликом мимо.
 */
const editorRoot = ref<HTMLElement | null>(null)
const contentWidth = ref(0)
const overlayPanels = computed(() => contentWidth.value > 0 && contentWidth.value < 1280)

/** Прошлый режим раскладки: переключаем панели только на смене, не на каждом ресайзе. */
let overlayWas: boolean | null = null
// Пользовательские предпочтения НЕ перезаписываем требованиями узкого режима:
// перед входом в overlay запоминаем их, при выходе — возвращаем как было.
let preOverlayInspector: boolean | null = null
let preOverlayToolsWide: boolean | null = null

function enterOverlay(): void {
  if (preOverlayInspector === null) {
    preOverlayInspector = showInspector.value
    preOverlayToolsWide = toolsWide.value
  }
  showInspector.value = false
  toolsWide.value = false
}

function leaveOverlay(): void {
  if (preOverlayInspector !== null) {
    showInspector.value = preOverlayInspector
    toolsWide.value = preOverlayToolsWide ?? true
    preOverlayInspector = null
    preOverlayToolsWide = null
  }
}

function applyContentWidth(width: number): void {
  contentWidth.value = width
  if (width <= 0) return

  const overlay = width < 1280
  if (overlayWas === null) {
    overlayWas = overlay
    // Первый замер: если ширина уже узкая — сразу освобождаем холст.
    if (overlay) enterOverlay()
    return
  }
  if (overlay === overlayWas) return

  overlayWas = overlay
  if (overlay) enterOverlay()
  else leaveOverlay()
}
/** Привязка к сетке при перетаскивании: ряды перестают «плыть» на пару пикселей. */
const snapEnabled = usePersistedRef('hallEditor.snap', false)
/** Шаг сетки привязки (px). Совпадает с шагом мест по умолчанию (SEAT+GAP=22). */
const SNAP_STEP = SEAT + GAP

/** Текущий масштаб холста (1 = 100 %) — обновляется функциями zoom/fit. */
const zoomLevel = ref(1)
/** Масштаб в процентах для индикатора в тулбаре холста. */
const zoomPercent = computed(() => Math.round(zoomLevel.value * 100))

/* Форма нового сектора (§49): сектор / форма / ряд / кол-во мест / шаг. */
const form = ref({
  name: 'Партер A',
  shape: 'grid' as SectorShape,
  rows: 8,
  seatsPerRow: 18,
  priceMinor: 850000,
  vipRows: 2,
  arcSpread: 160,
  /** Шаг мест и рядов в пикселях — плотность рассадки (см. applyStep). */
  seatStep: SEAT + GAP,
  rowStep: SEAT + ROW_GAP,
})

let idCounter = 0
const nextId = (prefix: string): string => `${prefix}-${Date.now().toString(36)}-${(idCounter += 1)}`

const editorHistory = useEditorHistory({ sectors, statics, backgrounds, canvas: canvasSize })

const canUndo = computed(() => editorHistory.canUndo())
const canRedo = computed(() => editorHistory.canRedo())

/** Снапшот ДО изменения (см. useEditorHistory). */
function snapshot(): void {
  editorHistory.snapshot()
}

function beginMoveSnapshot(): void {
  editorHistory.beginMoveSnapshot()
}

function endMoveSnapshot(): void {
  editorHistory.endMoveSnapshot()
}

function undo(): void {
  if (isLocked.value) return
  const prev = editorHistory.undo()
  if (!prev) return
  sectors.value = prev.sectors
  statics.value = prev.statics
  backgrounds.value = prev.backgrounds
  canvasSize.value = prev.canvas
  selectedSectorId.value = null
  selectedSeatIds.value = new Set()
  selectedStaticIds.value = new Set()
  selectedBgIds.value = new Set()
}

function redo(): void {
  if (isLocked.value) return
  const next = editorHistory.redo()
  if (!next) return
  sectors.value = next.sectors
  statics.value = next.statics
  backgrounds.value = next.backgrounds
  canvasSize.value = next.canvas
}

/* ── Генератор рядов (§49) ─────────────────────────────────────────── */

function generateSector(overrides: Partial<typeof form.value> = {}): void {
  if (isLocked.value) return
  snapshot()
  const values = { ...form.value, ...overrides }
  const { shape, rows, seatsPerRow, priceMinor, vipRows, arcSpread } = values
  const name = values.name.trim() || `Сектор ${sectors.value.length + 1}`
  const sector: ESector = {
    id: nextId('sec'),
    name,
    priceMinor,
    x: sectors.value.reduce((right, existing) => {
      const bounds = bbox(existing)
      return Math.max(right, existing.x + bounds.x + bounds.width + 48)
    }, 80),
    y: 140,
    seats: [],
    rowPrices: {},
    shape,
    arcSpread,
    arcBaseR: 0,
    arcRowGap: 0,
    arcOffsetX: 0,
    arcOffsetY: 0,
  }

  if (shape === 'arc') {
    // Раскладываем места по концентрическим дугам: равный шаг вдоль дуги,
    // радиус растёт на каждый ряд (см. seatGeometry.arcLayoutParams).
    Object.assign(sector, arcLayoutParams(rows, seatsPerRow, arcSpread))
    sector.seats = buildArcSeats(sector, rows, seatsPerRow, vipRows, nextId)
  } else {
    sector.seats = buildGridSeats(rows, seatsPerRow, vipRows, nextId)
  }

  sectors.value.push(sector)
  selectedSectorId.value = sector.id
  ui.notify('mint', 'Сектор создан', `${seatsLabel(sector.seats.length)}, ${rowsLabel(rows)}${shape === 'arc' ? ', амфитеатр' : ''}`)
}

function addRowToSelected(): void {
  // Явная кнопка «Добавить ряд» — самостоятельное действие: оно не должно
  // зависеть от того, какой инструмент пользователь выбирал перед этим.
  const sector = sectors.value.find((s) => s.id === selectedSectorId.value)
  if (!sector) {
    ui.notify('rose', 'Сначала выберите сектор', 'Кликните по сектору на холсте')
    return
  }
  if (sector.shape === 'table') {
    ui.notify('sun', 'Стол — это одно кольцо', 'Число мест меняется в свойствах стола (справа), кнопка «+ Ряд» для стола не нужна')
    return
  }
  snapshot()
  const sample = sector.seats[0]
  const seatsPerRow = sample ? sector.seats.filter((s) => s.row === sample.row).length : form.value.seatsPerRow

  // Для дуги appendRowToSector пересчитывает центровку по X и сдвигает
  // старые места, чтобы новый (самый широкий) ряд остался симметричным.
  const { row: nextRow } = appendRowToSector(sector, seatsPerRow, nextId)
  ui.notify('mint', `Ряд ${nextRow} добавлен`, `${seatsLabel(seatsPerRow)}${sector.shape === 'arc' ? ', по дуге' : ''}`)
}

/** Номера рядов выбранного сектора — для списка операций с рядами (§48). */
const selectedRowNumbers = computed(() =>
  selectedSector.value ? rowNumbers(selectedSector.value) : [],
)

/** Ряд, к которому применяются операции «вставить/удалить» (по умолчанию последний). */
const activeRow = ref<number | null>(null)

/** Синхронизировать активный ряд при смене сектора: список не должен «висеть» на чужом ряду. */
watch(selectedSectorId, () => {
  const rows = selectedRowNumbers.value
  activeRow.value = rows.length > 0 ? rows[rows.length - 1] : null
})

/**
 * Выделить весь ряд: места ряда попадают в общий мультиселект, и дальше с ними
 * работает всё, что уже умеет мультивыделение — цена, тип, дублирование,
 * перемещение и переназначение сектора. Отдельного «режима ряда» не заводим:
 * два разных механизма выделения неизбежно расходятся в поведении.
 */
function selectRow(row: number): void {
  const sector = selectedSector.value
  if (!sector) return
  const ids = seatsInRow(sector, row).map((s) => s.id)
  selectedSeatIds.value = new Set(ids)
  selectedSectorId.value = sector.id
  selectedStaticIds.value = new Set()
  selectedBgIds.value = new Set()
}

/** Удалить ряд целиком с перенумерацией последующих (см. deleteRow). */
function removeRow(row: number): void {
  const sector = selectedSector.value
  if (!sector || isLocked.value) return
  snapshot()
  const removed = deleteRow(sector, row)
  if (removed === 0) {
    editorHistory.undo() // ничего не изменилось — не оставляем пустой шаг истории
    return
  }
  selectedSeatIds.value = new Set()
  const rows = rowNumbers(sector)
  activeRow.value = rows.length > 0 ? rows[Math.min(row - 1, rows.length - 1)] : null
  ui.notify('mint', `Ряд ${row} удалён`, seatsLabel(removed))
}

/** Вставить ряд ниже активного, копируя число мест ряда-соседа. */
function addRowAfter(row: number): void {
  const sector = selectedSector.value
  if (!sector || isLocked.value) return
  if (sector.shape === 'table') {
    ui.notify('sun', 'Стол — это одно кольцо', 'У стола нет рядов: число мест меняется в свойствах стола')
    return
  }
  const sample = seatsInRow(sector, row)[0]
  const count = sample ? seatsInRow(sector, row).length : form.value.seatsPerRow
  snapshot()
  const created = insertRowAfter(sector, row, count, nextId)
  selectedSeatIds.value = new Set(seatsInRow(sector, created).map((s) => s.id))
  activeRow.value = created
  ui.notify('mint', `Ряд ${created} вставлен`, seatsLabel(count))
}

/** Перенумеровать места во всех рядах сектора слева направо, 1..N. */
function resequenceSelectedSector(): void {
  const sector = selectedSector.value
  if (!sector || isLocked.value) return
  snapshot()
  const changed = renumberAllSeats(sector)
  if (changed === 0) {
    editorHistory.undo()
    ui.notify('sun', 'Нумерация уже верна', 'Места в каждом ряду идут слева направо без пропусков')
    return
  }
  ui.notify('mint', 'Места перенумерованы', `Изменено рядов: ${changed}`)
}

/**
 * Применить новый шаг сетки к сектору (только прямоугольные).
 * Отдельные поля «шаг мест» и «шаг рядов» в пикселях: именно ими правят
 * плотность рассадки, когда зал нужно уместить в другие габариты.
 */
function applyStep(seatStep: number, rowStep: number): void {
  const sector = selectedSector.value
  if (!sector || isLocked.value) return
  snapshot()
  if (!applySeatStep(sector, seatStep, rowStep)) {
    editorHistory.undo()
    ui.notify('sun', 'Только для сетки', 'Шаг мест и рядов задаётся у прямоугольного сектора; дуга и стол строятся по радиусу')
    return
  }
  // Шаг — свойство сектора: без этого последующие «+ Ряд» и добавление мест
  // возвращались к жёстким 22/28 px и сетка рвалась посередине.
  sector.seatStep = seatStep
  sector.rowStep = rowStep
  ui.notify('mint', 'Шаг обновлён', `Места — ${seatStep} px, ряды — ${rowStep} px`)
}

/* ── Выравнивание выделенных мест (§48) ────────────────────────────── */

/** Все выделенные места (для чтения атрибутов, не для геометрических операций). */
function selectedSeatObjects(): ESeat[] {
  const out: ESeat[] = []
  for (const sector of sectors.value) {
    for (const seat of sector.seats) {
      if (selectedSeatIds.value.has(seat.id)) out.push(seat)
    }
  }
  return out
}

/**
 * Выделенные места ПО СЕКТОРАМ. Выравнивание и распределение работают с
 * локальными координатами, поэтому смесь мест из разных секторов нельзя
 * обрабатывать одной операцией — это складывало весь зал в одну колонку.
 */
function selectedSeatsBySector(): Array<{ sector: ESector; seats: ESeat[] }> {
  const out: Array<{ sector: ESector; seats: ESeat[] }> = []
  for (const sector of sectors.value) {
    const seats = sector.seats.filter((s) => selectedSeatIds.value.has(s.id))
    if (seats.length > 0) out.push({ sector, seats })
  }
  return out
}

function singleSectorSelection(min: number): { sector: ESector; seats: ESeat[] } | null {
  const groups = selectedSeatsBySector()
  const total = groups.reduce((sum, g) => sum + g.seats.length, 0)
  if (total < min) return null
  if (groups.length > 1) {
    ui.notify('sun', 'Нужны места одного сектора', 'Выравнивание работает в локальных координатах сектора')
    return null
  }
  return groups[0] ?? null
}

/** Выровнять выделенные места по краю или центру. */
function alignSelected(edge: AlignEdge): void {
  if (isLocked.value) return
  const picked = singleSectorSelection(2)
  if (!picked) {
    if (selectedSeatsBySector().reduce((sum, g) => sum + g.seats.length, 0) < 2) {
      ui.notify('sun', 'Нужно минимум два места', 'Выровнять одно место не с чем — выделите ряд или группу')
    }
    return
  }
  snapshot()
  if (!alignSeats(picked.seats, edge)) {
    editorHistory.undo()
    return
  }
  renumberRows(picked.sector, new Set(picked.seats.map((s) => s.row)))
  ui.notify('mint', 'Выровнено', seatsLabel(picked.seats.length))
}

/** Равномерно распределить выделенные места по горизонтали или вертикали. */
function distributeSelected(axis: 'x' | 'y'): void {
  if (isLocked.value) return
  const picked = singleSectorSelection(3)
  if (!picked) {
    if (selectedSeatsBySector().reduce((sum, g) => sum + g.seats.length, 0) < 3) {
      ui.notify('sun', 'Нужно минимум три места', 'Распределение задаёт равный шаг между крайними')
    }
    return
  }
  snapshot()
  if (!distributeSeats(picked.seats, axis)) {
    editorHistory.undo()
    return
  }
  renumberRows(picked.sector, new Set(picked.seats.map((s) => s.row)))
  ui.notify('mint', axis === 'x' ? 'Распределено по горизонтали' : 'Распределено по вертикали', seatsLabel(picked.seats.length))
}

/**
 * Создать банкетный стол с местами (§47): сектор shape='table' с кольцом мест
 * вокруг центра. Продаётся как обычный сектор (все места в ряду 1), поэтому
 * цена стола задаётся одним числом — per-table pricing из коробки.
 */
function createTableAt(x: number, y: number): void {
  snapshot()
  const { seats, cx, cy, ring } = buildTableSeats(8, nextId)
  const sector: ESector = {
    id: nextId('sec'),
    name: `Стол ${sectors.value.length + 1}`,
    priceMinor: form.value.priceMinor,
    x: Math.round(x - cx),
    y: Math.round(y - cy),
    seats,
    rowPrices: {},
    shape: 'table',
    arcSpread: 0,
    arcBaseR: 0,
    arcRowGap: 0,
    arcOffsetX: 0,
    arcOffsetY: 0,
    type: 'seated',
    tableCx: cx,
    tableCy: cy,
    tableRing: ring,
  }
  sectors.value.push(sector)
  selectedSectorId.value = sector.id
  selectedSeatIds.value = new Set()
  selectedStaticIds.value = new Set()
  ui.notify('mint', 'Стол создан', `${sector.name}: 8 мест вокруг стола`)
}

/* ── Операции с местами (§48) ──────────────────────────────────────── */

/**
 * Инструменты правки — всё, кроме навигации (select/pan/zoom).
 * Каждый инструмент из списка обязан ЧТО-ТО делать на холсте (§47):
 *   seat/row/sector/table/standing/text/image/stage/entrance — см. обработчики
 *   ниже (handleToolClick, onStageMouseDown/Move/Up, triggerImageUpload).
 */
const EDIT_TOOLS: Tool[] = ['seat', 'row', 'sector', 'table', 'standing', 'text', 'image', 'stage', 'entrance']

function pickSeat(seatId: string, sectorId: string, additive: boolean): void {
  if (isLocked.value) return
  // Мультиселект работает и Shift-ом, и Ctrl/Cmd-ом (§48).
  if (additive) {
    const next = new Set(selectedSeatIds.value)
    if (next.has(seatId)) next.delete(seatId)
    else next.add(seatId)
    selectedSeatIds.value = next
    if (next.size > 0) selectedSectorId.value = sectorId
  } else {
    selectedSectorId.value = sectorId
    selectedSeatIds.value = new Set([seatId])
    selectedStaticIds.value = new Set()
  }
}

/** Выделение статического объекта (клик по группе на холсте, §48). */
function pickStatic(staticId: string, additive: boolean): void {
  if (isLocked.value) return
  if (additive) {
    const next = new Set(selectedStaticIds.value)
    if (next.has(staticId)) next.delete(staticId)
    else next.add(staticId)
    selectedStaticIds.value = next
  } else {
    selectedStaticIds.value = new Set([staticId])
    selectedSeatIds.value = new Set()
    selectedSectorId.value = null
  }
}

/** Выделить/снять фон (клик по изображению, §51). Панель свойств — одна запись. */
function pickBackground(bgId: string): void {
  if (isLocked.value) return
  selectedBgIds.value = new Set([bgId])
  selectedSeatIds.value = new Set()
  selectedStaticIds.value = new Set()
  selectedSectorId.value = null
}

/* ── Инструменты создания (§47): seat / row / sector / table / standing / text / image / stage / entrance ── */

/** Перевести экранные координаты клика в координаты холста (с учётом pan/zoom). */
function toCanvasPoint(clientX: number, clientY: number): { x: number; y: number } | null {
  if (!stage) return null
  const rect = stage.container().getBoundingClientRect()
  const scale = stage.scaleX() || 1
  return {
    x: Math.round((clientX - rect.left - stage.x()) / scale),
    y: Math.round((clientY - rect.top - stage.y()) / scale),
  }
}

/** Сектор, в прямоугольник которого попадает точка холста (или null). */
function findSectorAt(x: number, y: number): ESector | null {
  for (const sector of sectors.value) {
    const bb = bbox(sector)
    if (x >= sector.x + bb.x - 8 && x <= sector.x + bb.x + bb.width + 8
      && y >= sector.y + bb.y - 24 && y <= sector.y + bb.y + bb.height + 8) return sector
  }
  return null
}

/** Ближайший сектор к точке (для инструмента «место»), или null. */
function nearestSector(x: number, y: number): ESector | null {
  let best: ESector | null = null
  let bestDist = Infinity
  for (const sector of sectors.value) {
    if (sector.seats.length === 0) continue
    const bb = bbox(sector)
    const cx = sector.x + bb.x + bb.width / 2
    const cy = sector.y + bb.y + bb.height / 2
    const dist = Math.hypot(x - cx, y - cy)
    if (dist < bestDist) { bestDist = dist; best = sector }
  }
  return best
}

/**
 * Сектор и ближайшая к точке существующая позиция места (в координатах
 * сектора). Используется для «щелчка по занятому месту»: новое место
 * приставляется к соседней свободной позиции, а не ставится в точку клика
 * поверх существующего квадрата.
 */
function nearestSeatAnchor(sector: ESector, lx: number, ly: number): { row: number; x: number; y: number } {
  let best: ESeat | null = null
  let bestDist = Infinity
  for (const seat of sector.seats) {
    const d = Math.hypot(lx - (seat.x + SEAT / 2), ly - (seat.y + SEAT / 2))
    if (d < bestDist) { bestDist = d; best = seat }
  }
  if (!best) return { row: 1, x: lx, y: ly }
  return { row: best.row, x: best.x, y: best.y }
}

/** Добавить одиночное место кликом (инструмент seat, §47). */
function addSeatAt(x: number, y: number): void {
  // Приоритет: сектор под курсором → выбранный сектор → ближайший.
  const target = findSectorAt(x, y) ?? selectedSector.value ?? nearestSector(x, y)
  if (!target) {
    ui.notify('rose', 'Нет сектора', 'Место можно добавить только в существующий сектор — создайте сектор (▣)')
    return
  }
  snapshot()
  let localX = Math.round(x - target.x)
  let localY = Math.round(y - target.y)
  const rows = Array.from(new Set(target.seats.map((s) => s.row))).sort((a, b) => a - b)
  const lastRow = rows[rows.length - 1] ?? 1
  const rowStep = rowStepOf(target)
  let newRow = rows.reduce(
    (best, r) => {
      const rep = target.seats.find((s) => s.row === r)
      if (!rep) return best
      return Math.abs(localY - (rep.y + SEAT / 2)) < Math.abs(localY - (best.y + SEAT / 2)) ? rep : best
    },
    // Пустой сектор: reduce вернёт стартовое значение, поэтому у него
    // ОБЯЗАТЕЛЬНО должен быть row — иначе место уедет в undefined.
    target.seats.find((s) => s.row === rows[0]) ?? { row: 1, y: localY } as ESeat,
  ).row
  const inLastRow = target.seats.filter((s) => s.row === lastRow)
  if (inLastRow.length > 0 && localY > inLastRow[0].y + rowStep * 0.6) newRow = lastRow + 1

  // Клик рядом с уже существующим местом (в пределах одного шага сетки) —
  // это «приставить место», а не «поставить в точку клика»: иначе два места
  // легли бы друг на друга, а перенумерация по X дала бы коллизию позиций.
  const occupiedNear = target.seats.some(
    (s) => s.row === newRow && Math.abs(s.x - localX) < SEAT && Math.abs(s.y - localY) < SEAT,
  )
  if (occupiedNear) {
    const anchor = nearestSeatAnchor(target, localX, localY)
    newRow = anchor.row
    localX = anchor.x + seatStepOf(target)
    localY = anchor.y
  }

  const freePosition = findFreeSeatPosition(target.seats, localX, localY, SEAT, seatStepOf(target))
  if (freePosition.y !== localY) {
    newRow = lastRow + 1
  }
  localX = freePosition.x
  localY = freePosition.y

  const rowSeats = target.seats.filter((s) => s.row === newRow)
  const maxNumber = rowSeats.reduce((m, s) => Math.max(m, s.number), 0)
  const kind: SeatKind = 'standard'
  target.seats.push({ id: nextId('seat'), row: newRow, number: maxNumber + 1, kind, x: localX, y: localY })
  // Порядок нумерации в ряду — слева направо по X (§48).
  renumberRows(target, new Set([newRow]))
  selectedSectorId.value = target.id
  const created = target.seats[target.seats.length - 1]
  selectedSeatIds.value = new Set([created.id])
  selectedStaticIds.value = new Set()
  ui.notify('mint', 'Место добавлено', `${target.name}, ряд ${newRow}, место ${created.number}`)
}

/**
 * Пересчитать номера мест внутри каждого затронутого ряда (по X слева
 * направо). Нужен после группового перемещения: места могут пересесть в
 * другой ряд или поменять порядок — нумерация обязана остаться читаемой (§48).
 */
function renumberRows(sector: ESector, rowsTouched: Set<number>): void {
  if (rowsTouched.size === 0) return
  for (const row of rowsTouched) {
    const inRow = sector.seats
      .filter((s) => s.row === row)
      .sort((a, b) => a.x - b.x)
    inRow.forEach((seat, i) => { seat.number = i + 1 })
  }
}

/* ── Перенумерация рядов при перемещении мест (§48) ────────────────── */

/** id мест, которые можно тянуть мышью (выделены и не заняты drag'ом секции). */
let seatDragIds: Set<string> = new Set()
/** Позиции мест до начала drag: id → {sectorId, row, x, y}. */
const seatDragBefore = new Map<string, { sectorId: string; row: number; x: number; y: number }>()

/**
 * Найти место под курсором среди ВЫДЕЛЕННЫХ. Konva выдаёт события rect'а
 * внутри draggable-группы сектора, поэтому координаты клика переводим в
 * локальные (с учётом pan/zoom и позиции группы) и сравниваем с квадратом
 * места. Возвращает null, если под курсором нет выделенного места.
 */
function findSelectedSeatUnder(e: Konva.KonvaEventObject<MouseEvent>): ESeat | null {
  if (selectedSeatIds.value.size === 0 || !stage) return null
  const target = e.target
  if (!target || target.name() !== 'seat') return null
  const id = target.id()
  if (!selectedSeatIds.value.has(id)) return null
  const group = target.getParent()
  if (!group || group.name() !== 'sector-group') return null
  const pos = group.getAbsolutePosition()
  const scale = stage.scaleX() || 1
  const rect = stage.container().getBoundingClientRect()
  const gx = (e.evt.clientX - rect.left - stage.x()) / scale
  const gy = (e.evt.clientY - rect.top - stage.y()) / scale
  const lx = gx - pos.x
  const ly = gy - pos.y
  for (const sector of sectors.value) {
    if (`${sector.x}` !== `${pos.x - 0}` && !(sector.x === pos.x && sector.y === pos.y)) continue
    const seat = sector.seats.find((s) => s.id === id)
    if (seat && lx >= seat.x - 2 && lx <= seat.x + SEAT + 2 && ly >= seat.y - 2 && ly <= seat.y + SEAT + 2) {
      return seat
    }
  }
  // Координатная проверка — только против «увода» с места; если место
  // найдено по id в группе сектора — считаем попадание подтверждённым.
  for (const sector of sectors.value) {
    const seat = sector.seats.find((s) => s.id === id)
    if (seat) return seat
  }
  return null
}

/**
 * Пересортировать места между рядами после группового перемещения:
 *  - затронутые ряды (до и после drag'а) перенумеровываются слева направо;
 *  - если в ряду остались дыры по нумерации — они закрываются;
 *  - коллизии позиций (два места в одной клетке) раздвигаются по X.
 * Только для сетки: у стола «ряд» — это всё кольцо сразу, у дуги X-шаг
 * в крутых частях меньше SEAT — обе формы обрабатываются откатом наложения.
 */
function finalizeSeatMove(): void {
  // Порог наложения — из серверной проверки (`HallService`): в координатах
  // холста наложение это |dx| < 16 И |dy| < 16. Раньше редактор позволял
  // бросить место на соседнее: автосохранение падало 422 «Seats must not
  // overlap», схема на сервере оставалась прежней — пользователь видел, что
  // «места не перемещаются»: двигаешь, а после перезагрузки всё на месте.
  const OVERLAP = 16
  const reverted: string[] = []
  for (const [id, before] of seatDragBefore) {
    const sector = sectors.value.find((s) => s.id === before.sectorId)
    const seat = sector?.seats.find((s) => s.id === id)
    if (!sector || !seat) continue
    const cx = sector.x + seat.x
    const cy = sector.y + seat.y
    const overlaps = sectors.value.some((s) =>
      s.seats.some((o) => {
        if (s.id === sector.id && o.id === id) return false
        return Math.abs(s.x + o.x - cx) < OVERLAP && Math.abs(s.y + o.y - cy) < OVERLAP
      }),
    )
    if (overlaps) {
      seat.x = before.x
      seat.y = before.y
      reverted.push(`${sector.name} · ряд ${seat.row}`)
    }
  }
  if (reverted.length > 0) {
    ui.notify(
      'sun',
      'Место возвращено',
      'Позиция ближе 16px к соседнему месту — сервер отклонил бы схему целиком. Отпустите место на свободное место.',
    )
  }

  const touched = new Map<string, Set<number>>()
  const affectedSectorIds = new Set([...seatDragBefore.values()].map((b) => b.sectorId))
  for (const sectorId of affectedSectorIds) {
    const sector = sectors.value.find((s) => s.id === sectorId)
    if (!sector) continue
    // Перетаскивание по вертикали — это ПЕРЕСАДКА: seat.row обязан обновиться.
    // Иначе место останется в старом ряду в схеме и на билете, хотя на холсте
    // окажется в другом (и цена ряда будет старой). Старые ряды тоже трогаем —
    // в них нужно пересчитать номера оставшихся мест.
    const rows = reflowRowsAfterMove(sector, seatDragIds)
    for (const before of seatDragBefore.values()) {
      if (before.sectorId === sectorId) rows.add(before.row)
    }
    touched.set(sectorId, rows)
  }
  for (const [sectorId, rows] of touched) {
    const sector = sectors.value.find((s) => s.id === sectorId)
    if (!sector) continue
    // Кольцо банкетного стола — НЕ ряд: все места сидят в row 1 по окружности,
    // X-шаг между соседями законно меньше SEAT (они разнесены по Y). Раньше
    // «раздвигание коллизий» разворачивало кольцо в линию шагом SEAT+GAP,
    // вынося места на соседние столы: сервер отклонял черновик 422 «Seats
    // must not overlap», и правки терялись после перезагрузки. Круговую
    // нумерацию стола слева-направо тоже перезаписывать нельзя.
    if (sector.shape === 'table') continue
    // Раздвигаем точные коллизии позиций внутри ряда. Только для сетки:
    // у дуги места стоят вдоль дуги, и X-шаг в крутых частях меньше SEAT —
    // это геометрия, а не коллизия; наложение откатано выше по порогу 16px.
    if (sector.shape === 'grid') {
      for (const row of rows) {
        const inRow = sector.seats.filter((s) => s.row === row).sort((a, b) => a.x - b.x)
        for (let i = 1; i < inRow.length; i += 1) {
          if (inRow[i].x - inRow[i - 1].x < SEAT) inRow[i].x = inRow[i - 1].x + SEAT + GAP
        }
      }
    }
    renumberRows(sector, rows)
  }
}

/** Создать статический объект кликом (tools table/text/stage/entrance, §47). */
function createStaticAt(kind: StaticKind, x: number, y: number): void {
  snapshot()
  const base = { id: nextId('static'), kind, x, y }
  if (kind === 'table') {
    statics.value.push({ ...base, width: 44, height: 32 })
  } else if (kind === 'label') {
    statics.value.push({ ...base, text: 'Подпись' })
  } else if (kind === 'stage') {
    statics.value.push({ ...base, width: 260, height: 34, text: 'СЦЕНА' })
  } else if (kind === 'entrance') {
    statics.value.push({ ...base, text: 'Вход' })
  } else {
    statics.value.push(base)
  }
  const created = statics.value[statics.value.length - 1]
  selectedStaticIds.value = new Set([created.id])
  selectedSeatIds.value = new Set()
  selectedSectorId.value = null
  const labels: Record<string, string> = { table: 'Стол поставлен', label: 'Подпись добавлена', stage: 'Сцена размещена', entrance: 'Вход отмечен' }
  ui.notify('mint', labels[kind] ?? 'Объект создан', 'Двигайте мышью, свойства — в панели справа')
}

/**
 * Обработка клика холстом в режиме редактирования (§47). Вызывается из
 * stage.on('click'): здесь физически живут инструменты seat/table/standing/
 * text/stage/entrance, которых раньше не было — кнопки выбирали инструмент,
 * но ничего не происходило.
 */
function handleToolClick(clientX: number, clientY: number, altKey = false, target?: Konva.Node): void {
  // Клик «поверх» завершённого перетаскивания (Konva выдаёт click после
  // mouseup с тем же button) — не должен порождать второй объект.
  if (wasDragged) return
  const t = tool.value
  if (t === 'zoom') {
    zoomAt(altKey ? 1 / 1.12 : 1.12, clientX, clientY)
    return
  }
  if (isLocked.value) return
  // Клик по существующему объекту — это выделение/перетаскивание, а не
  // команда «создать объект» даже при активном инструменте создания.
  if (t === 'sector' && target && target !== stage && target.name() !== 'canvas-bg') return
  if (!EDIT_TOOLS.includes(t) || t === 'image' || t === 'standing') return
  const p = toCanvasPoint(clientX, clientY)
  if (!p) return
  if (t === 'seat') { addSeatAt(p.x, p.y); return }
  if (t === 'table') { createTableAt(p.x, p.y); return }
  if (t === 'text') { createStaticAt('label', p.x, p.y); return }
  if (t === 'stage') { createStaticAt('stage', p.x - 130, p.y - 17); return }
  if (t === 'entrance') { createStaticAt('entrance', p.x - 12, p.y - 9); return }
  if (t === 'sector') { createRectSector(p.x, p.y); return }
  if (t === 'row') { addRowToSelected(); return }
}

/**
 * Быстрое создание сектора кликом (инструмент sector, §47): сетка из формы
 * генератора в точке клика. Полноценная раскладка — кнопкой «Создать сектор»
 * в инспекторе (§49).
 */
function createRectSector(x: number, y: number): void {
  // Не меняем форму генератора: иначе следующий сектор, созданный кнопкой,
  // неожиданно получает чужие размеры. Параметры передаём явно.
  generateSector({ name: form.value.name.trim() || `Сектор ${sectors.value.length + 1}` })
  const created = sectors.value[sectors.value.length - 1]
  if (created) { created.x = x; created.y = y }
}

/** Жест перетаскиванием: standing-зона и sector-прямоугольник (§47). */
type DragMode = 'standing' | 'sector' | 'marquee' | 'seat-move' | null
let dragMode: DragMode = null
let dragStart: { x: number; y: number } | null = null
/** true, если между mousedown и mouseup курсор ушёл дальше порога — клик не считается. */
let wasDragged = false
const DRAG_THRESHOLD = 4
/** Смещения выделенных статик относительно тянутого объекта (групповой drag). */
const dragOffsets = new Map<string, { dx: number; dy: number }>()

/**
 * Мышь и касание приходят в разных полях события: Konva кладёт исходный
 * MouseEvent/TouchEvent в `evt`. Приводим оба к одному виду, чтобы одни и те же
 * жесты (рамка, зона, сектор, групповое перемещение) работали пальцем.
 */
function pointerOf(e: unknown): {
  clientX: number
  clientY: number
  button: number
  altKey: boolean
  target: unknown
} {
  const wrapper = e as { evt?: Record<string, unknown>; target?: unknown }
  const evt = wrapper?.evt ?? {}
  const touch = (evt.touches as Array<{ clientX: number; clientY: number }> | undefined)?.[0]
    ?? (evt.changedTouches as Array<{ clientX: number; clientY: number }> | undefined)?.[0]
  return {
    clientX: Number(touch?.clientX ?? evt.clientX ?? 0),
    clientY: Number(touch?.clientY ?? evt.clientY ?? 0),
    button: Number(evt.button ?? 0),
    altKey: Boolean(evt.altKey),
    target: wrapper?.target,
  }
}

let lastTouchAt = 0

function onStageMouseDown(e: Konva.KonvaEventObject<MouseEvent>, source: 'mouse' | 'touch' = 'mouse'): void {
  if (isLocked.value) return
  // Браузер эмулирует mouse-события после касаний: не запускаем жест дважды.
  if (source === 'mouse' && lastTouchAt > 0 && Date.now() - lastTouchAt < 800) return
  // Во время щипка creating-жест не должен начинаться.
  if (pinch) return
  // Space+тяга — только панорама: никаких создающих жестов и выделений.
  if (spaceHeld.value) return
  const ptr = pointerOf(e)
  if (ptr.button !== 0) return
  const p = toCanvasPoint(ptr.clientX, ptr.clientY)
  if (!p) return
  wasDragged = false
  dragStart = p
  const t = tool.value
  // Создающие жесты стартуют ТОЛЬКО по пустому холсту. Иначе перетаскивание
  // существующего объекта при активном инструменте создавало и его 이동, и
  // новую зону/сектор по тому же жесту.
  const startedOnCanvas = ptr.target === stage || (ptr.target as { name?: () => string } | undefined)?.name?.() === 'canvas-bg'
  if (t === 'standing') dragMode = startedOnCanvas ? 'standing' : null
  else if (t === 'sector') dragMode = startedOnCanvas ? 'sector' : null
  else if (t === 'select') {
    // Перетаскивание ВЫДЕЛЕННЫХ мест (§48): mousedown по месту из мультиселекта.
    const under = findSelectedSeatUnder({ target: ptr.target } as Konva.KonvaEventObject<MouseEvent>)
    if (under && selectedSeatIds.value.size > 1) {
      beginMoveSnapshot()
      seatDragIds = new Set(selectedSeatIds.value)
      seatDragBefore.clear()
      for (const sector of sectors.value) {
        for (const seat of sector.seats) {
          if (seatDragIds.has(seat.id)) {
            seatDragBefore.set(seat.id, { sectorId: sector.id, row: seat.row, x: seat.x, y: seat.y })
          }
        }
      }
      dragMode = 'seat-move'
      return
    }
    // Рамка группового выделения (§48): mousedown по пустому месту холста.
    const clickedShape = ptr.target as { name?: () => string } | undefined
    if (clickedShape === stage || clickedShape?.name?.() === 'canvas-bg') dragMode = 'marquee'
    else dragMode = null
  } else dragMode = null
}

function onStageMouseMove(e: Konva.KonvaEventObject<MouseEvent>): void {
  if (!dragStart || !dragMode) return
  const ptr = pointerOf(e)
  const p = toCanvasPoint(ptr.clientX, ptr.clientY)
  if (!p) return
  if (Math.hypot(p.x - dragStart.x, p.y - dragStart.y) > DRAG_THRESHOLD) wasDragged = true
  if (!wasDragged) return
  if (dragMode === 'marquee') {
    marqueeStart = dragStart
    marqueeEnd = p
    drawMarquee()
  } else if (dragMode === 'standing' || dragMode === 'sector') {
    drawStretchPreview(dragStart, p, dragMode)
  } else if (dragMode === 'seat-move') {
    // Временное смещение выделенных мест (до отпускания — без записи в модель
    // ряда: финализация и перенумерация произойдут на mouseup).
    let dx = p.x - dragStart.x
    let dy = p.y - dragStart.y
    // Привязка к сетке: место встаёт в тот же ритм, что и сгенерированные,
    // иначе ряды «плывут» на 3-4 px и это видно на всю схему.
    if (snapEnabled.value) {
      dx = Math.round(dx / SNAP_STEP) * SNAP_STEP
      dy = Math.round(dy / SNAP_STEP) * SNAP_STEP
    }
    for (const [id, before] of seatDragBefore) {
      const sector = sectors.value.find((s) => s.id === before.sectorId)
      const seat = sector?.seats.find((s) => s.id === id)
      if (!seat) continue
      seat.x = before.x + dx
      seat.y = before.y + dy
    }
  }
}

function onStageMouseUp(e: Konva.KonvaEventObject<MouseEvent>): void {
  const start = dragStart
  const mode = dragMode
  dragStart = null
  dragMode = null
  const ptr = pointerOf(e)
  const p = start ? toCanvasPoint(ptr.clientX, ptr.clientY) : null
  if (start && p && mode === 'standing' && wasDragged) {
    createStandingZone(start, p)
  }
  if (start && p && mode === 'sector' && wasDragged) {
    createSectorFromRect(start, p)
  }
  if (mode === 'marquee' && marqueeStart && marqueeEnd) {
    applyMarqueeSelection()
  }
  if (mode === 'seat-move' && wasDragged) {
    // Пересортировать ряды: места могли пересесть в другой ряд или поменять
    // порядок — нумерация обязана остаться читаемой (§48).
    finalizeSeatMove()
    endMoveSnapshot()
    scheduleAutosave()
    seatDragIds = new Set()
    seatDragBefore.clear()
  } else if (mode === 'seat-move') {
    // Клик без движения: снимок «до» всё равно был взят в mousedown — снимаем
    // флаг, иначе следующий drag не получит корректную точку undo.
    endMoveSnapshot()
    seatDragIds = new Set()
    seatDragBefore.clear()
  }
  marqueeStart = null
  marqueeEnd = null
  guidesLayer?.destroyChildren()
  guidesLayer?.draw()
}

/** Стоячая зона, растянутая перетаскиванием (инструмент standing, §47). */
function createStandingZone(a: { x: number; y: number }, b: { x: number; y: number }): void {
  if (isLocked.value) return
  const x = Math.min(a.x, b.x)
  const y = Math.min(a.y, b.y)
  const w = Math.abs(b.x - a.x)
  const h = Math.abs(b.y - a.y)
  snapshot()
  // Вместимость: ~0,66 м² на человека, условно 150 px² в масштабе схемы.
  const capacity = Math.max(10, Math.floor((w * h) / 150))
  statics.value.push({ id: nextId('static'), kind: 'standing', x, y, width: w, height: h, capacity, priceMinor: form.value.priceMinor, text: `Фан-зона · ${capacity}` })
  selectedStaticIds.value = new Set([statics.value[statics.value.length - 1].id])
  selectedSeatIds.value = new Set()
  selectedSectorId.value = null
  ui.notify('mint', 'Стоячая зона создана', `Вместимость: ${capacity}`)
}

/** Сектор-прямоугольник, растянутый перетаскиванием (инструмент sector, §47). */
function createSectorFromRect(a: { x: number; y: number }, b: { x: number; y: number }): void {
  const w = Math.abs(b.x - a.x)
  const h = Math.abs(b.y - a.y)
  const seatsPerRow = Math.max(1, Math.round(w / (SEAT + GAP)))
  const rows = Math.max(1, Math.round(h / (SEAT + ROW_GAP)))
  generateSector({
    shape: 'grid',
    rows,
    seatsPerRow,
    name: form.value.name.trim() || `Сектор ${sectors.value.length + 1}`,
  })
  const created = sectors.value[sectors.value.length - 1]
  if (created) { created.x = Math.min(a.x, b.x); created.y = Math.min(a.y, b.y) }
}

/** Пунктирный превью растягивания (standing/sector) во время жеста. */
function drawStretchPreview(a: { x: number; y: number }, b: { x: number; y: number }, mode: 'standing' | 'sector'): void {
  if (!guidesLayer) return
  guidesLayer.destroyChildren()
  guidesLayer.add(new Konva.Rect({
    x: Math.min(a.x, b.x),
    y: Math.min(a.y, b.y),
    width: Math.abs(b.x - a.x),
    height: Math.abs(b.y - a.y),
    stroke: mode === 'standing' ? '#C9A0FF' : '#6D4AFF',
    dash: [8, 5],
    strokeWidth: 2,
    fill: mode === 'standing' ? 'rgba(58,50,112,0.35)' : 'rgba(109,74,255,0.08)',
    listening: false,
  }))
  guidesLayer.draw()
}

/* ── Рамка выделения (§48: drag — групповое выделение) ─────────────── */

let marqueeStart: { x: number; y: number } | null = null
let marqueeEnd: { x: number; y: number } | null = null

function drawMarquee(): void {
  if (!guidesLayer || !marqueeStart || !marqueeEnd) return
  guidesLayer.destroyChildren()
  guidesLayer.add(new Konva.Rect({
    x: Math.min(marqueeStart.x, marqueeEnd.x),
    y: Math.min(marqueeStart.y, marqueeEnd.y),
    width: Math.abs(marqueeEnd.x - marqueeStart.x),
    height: Math.abs(marqueeEnd.y - marqueeStart.y),
    stroke: '#6D4AFF',
    dash: [4, 3],
    fill: 'rgba(109,74,255,0.08)',
    listening: false,
  }))
  guidesLayer.draw()
}

function applyMarqueeSelection(): void {
  if (!marqueeStart || !marqueeEnd) return
  const x1 = Math.min(marqueeStart.x, marqueeEnd.x)
  const x2 = Math.max(marqueeStart.x, marqueeEnd.x)
  const y1 = Math.min(marqueeStart.y, marqueeEnd.y)
  const y2 = Math.max(marqueeStart.y, marqueeEnd.y)
  if (x2 - x1 < 4 && y2 - y1 < 4) return
  const picked = new Set<string>()
  for (const sector of sectors.value) {
    for (const seat of sector.seats) {
      const gx = sector.x + seat.x
      const gy = sector.y + seat.y
      if (gx >= x1 && gx + SEAT <= x2 && gy >= y1 && gy + SEAT <= y2) picked.add(seat.id)
    }
  }
  if (picked.size > 0) {
    selectedSeatIds.value = picked
    selectedSectorId.value = null
  }
}

/**
 * Выделить все места зала (Ctrl A). Действие нужно ровно там, где ряды
 * правят массово: сменить цену всему залу, перенести сектор целиком.
 * Статика и фон при этом снимаются — иначе Delete унёс бы и их.
 */
function selectAllSeats(): void {
  const all = new Set<string>()
  for (const sector of sectors.value) {
    for (const seat of sector.seats) all.add(seat.id)
  }
  if (all.size === 0) {
    ui.notify('sun', 'Нет мест', 'Сначала создайте сектор с местами')
    return
  }
  selectedSeatIds.value = all
  selectedSectorId.value = null
  selectedStaticIds.value = new Set()
  selectedBgIds.value = new Set()
}

/** Удалить сектор вместе со всеми зависимыми выделениями. */
function deleteSector(id: string, withSnapshot = true): void {
  if (withSnapshot) snapshot()
  sectors.value = sectors.value.filter((s) => s.id !== id)
  selectedSectorId.value = null
  selectedSeatIds.value = new Set()
  selectedStaticIds.value = new Set()
  selectedBgIds.value = new Set()
  activeRow.value = null
}

function deleteSelection(): void {
  // Серверная защита есть (триггер неизменяемости), но клиент не обязан
  // дёргать удаление в заблокированной версии — иначе изменение состояния
  // после Delete породит автосохранение, которое невозможно (и это выглядит
  // как потерянная работа).
  if (isLocked.value) {
    ui.notify('sun', 'Версия опубликована', 'Удаление недоступно — нажмите «Новая версия», чтобы править')
    return
  }
  if (selectedSeatIds.value.size === 0 && selectedStaticIds.value.size === 0
    && selectedBgIds.value.size === 0 && !selectedSectorId.value) return
  snapshot()
  if (selectedSeatIds.value.size > 0) {
    for (const sector of sectors.value) {
      sector.seats = sector.seats.filter((s) => !selectedSeatIds.value.has(s.id))
    }
    selectedSeatIds.value = new Set()
  } else if (selectedStaticIds.value.size > 0) {
    statics.value = statics.value.filter((s) => !selectedStaticIds.value.has(s.id))
    selectedStaticIds.value = new Set()
  } else if (selectedBgIds.value.size > 0) {
    removeBackground()
  } else if (selectedSectorId.value) {
    deleteSector(selectedSectorId.value, false) // snapshot уже взят выше
    return
  }
}

function duplicateSelection(): void {
  if (isLocked.value) return
  if (selectedSeatIds.value.size === 0) return
  snapshot()
  for (const sector of sectors.value) {
    // additions — ТОЛЬКО для текущего сектора. Раньше массив жил вне цикла,
    // поэтому следующие сектора получали копии мест предыдущих секторов
    // с чужими локальными координатами → наложения и 422 от сервера.
    const additions: ESeat[] = []
    const selected = sector.seats.filter((s) => selectedSeatIds.value.has(s.id))
    const bounds = bbox(sector)
    const selectedLeft = Math.min(...selected.map(s => s.x))
    const offsetX = bounds.x + bounds.width + GAP - selectedLeft
    for (const seat of selected) {
      const maxInRow = sector.seats.filter((s) => s.row === seat.row).length
      additions.push({
        ...seat,
        id: nextId('seat'),
        number: maxInRow + additions.filter((a) => a.row === seat.row).length + 1,
        x: seat.x + offsetX,
      })
    }
    if (additions.length === 0) continue
    sector.seats.push(...additions)
    renumberRows(sector, new Set(additions.map((s) => s.row)))
  }
  ui.notify('brand', 'Дублировано', seatsLabel(selectedSeatIds.value.size))
}

/* ── Автосохранение (§52): 500 ms debounce, состояния ──────────────── */

let saveTimer: ReturnType<typeof setTimeout> | null = null
const editRevision = ref(0)
const persistedEditRevision = ref(0)
const hasUnsavedChanges = computed(() => editRevision.value > persistedEditRevision.value)
let persistInFlight: Promise<boolean> | null = null
// Запоздавший ответ старого запроса не должен перезаписать состояние другой площадки.
const requestToken = useEditorRequestToken()
let isHydratingSchema = false
function scheduleAutosave(): void {
  // Пока идёт публикация, модель обязана быть неизменной: UI блокирует ввод,
  // но программная мутация не должна тихо записать следующий черновик.
  if (isHydratingSchema || isPublishing.value || published.value !== null || hallLoadState.value !== 'ok') return
  // Ревизия увеличивается ЗДЕСЬ, а не в watcher: во время drag watcher
  // возвращается раньше, но модель уже изменилась, и dragend всё равно должен
  // увеличить ревизию — иначе flushAutosave решит, что сохранять нечего.
  editRevision.value += 1
  autosave.value = 'saving'
  if (saveTimer) clearTimeout(saveTimer)
  saveTimer = setTimeout(() => {
    saveTimer = null
    void persistSchema()
  }, 500)
}

/**
 * Собрать схему в формате редактора. Единственная точка сборки payload —
 * и автосохранение, и экспорт в файл идут через неё (см. schemaSerialization),
 * иначе формы неизбежно расходятся.
 */
function buildSchemaPayload(): unknown {
  return serializeSchema({
    canvasSize: canvasSize.value,
    sectors: sectors.value,
    statics: statics.value,
    backgrounds: backgrounds.value,
  })
}

/** Реальное сохранение черновика на сервер. Повторные вызовы сериализуются. */
async function persistSchema(): Promise<boolean> {
  if (!hallPublicId.value || published.value !== null || draftConflict.value) return false
  if (!navigator.onLine) {
    autosave.value = 'offline'
    return false
  }
  if (persistInFlight) {
    const saved = await persistInFlight
    if (!saved) return false
    return persistedEditRevision.value >= editRevision.value ? true : persistSchema()
  }

  const requestedEditRevision = editRevision.value
  const requestedLoadToken = requestToken.current()
  const versionId = currentVersionId
  const payload: Record<string, unknown> = { payload: buildSchemaPayload() }
  if (versionId !== null) {
    payload.version_id = versionId
    if (currentSchemaRevision !== null) payload.base_revision = currentSchemaRevision
  }

  const operation = (async (): Promise<boolean> => {
    try {
      const res = await send<{ id: number; version: number; revision: number }>(
        `/venues/${hallPublicId.value}/schema-versions/draft`,
        'POST',
        payload,
      )
      // Площадку переключили, пока запрос был в полёте: ответ относится к
      // предыдущему редактору. Применять его revision/id/version опасно —
      // следующий autosave уйдёт с несуществующим base_revision.
      if (!requestToken.isCurrent(requestedLoadToken)) return false
      const d = res.data
      if (typeof d === 'object' && d) {
        if (typeof d.id === 'number') {
          currentVersionId = d.id
          draftVersionId.value = d.id
        }
        if (typeof d.revision === 'number') currentSchemaRevision = d.revision
        if (typeof d.version === 'number' && d.version > 0) draftVersion.value = d.version
      }
      persistedEditRevision.value = requestedEditRevision
      autosave.value = hasUnsavedChanges.value ? 'saving' : 'saved'
      autosaveErrors.value = []
      autosaveErrorKind.value = null
      draftConflict.value = false
      lastSavedAt.value = Date.now()
      return true
    } catch (e) {
      if (!requestToken.isCurrent(requestedLoadToken)) return false
      if (e instanceof ApiError && e.status === 409 && e.code === 'SCHEMA_DRAFT_CONFLICT') {
        draftConflict.value = true
        autosave.value = 'error'
        autosaveErrorKind.value = 'conflict'
        autosaveErrors.value = [e.message || 'Черновик изменён другим редактором']
        return false
      }
      if (e instanceof ApiError && e.status === 422) {
        autosave.value = 'error'
        autosaveErrorKind.value = 'validation'
        autosaveErrors.value = describeValidationErrors(e)
      } else {
        autosave.value = navigator.onLine ? 'error' : 'offline'
        autosaveErrorKind.value = 'network'
        autosaveErrors.value = e instanceof Error ? [e.message] : []
      }
      return false
    }
  })()
  let tracked: Promise<boolean>
  tracked = operation.finally(() => {
    if (persistInFlight === tracked) persistInFlight = null
  })
  persistInFlight = tracked
  return tracked
}

/** Отменить debounce и дождаться сохранения именно последнего состояния. */
async function flushAutosave(): Promise<boolean> {
  while (true) {
    if (saveTimer) {
      clearTimeout(saveTimer)
      saveTimer = null
    }
    if (persistedEditRevision.value >= editRevision.value && currentVersionId !== null) return true
    if (!await persistSchema()) return false
  }
}

// Внутри SPA можно дождаться записи; закрытие вкладки допускает только
// стандартное предупреждение браузера (асинхронный запрос там ненадёжен).
async function prepareToLeave(): Promise<boolean> {
  if (isPublishing.value || isLeaving.value || isImporting.value) return false
  await nextTick()
  if (!hasUnsavedChanges.value) return true
  isLeaving.value = true
  try {
    if (await flushAutosave()) return true
    const discard = window.confirm('Изменения схемы не сохранены. Уйти и потерять их? Можно остаться и экспортировать схему в JSON.')
    if (discard && saveTimer) { clearTimeout(saveTimer); saveTimer = null }
    return discard
  } finally {
    isLeaving.value = false
  }
}

function beforeUnload(event: BeforeUnloadEvent): void {
  if (!hasUnsavedChanges.value && !isPublishing.value && !isImporting.value) return
  event.preventDefault()
  event.returnValue = ''
}

function retrySave(): void {
  if (hasUnsavedChanges.value && !draftConflict.value && !editorBusy.value) void flushAutosave()
}

onBeforeRouteLeave(prepareToLeave)
onBeforeRouteUpdate(prepareToLeave)
watch(() => route.params.publicId, () => { void loadFromServer() })
onMounted(() => {
  window.addEventListener('beforeunload', beforeUnload)
  window.addEventListener('online', retrySave)
})
onUnmounted(() => {
  window.removeEventListener('beforeunload', beforeUnload)
  window.removeEventListener('online', retrySave)
})

/** Путь восстановления после 409: перезагрузить серверную версию схемы. */
async function reloadAfterConflict(): Promise<void> {
  if (!window.confirm('Схема изменена другим редактором. Перезагрузить серверную версию? Локальные правки будут потеряны.')) return
  draftConflict.value = false
  autosaveErrorKind.value = null
  await loadFromServer()
}

/** Сообщение об ошибке + список деталей валидации из конверта ответа (§66). */
function describeValidationErrors(e: ApiError): string[] {
  const out: string[] = []
  if (e.message) out.push(e.message)
  if (e.details) {
    for (const [field, msgs] of Object.entries(e.details)) {
      for (const m of Array.isArray(msgs) ? msgs : [String(msgs)]) {
        const line = `${field}: ${m}`
        if (!out.includes(line)) out.push(line)
      }
    }
  }
  return out.slice(0, 5)
}

watch(
  [sectors, statics, backgrounds, canvasSize],
  () => {
    if (isHydratingSchema || published.value !== null) return
    // Во время drag модель мутирует на каждом mousemove. Сохранять промежуточные
    // координаты нельзя: сервер получит наложения и вернёт 422. Финальное
    // сохранение планируют dragend-обработчики.
    if (typeof Konva.isDragging === 'function' && Konva.isDragging()) return
    scheduleAutosave()
  },
  { deep: true },
)

/* ── Публикация ────────────────────────────────────────────────────── */

const isLocked = computed(() => published.value !== null || editorBusy.value)

function publish(): void {
  if (isLocked.value) return
  const hasSellableContent = sectors.value.some((sector) => sector.seats.length > 0)
    || statics.value.some((object) => object.kind === 'standing' && (object.capacity ?? 0) > 0)
  if (!hasSellableContent) {
    ui.notify('rose', 'Нечего публиковать', 'Добавьте места или стоячую зону с вместимостью')
    return
  }

  async function doPublish(): Promise<void> {
    isPublishing.value = true
    try {
      await nextTick()
      if (!await flushAutosave()) {
        ui.notify('rose', 'Черновик не сохранён', 'Исправьте ошибку автосохранения и повторите публикацию')
        return
      }
      if (!currentVersionId || !hallPublicId.value) {
        ui.notify('rose', 'Черновик не сохранён', 'Не удалось создать черновик на сервере')
        return
      }
      const res = await send<{ id: number; version: number; status: string }>(
        `/venues/${hallPublicId.value}/schema-versions/${currentVersionId}/publish`,
        'POST',
        { base_revision: currentSchemaRevision },
      )
      const d = res.data
      const publishedNo = (typeof d === 'object' && d && typeof d.version === 'number') ? d.version : draftVersion.value
      published.value = publishedNo
      loadedPublished.value = publishedNo
      draftVersion.value = publishedNo + 1
      autosave.value = 'saved'
      ui.notify(
        'mint',
        `Версия ${publishedNo} опубликована`,
        'Схема стала неизменяемой: правки создадут новую версию',
      )
      // Возврат к мероприятию после публикации схемы (сценарий создания
      // мероприятия без готовой схемы): черновик мероприятия уже сохранён,
      // данные восстанавливаются из localStorage на странице мероприятия.
      const returnUrl = route.query.return
      if (typeof returnUrl === 'string' && returnUrl) {
        setTimeout(() => router.push(returnUrl), 600)
      }
    } catch (e) {
      autosave.value = 'error'
      autosaveErrorKind.value = 'network'
      ui.notify('rose', 'Ошибка публикации', e instanceof ApiError ? e.message : 'Не удалось опубликовать схему')
      if (e instanceof ApiError && e.code === 'SCHEMA_DRAFT_CONFLICT') {
        draftConflict.value = true
        autosaveErrorKind.value = 'conflict'
        autosaveErrors.value = [e.message]
      }
    } finally {
      isPublishing.value = false
    }
  }
  void doPublish()
}

function newVersion(): void {
  if (editorBusy.value) return
  published.value = null
  currentVersionId = null
  currentSchemaRevision = null
  draftVersionId.value = null
  persistedEditRevision.value = -1
  editorHistory.reset()
  scheduleAutosave()
  ui.notify('brand', 'Новый черновик', `Правки попадут в версию ${draftVersion.value}`)
}

/* ── Загрузка схемы с сервера (API) ───────────────────────────────── */

/**
 * Сконвертировать серверную схему в состояние редактора.
 *
 * Вся логика разбора (два формата, нормировка координат, цены по рядам,
 * восстановление подложек и статики) живёт в schemaSerialization.ts — там её
 * можно покрыть юнит-тестами. Здесь остаётся только применение результата к
 * ref'ам компонента.
 */
function applyServerSchema(raw: unknown): void {
  const parsed = parseSchemaPayload(raw, canvasSize.value)

  canvasSize.value = parsed.canvas
  statics.value = parsed.statics
  backgrounds.value = parsed.backgrounds

  if (parsed.sectors.length > 0) {
    sectors.value = parsed.sectors

    // Легаси-схемы «БД-формата» приходят стоячей зоной-сектором без геометрии
    // (все места в одной точке). Дорисовываем её подпись, иначе зал выглядит
    // пустым. Для редакторского формата зона уже есть в staticObjects, поэтому
    // функция возвращает null — импорт остаётся идемпотентным.
    // Сектора без мест сервер всё равно отвергнет как пустые: говорим об этом
  // сразу, а не после ошибки автосохранения.
  if (parsed.droppedSectors.length > 0) {
    ui.notify(
      'sun',
      'Часть секторов пропущена',
      `Без мест: ${parsed.droppedSectors.slice(0, 5).join(', ')}${parsed.droppedSectors.length > 5 ? ` и ещё ${parsed.droppedSectors.length - 5}` : ''}`,
    )
  }
  const zone = danceZoneFor(parsed.format, parsed.sectors, parsed.statics, parsed.canvas)
    if (zone) statics.value = [...statics.value, zone]
  } else if (parsed.format === 'empty') {
    // B8: импорт файла БЕЗ секторов обязан очищать схему, а не оставлять
    // старое содержимое с ложным уведомлением «Схема импортирована».
    // Пустой массив — тоже данные: это осознанный «пустой зал».
    sectors.value = []
    selectedSeatIds.value = new Set()
    selectedSectorId.value = null
    selectedStaticIds.value = new Set()
  }
}

/** Загрузить зал и его версии с сервера. */
async function loadFromServer(): Promise<void> {
  if (saveTimer) { clearTimeout(saveTimer); saveTimer = null }
  // Все запросы, уже ушедшие на сервер, становятся «чужими»: их ответы не
  // должны трогать текущее состояние редактора.
  requestToken.next()
  hallLoadState.value = 'loading'
  const pid = route.params.publicId
  if (typeof pid !== 'string' || !pid) {
    hallLoadState.value = 'error'
    ui.notify('rose', 'Нет зала', 'URL редактора должен содержать publicId (/admin/halls/:publicId/editor)')
    return
  }
  hallPublicId.value = pid
  currentVersionId = null
  currentSchemaRevision = null
  draftVersionId.value = null
  isHydratingSchema = true
  try {
    const res = await get<{ data: Array<Record<string, unknown>> }>(`/venues/${pid}/schema-versions`)
    const inner = res.data
    const versions = Array.isArray(inner) ? inner : (Array.isArray(inner?.data) ? inner.data : [])
    published.value = null
    loadedPublished.value = null
    draftConflict.value = false
    autosaveErrors.value = []
    autosaveErrorKind.value = null
    sectors.value = []
    statics.value = []
    backgrounds.value = []
    selectedSectorId.value = null
    selectedSeatIds.value = new Set()
    selectedStaticIds.value = new Set()
    selectedBgIds.value = new Set()
    canvasSize.value = { width: 900, height: 520 }
    editorHistory.reset()
    // Стартовый номер черновика НЕ фиксирован: он вычисляется из всех версий
    // зала (max(version)+1 для нового черновика), чтобы не «перезапускаться»
    // на v1 после публикации и не конфликтовать с серверной нумерацией.
    let maxVersionNo = 0
    for (const v of versions) {
      const n = Number(v.version ?? 0)
      if (Number.isFinite(n) && n > maxVersionNo) maxVersionNo = n
    }
    // Выбираем черновик, иначе последнюю опубликованную.
    const draft = versions.find((v) => v.status === 'draft')
    const publishedV = versions.find((v) => v.status === 'published')
    const chosen = draft ?? publishedV
    if (chosen) {
      const versionNo = Number(chosen.version ?? 0)
      currentVersionId = Number(chosen.id ?? 0)
      currentSchemaRevision = typeof chosen.revision === 'number' ? chosen.revision : 1
      if (chosen.status === 'published') {
        published.value = versionNo
        loadedPublished.value = versionNo
        // Черновик после публикации — следующий за максимальной версией зала.
        draftVersion.value = Math.max(versionNo, maxVersionNo) + 1
      } else {
        draftVersion.value = versionNo > 0 ? versionNo : maxVersionNo + 1
        draftVersionId.value = Number(chosen.id ?? null)
      }
      // Список версий лёгкий: геометрию догружаем только выбранной версии.
      const detail = await get<Record<string, unknown>>(
        `/venues/${pid}/schema-versions/${chosen.id}`
      )
      const schema = detail.data?.schema
      if (schema) { applyServerSchema(schema); fit() }
      // Фон мог быть сохранён не в payload, а в отдельную колонку
      // background_url (+ width/height версии) — если в схеме фона нет,
      // восстанавливаем его из колонок, иначе F5 «теряет» подложку (B7).
      if (backgrounds.value.length === 0 && typeof chosen.background_url === 'string' && chosen.background_url) {
        backgrounds.value = [{
          id: 'bg-column',
          src: chosen.background_url,
          x: 0,
          y: 0,
          width: Number(chosen.width) > 0 ? Number(chosen.width) : canvasSize.value.width,
          height: Number(chosen.height) > 0 ? Number(chosen.height) : canvasSize.value.height,
          rotation: 0,
          locked: false,
          opacity: 1,
        }]
      }
      ui.notify('brand', chosen.status === 'published' ? 'Опубликована' : 'Черновик загружен', `Версия ${versionNo}`)
    } else {
      draftVersion.value = maxVersionNo + 1
      ui.notify('brand', 'Черновик', 'У зала ещё нет схем — создайте новую')
    }
    hallLoadState.value = 'ok'
    autosave.value = 'saved'
  } catch (e) {
    hallLoadState.value = 'error'
    ui.notify('rose', 'Ошибка загрузки', e instanceof Error ? e.message : String(e))
  } finally {
    await nextTick()
    isHydratingSchema = false
    if (hallLoadState.value === 'ok') persistedEditRevision.value = editRevision.value
  }
}

/* ── Экспорт Schema JSON (§54) ─────────────────────────────────────── */

function exportSchema(): void {
  // Ровно тот же payload, что уходит в автосохранение, — файл и черновик
  // на сервере не могут разойтись.
  const schema = buildSchemaPayload()
  const blob = new Blob([JSON.stringify(schema, null, 2)], { type: 'application/json' })
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = `hall-schema-v${published.value ?? draftVersion.value}.json`
  a.click()
  URL.revokeObjectURL(url)
  ui.notify('brand', 'Схема экспортирована', 'Файл hall-schema.json сохранён')
}

  /* ── Импорт Schema JSON (из файла Афиши или экспорта) ─────────────── */

  const jsonInput = ref<HTMLInputElement | null>(null)
  function importJsonClick(): void {
    if (editorBusy.value) return
    jsonInput.value?.click()
  }

  function onJsonChosen(event: Event): void {
    const input = event.target as HTMLInputElement
    const file = input.files?.[0]
    // Сброс value, чтобы можно было выбрать тот же файл повторно
    input.value = ''
    if (!file) return
    // Отчёт предыдущего hallplan импорта не должен «залипать» на новом файле.
    importWarning.value = null
    importReport.value = null
    importDiff.value = null
    if (file.size > 5 * 1024 * 1024) {
      ui.notify('rose', 'Файл слишком большой', 'Размер JSON не должен превышать 5 МБ')
      return
    }
    const reader = new FileReader()
    reader.onload = async () => {
      if (editorBusy.value) return
      let data: unknown
      try {
        data = JSON.parse(reader.result as string)
      } catch {
        ui.notify('rose', 'Ошибка импорта', 'Файл не является корректным JSON')
        return
      }
      const source = data as { levels?: unknown; hallplan?: unknown; result?: { hallplan?: unknown } } | null
      if (source && (source.levels || source.hallplan || source.result?.hallplan)) {
        isImporting.value = true
        try {
          const response = await send<{ schema: unknown; warning: string; report?: Record<string, unknown> }>('/venues/import-hallplan', 'POST', { hallplan: data })
          data = response.data.schema
          importWarning.value = response.data.warning
          importReport.value = response.data.report ?? null
          // Повторный импорт показываем как сравнение с черновиком;
          // ошибка сравнения не должна разрушать уже сконвертированную схему.
          importDiff.value = null
          if (hallPublicId.value) {
            try {
              const comparison = await send<{ diff: Record<string, unknown> }>('/venues/import-hallplan/compare', 'POST', {
                hallplan: data,
                venue_public_id: hallPublicId.value,
                base_revision: currentSchemaRevision,
              })
              importDiff.value = comparison.data.diff
            } catch {
              // Схема импортируется и без сравнения (например, новый зал).
            }
          }
        } catch (error) {
          ui.notify('rose', 'Импорт отклонён', error instanceof Error ? error.message : 'Не удалось преобразовать hallplan')
          return
        } finally {
          isImporting.value = false
        }
      }
      // Валидируем СНАЧАЛА — плохой файл не должен затирать рабочую схему
      // и не должен сообщать об успехе (§54: конкретная ошибка по полям).
      const errors = validateSchema(data)
      if (errors) {
        const shown = errors.slice(0, 4).join('; ')
        ui.notify('rose', 'Импорт отклонён', errors.length > 4 ? `${shown} …(+${errors.length - 4})` : shown)
        return
      }
      const before = {
        sectors: JSON.parse(JSON.stringify(sectors.value)) as ESector[],
        statics: JSON.parse(JSON.stringify(statics.value)) as EStatic[],
        backgrounds: JSON.parse(JSON.stringify(backgrounds.value)) as EBackground[],
        canvasSize: { ...canvasSize.value },
        selectedSeatIds: [...selectedSeatIds.value],
        selectedSectorId: selectedSectorId.value,
        selectedStaticIds: [...selectedStaticIds.value],
        selectedBgIds: [...selectedBgIds.value],
        published: published.value,
        loadedPublished: loadedPublished.value,
        draftVersion: draftVersion.value,
        draftVersionId: draftVersionId.value,
        currentVersionId,
        currentSchemaRevision,
        history: editorHistory.history.value.slice(),
        future: editorHistory.future.value.slice(),
      }
      try {
        const root = unwrapSchemaRoot(data)
        if (!root) throw new Error('Файл должен содержать JSON-объект схемы зала')
        // Если загружали поверх published — снимем блокировку и ЯВНО запланируем
        // сохранение: во время applyServerSchema watcher молчал (published !== null),
        // поэтому импорт жил только в памяти до следующей правки.
        if (published.value !== null) {
          newVersion()
        }
        snapshot()
        applyServerSchema(root)
        scheduleAutosave()
        const count = sectors.value.reduce((acc, s) => acc + s.seats.length, 0)
        ui.notify('mint', 'Схема импортирована', `${sectors.value.length} ${plural(sectors.value.length, 'сектор', 'сектора', 'секторов')}, ${seatsLabel(count)}`)
      } catch (e) {
        sectors.value = before.sectors
        statics.value = before.statics
        backgrounds.value = before.backgrounds
        canvasSize.value = before.canvasSize
        selectedSeatIds.value = new Set(before.selectedSeatIds)
        selectedSectorId.value = before.selectedSectorId
        selectedStaticIds.value = new Set(before.selectedStaticIds)
        selectedBgIds.value = new Set(before.selectedBgIds)
        published.value = before.published
        loadedPublished.value = before.loadedPublished
        draftVersion.value = before.draftVersion
        draftVersionId.value = before.draftVersionId
        currentVersionId = before.currentVersionId
        currentSchemaRevision = before.currentSchemaRevision
        editorHistory.history.value = before.history
        editorHistory.future.value = before.future
        ui.notify('rose', 'Ошибка импорта', e instanceof Error ? e.message : String(e))
      }
    }
    reader.onerror = () => {
      ui.notify('rose', 'Ошибка чтения', 'Не удалось прочитать файл')
    }
    reader.readAsText(file)
  }

  /* ── Фон-изображение (§51) ────────────────────────────────────────── */

const imageInput = ref<HTMLInputElement | null>(null)
/**
 * Data URL фона уезжает внутри `template_json`, а сервер ограничивает весь
 * payload 2 МБ (`HallService::assertPayloadSize`). base64 добавляет ~33%,
 * поэтому держим запас под саму схему. Раньше большой файл тихо уходил в
 * автосохранение и ломал его уже после того, как администратор увидел фон.
 */
function triggerImageUpload(): void {
  if (tool.value === 'image') imageInput.value?.click()
}
function onImageChosen(event: Event): void {
  const file = (event.target as HTMLInputElement).files?.[0]
  if (!file) {
    tool.value = 'select'
    return
  }
  if (!['image/png', 'image/jpeg', 'image/webp', 'image/svg+xml'].includes(file.type)) {
    ui.notify('rose', 'Формат не поддерживается', 'Только PNG, JPG, WEBP или SVG')
    tool.value = 'select'
    imageInput.value && (imageInput.value.value = '')
    return
  }
  // Проверяем размер до чтения: data URL почти всегда превышает серверный
  // лимит payload в 2 МБ раньше, чем сама схема.
  const dataUrlBytes = backgroundDataUrlBytes(file.size)
  if (dataUrlBytes > BACKGROUND_MAX_DATA_URL_BYTES) {
    ui.notify(
      'rose',
      'Изображение слишком большое',
      `Максимум ~1.1 МБ файла (сейчас ${humanSize(file.size)}): схема не поместится в лимит сервера`,
    )
    tool.value = 'select'
    if (imageInput.value) imageInput.value.value = ''
    return
  }

  const reader = new FileReader()
  reader.onload = () => {
    if (isLocked.value) return
    snapshot()
    backgrounds.value.push({
      id: nextId('bg'),
      src: String(reader.result),
      x: 0,
      y: 0,
      width: canvasSize.value.width,
      height: canvasSize.value.height,
      rotation: 0,
      locked: false,
      opacity: 1,
    })
    tool.value = 'select' // диалог фона — одноразовый, не режим холста
  }
  reader.onerror = () => { tool.value = 'select' }
  reader.readAsDataURL(file)
  if (imageInput.value) imageInput.value.value = ''
}

/* ── Холст Konva (§46: 9 слоёв) ───────────────────────────────────── */

const canvasHost = ref<HTMLDivElement | null>(null)
let stage: Konva.Stage | null = null
let bgLayer: Konva.Layer | null = null
let staticLayer: Konva.Layer | null = null
let sectorLayer: Konva.Layer | null = null
let guidesLayer: Konva.Layer | null = null
let selectionLayer: Konva.Layer | null = null
let observer: ResizeObserver | null = null
/** Наблюдатель за шириной контейнера редактора (режим панелей: статика/поверх). */
let layoutObserver: ResizeObserver | null = null

const COLORS = {
  standard: '#24B8E8',
  vip: '#F5B417',
  accessible: '#2AA3FF',
  selected: '#6D4AFF',
  stage: '#F0F2F5',
}

const seatPriceColors = computed(() => buildSeatPricePalette(
  sectors.value.flatMap((sector) => sector.seats.map((seat) => effectiveSeatPrice(seat, sector))),
))
const seatPriceLegend = computed(() => [...seatPriceColors.value].map(([price, color]) => ({ price, color })))

function seatFill(seat: ESeat, sector: ESector): string {
  const price = effectiveSeatPrice(seat, sector)
  return seatPriceColors.value.get(price) ?? COLORS[seat.kind]
}

function draw(): void {
  if (!stage) return
  bgLayer?.destroyChildren()
  staticLayer?.destroyChildren()
  sectorLayer?.destroyChildren()
  guidesLayer?.destroyChildren()
  selectionLayer?.destroyChildren()

  // Слой 1: фон-изображение (§51). Картинка — в группе с якорями: её можно
  // тянуть (move), масштабировать за правый нижний угол и вращать за верхний
  // правый. Значения пишутся обратно в модель (bg.x/y/width/height/rotation),
  // поэтому автосохранение (§52) подхватывает правку фона. Закрытый (locked)
  // фон не перетаскивается; при isLocked (published) — editing вообще выключен.
  const canEditBg = published.value === null && !isLocked.value
  for (const bg of backgrounds.value) {
    const img = new Image()
    img.onload = () => {
      if (!bgLayer) return
      const bgDraggable = canEditBg && !bg.locked
      const group = new Konva.Group({
        id: bg.id,
        name: 'background-image',
        x: bg.x + bg.width / 2,
        y: bg.y + bg.height / 2,
        rotation: bg.rotation,
        draggable: bgDraggable,
      })
      group.add(new Konva.Image({
        image: img,
        x: -bg.width / 2,
        y: -bg.height / 2,
        width: bg.width,
        height: bg.height,
        opacity: bg.opacity,
        name: 'bg-picture',
      }))
      if (selectedBgIds.value.has(bg.id)) {
        group.add(new Konva.Rect({
          x: -bg.width / 2, y: -bg.height / 2, width: bg.width, height: bg.height,
          stroke: '#8E74FF', dash: [6, 4], strokeWidth: 1, listening: false,
        }))
        if (bgDraggable) {
          // Якорь масштаба (правый нижний угол).
          group.add(new Konva.Circle({
            x: bg.width / 2, y: bg.height / 2, radius: 6, fill: '#8E74FF',
            stroke: '#FFFFFF', strokeWidth: 1, name: 'bg-resize', draggable: true,
          }))
          // Якорь поворота (над правым верхним углом).
          group.add(new Konva.Line({
            points: [bg.width / 2, -bg.height / 2, bg.width / 2, -bg.height / 2 - 28],
            stroke: '#8E74FF', strokeWidth: 1, listening: false,
          }))
          group.add(new Konva.Circle({
            x: bg.width / 2, y: -bg.height / 2 - 28, radius: 6, fill: '#F5B417',
            stroke: '#FFFFFF', strokeWidth: 1, name: 'bg-rotate', draggable: true,
          }))
        }
      }
      group.on('click', (e) => {
        if (tool.value !== 'select') return
        e.cancelBubble = true
        pickBackground(bg.id)
      })
      group.on('dragstart', () => { beginMoveSnapshot() })
      group.on('dragmove', () => {
        bg.x = Math.round(group.x() - bg.width / 2)
        bg.y = Math.round(group.y() - bg.height / 2)
      })
      group.on('dragend', () => {
        endMoveSnapshot()
        scheduleAutosave()
        // Координаты писались в модель в dragmove, пока watcher был на паузе
        // (Konva.isDragging) — финальную перерисовку делаем здесь.
        draw()
      })
      // Якоря живут внутри группы: их drag не должен двигать саму группу.
      group.on('dragstart', (e) => {
        const n = (e.target as Konva.Node).name()
        if (n === 'bg-resize' || n === 'bg-rotate') {
          e.cancelBubble = true
          beginMoveSnapshot()
        }
      })
      group.on('dragmove', (e) => {
        const node = e.target as Konva.Shape
        const n = node.name()
        if (n === 'bg-resize') {
          const pos = node.getAbsolutePosition(stage ?? undefined)
          const inv = group.getAbsoluteTransform().copy().invert()
          const local = inv.point(pos)
          const w = Math.max(10, Math.min(20000, Math.round((local.x + bg.width / 2) * 2)))
          const h = Math.max(10, Math.min(20000, Math.round((local.y + bg.height / 2) * 2)))
          bg.width = w
          bg.height = h
          // Точечная правка вместо draw(): полная перерисовка уничтожила бы
          // тянущийся якорь (жест замирал после первого движения). Картинка
          // центрирована в группе — при смене размера сдвигается центр.
          const pic = group.findOne<Konva.Image>('.bg-picture')
          pic?.setAttrs({ x: -bg.width / 2, y: -bg.height / 2, width: bg.width, height: bg.height })
          group.position({ x: bg.x + bg.width / 2, y: bg.y + bg.height / 2 })
          bgLayer?.batchDraw()
        } else if (n === 'bg-rotate') {
          const pos = node.getAbsolutePosition(stage ?? undefined)
          const center = group.getAbsolutePosition(stage ?? undefined)
          // Ручка стоит в (w/2, -h/2-28), а не строго над центром: её базовый
          // угол ненулевой. Без вычитания первого движения давало скачок ~57°.
          const baseAngle = Math.atan2(-(bg.height / 2 + 28), bg.width / 2)
          const deg = (Math.atan2(pos.y - center.y, pos.x - center.x) - baseAngle) * 180 / Math.PI
          bg.rotation = Math.round(((deg % 360) + 360) % 360)
          group.rotation(bg.rotation)
          bgLayer?.batchDraw()
        }
      })
      group.on('dragend', (e) => {
        const n = (e.target as Konva.Node).name()
        if (n === 'bg-resize' || n === 'bg-rotate') {
          endMoveSnapshot()
          scheduleAutosave()
        }
      })
      bgLayer.add(group)
      bgLayer.draw()
    }
    img.src = bg.src
  }

  // Слой 2: статические объекты (§46: static_objects). Все фигуры — с id,
  // чтобы по ним можно было кликать (выбор) и перетаскивать (правка §47).
  const canEdit = published.value === null && !isLocked.value && tool.value !== 'pan'
  for (const s of statics.value) {
    const nodes: Konva.Node[] = []
    const stOpacity = clampFloatOrNull(s.opacity, 0, 1) ?? 1
    if (s.kind === 'entrance') {
      nodes.push(new Konva.Arrow({ points: [0, 0, 24, -18], pointerLength: 8, pointerWidth: 8, fill: '#A5F5DE', stroke: '#00C48C', strokeWidth: 2, opacity: stOpacity }))
      if (s.text) nodes.push(new Konva.Text({ x: 28, y: -8, text: s.text, fontSize: 11, fill: '#A5F5DE', listening: false, opacity: stOpacity }))
    } else if (s.kind === 'label' && s.text) {
      nodes.push(new Konva.Text({ text: s.text, fontSize: 14, fill: '#B0A0FF', opacity: stOpacity }))
    } else if (s.kind === 'table') {
      nodes.push(new Konva.Rect({ width: s.width ?? 44, height: s.height ?? 32, cornerRadius: 10, fill: '#F4F5F7', stroke: '#D5D9E0', strokeWidth: 1, opacity: stOpacity }))
      nodes.push(new Konva.Text({ y: (s.height ?? 32) / 2 - 6, width: s.width ?? 44, align: 'center', text: 'Стол', fontSize: 10, fill: '#626B78', listening: false, opacity: stOpacity }))
    } else if (s.kind === 'stage') {
      nodes.push(new Konva.Rect({
        width: s.width ?? 260,
        height: s.height ?? 34,
        cornerRadius: [4, 4, 16, 16],
        fill: COLORS.stage,
        stroke: '#D5D9E0',
        strokeWidth: 1,
        opacity: stOpacity,
      }))
      nodes.push(new Konva.Text({ y: 10, width: s.width ?? 260, align: 'center', text: s.text || 'СЦЕНА', fontSize: 12, fontStyle: 'bold', letterSpacing: 2, fill: '#596273', listening: false, opacity: stOpacity }))
    } else if (s.kind === 'standing' && s.width && s.height) {
      nodes.push(new Konva.Rect({ width: s.width, height: s.height, fill: 'rgba(234,237,241,0.72)', stroke: '#AEB5C0', strokeWidth: 1.5, dash: [7, 5], opacity: stOpacity }))
      if (s.text) nodes.push(new Konva.Text({ x: -40, y: -22, width: s.width + 80, align: 'center', text: s.text, fontSize: 13, fontStyle: 'bold', fill: '#596273', listening: false, opacity: stOpacity }))
    }
    if (nodes.length === 0) continue
    const isSelected = selectedStaticIds.value.has(s.id)
    const group = new Konva.Group({
      id: s.id,
      name: 'static-object',
      x: s.x,
      y: s.y,
      rotation: s.rotation ?? 0,
      // locked-объект нельзя тянуть (§48), но выделить и редактировать свойства — можно.
      draggable: canEdit && !s.locked,
    })
    for (const n of nodes) group.add(n as Konva.Shape)
    group.on('click', (e) => {
      if (tool.value !== 'select') return
      e.cancelBubble = true
      pickStatic(s.id, e.evt.shiftKey || e.evt.ctrlKey || e.evt.metaKey)
    })
    // Двойной клик — снять выделение (быстрый выход из панели свойств).
    group.on('dblclick', (e) => {
      e.cancelBubble = true
      selectedStaticIds.value = new Set()
    })
    group.on('dragstart', () => {
      beginMoveSnapshot()
      // Конвейер: если объект не был в выделении — он становится единственным
      // выделенным; если был — тянутся все выделенные статики (см. dragmove).
      if (!selectedStaticIds.value.has(s.id)) selectedStaticIds.value = new Set([s.id])
      dragOffsets.clear()
      for (const o of statics.value) {
        if (selectedStaticIds.value.has(o.id)) dragOffsets.set(o.id, { dx: o.x - s.x, dy: o.y - s.y })
      }
    })
    group.on('dragmove', () => {
      const nx = Math.round(group.x())
      const ny = Math.round(group.y())
      for (const o of statics.value) {
        const off = dragOffsets.get(o.id)
        if (!off) continue
        o.x = o.id === s.id ? nx : nx + off.dx
        o.y = o.id === s.id ? ny : ny + off.dy
        // Соседей по выделению двигаем вручную: watcher не перерисовывает
        // холст во время drag, а Konva мышью двигает только тянущийся узел.
        if (o.id !== s.id) {
          const node = staticLayer?.getChildren((n) => n.id() === o.id)[0]
          node?.position({ x: o.x, y: o.y })
        }
      }
    })
    group.on('dragend', () => {
      // Разрешаем следующий снапшот «до» для нового перемещения — иначе
      // флаг остался бы true навсегда и история перестала бы фиксировать
      // любые последующие drag'и (дефект A8).
      endMoveSnapshot()
      scheduleAutosave()
      // Координаты писались в модель в dragmove, пока watcher был на паузе
      // (Konva.isDragging) — финальную перерисовку делаем здесь.
      draw()
    })
    staticLayer?.add(group)
    if (isSelected) {
      const bb = group.getClientRect({ relativeTo: group.getParent() as Konva.Layer ?? undefined })
      selectionLayer?.add(new Konva.Rect({
        x: s.x - 4, y: s.y - 4, width: Math.max(bb.width, 20) + 8, height: Math.max(bb.height, 16) + 8,
        stroke: '#8E74FF', dash: [4, 4], strokeWidth: 1, listening: false,
      }))
    }
  }

  // Слой 3: секторы + места (§46: sectors, rows, seats)
    for (const sector of sectors.value) {
      // Сектор тянется целиком только когда НЕ выбраны отдельные места —
      // иначе mousedown по выделенному местуKonva отдал бы drag группе
      // сектора и перемещение мест стало бы невозможным (§48).
      const seatsSelectedHere = selectedSeatIds.value.size > 0
        && sector.seats.some((s) => selectedSeatIds.value.has(s.id))
      const group = new Konva.Group({
      id: sector.id,
      name: 'sector-group',
      x: sector.x,
      y: sector.y,
      draggable: !isLocked.value && tool.value !== 'pan' && !seatsSelectedHere,
    })

    // Наименование «Столы на танцполе» не делает сектор standing: столы остаются
    // продаваемыми местами, а овал рисуем только для настоящей или вырожденной зоны.
    const isTableSector = sector.shape === 'table' || sector.name.toLocaleLowerCase('ru').includes('стол')

    // Подпись сектора — как на виджетах Яндекса. У банкетных столов подписи
    // над сектором нет вовсе: в «Вавилоне» 62 стола стоят вплотную, и длинные
    // «Столы на танцполе · стол N · от 1 000 ₽» перекрывали друг друга в
    // кашу. Номер стола печатается на крышке (ниже), цена и название — в
    // инспекторе по клику. У рядовых секторов (партер, балкон) подпись
    // остаётся: она одна над секцией и ничего не перекрывает.
    if (!isTableSector) {
      group.add(
        new Konva.Text({
          y: -20,
          name: 'sector-label',
          text: `${sector.name} · от ${money(sector.priceMinor)}`,
          fontSize: 12,
          fontStyle: 'bold',
          fill: '#B0A0FF',
        }),
      )
    }

    // Для амфитеатра рисуем концентрические дуги-направляющие по рядам.
    if (sector.shape === 'arc') {
      const rowsCount = Math.max(...sector.seats.map((s) => s.row), 0)
      for (let r = 0; r < rowsCount; r += 1) {
        const R = sector.arcBaseR + r * sector.arcRowGap
        group.add(
          new Konva.Arc({
            x: sector.arcOffsetX,
            y: sector.arcOffsetY,
            innerRadius: R,
            outerRadius: R,
            angle: sector.arcSpread,
            rotation: 90 - sector.arcSpread / 2,
            stroke: '#8E74FF',
            strokeWidth: 1,
            opacity: 0.22,
            listening: false,
          }),
        )
      }
    }

    // «Танцпол» — не стоячая зона для продажи количества, а овал вокруг мест:
    // рисуем его только для настоящей или вырожденной (все места в точке) зоны.
    const seatsCollapsed = sector.seats.length > 1
      && sector.seats.every((seat) => seat.x === sector.seats[0].x && seat.y === sector.seats[0].y)
    const isDanceZone = !isTableSector && sector.seats.length > 0 && (
      sector.type === 'standing' || /^(танцпол|dance(?:\s*floor)?)$/i.test(sector.name.trim()) || seatsCollapsed
    )
    if (isDanceZone) {
      const cx = sector.seats[0].x + SEAT / 2
      const cy = sector.seats[0].y + SEAT / 2
      const R = 30 + Math.min(sector.seats.length, 10) * 3
      group.add(new Konva.Ellipse({
        x: cx,
        y: cy,
        radiusX: R,
        radiusY: R * 0.6,
        fill: 'rgba(234,237,241,0.72)',
        stroke: '#AEB5C0',
        strokeWidth: 1,
        dash: [6, 4],
        listening: false,
      }))
      group.add(new Konva.Text({
        x: cx + R + 6,
        y: cy - 6,
        text: `Танцпол · ${seatsLabel(sector.seats.length)}`,
        fontSize: 11,
        fill: '#596273',
        listening: false,
      }))
    }

            // Банкетный стол: рисуем «крышку» стола по центру кольца мест.
            if (sector.shape === 'table') {
              const t = tableLayout(sector)
              const topWidth = Math.max(12, t.ring * 0.46)
              const topHeight = Math.max(9, t.ring * 0.34)
              group.add(new Konva.Ellipse({
                x: t.cx,
                y: t.cy,
                radiusX: topWidth,
                radiusY: topHeight,
                fill: '#F4F5F7',
                stroke: '#D5D9E0',
                strokeWidth: 1,
                listening: false,
              }))
              const tableNumber = sector.name.match(/стол\s*№?\s*(\d+)/i)?.[1]
              if (tableNumber) {
                group.add(new Konva.Text({
                  x: t.cx - topWidth,
                  y: t.cy - 6,
                  width: topWidth * 2,
                  text: tableNumber,
                  align: 'center',
                  fontSize: 11,
                  fontStyle: 'bold',
                  fill: '#626B78',
                  listening: false,
                }))
              }
            }

            for (const seat of sector.seats) {
              if (isDanceZone) break
              const isSelected = selectedSeatIds.value.has(seat.id)
      const rect = new Konva.Circle({
        id: seat.id,
        name: 'seat',
        x: seat.x + SEAT / 2,
        y: seat.y + SEAT / 2,
        radius: SEAT / 2 - 1,
        fill: isSelected ? COLORS.selected : seatFill(seat, sector),
        stroke: isSelected ? '#FFFFFF' : 'rgba(22,35,56,0.18)',
        strokeWidth: isSelected ? 1.5 : 1,
        // Перетаскивание мест (§48): тянуть можно любое место инструментом
        // «Выделение» — dragstart сам выделит его (ниже). Раньше draggable
        // ставился только уже выделенным, и первая тяга по несинему месту
        // уходила в группу сектора: вместо места «уезжал» весь сектор.
        draggable: !isLocked.value && tool.value === 'select',
      })

      rect.on('click', (e) => {
        if (tool.value !== 'select') return
        e.cancelBubble = true
        pickSeat(seat.id, sector.id, e.evt.shiftKey || e.evt.ctrlKey || e.evt.metaKey)
      })
      rect.on('dragstart', () => {
        // Тяга без предварительного выделения: место само становится
        // выделением. Без этого dragstart фиксировал бы пустую модель
        // (seatDragBefore без места) — и место не двигалось бы вовсе.
        if (!selectedSeatIds.value.has(seat.id)) {
          selectedSeatIds.value = new Set([seat.id])
        }
        beginMoveSnapshot()
        // Групповой жест готовится в mousedown для ВСЕХ секторов. Не перезаписывать
        // его данными только текущего сектора — иначе Ctrl+A двигал один сектор.
        if (seatDragBefore.size === 0 || selectedSeatIds.value.size === 1) {
          seatDragIds = new Set(selectedSeatIds.value)
          seatDragBefore.clear()
          for (const owner of sectors.value) {
            for (const s of owner.seats) {
              if (seatDragIds.has(s.id)) {
                seatDragBefore.set(s.id, { sectorId: owner.id, row: s.row, x: s.x, y: s.y })
              }
            }
          }
        }
      })
      rect.on('dragmove', () => {
        const nx = Math.round(rect.x() - SEAT / 2)
        const ny = Math.round(rect.y() - SEAT / 2)
        const before = seatDragBefore.get(seat.id)
        if (!before) return
        const dx = nx - before.x
        const dy = ny - before.y
        // seatDragIds — это Set<строк>: деструктуризация `[id]` забирала
        // ПЕРВЫЙ СИМВОЛ id («t» из «table-…»), поиск места и запись
        // координат молча не выполнялись — Konva двигал узел визуально,
        // модель не менялась, и после перерисовки место «возвращалось».
        for (const id of seatDragIds) {
          const b = seatDragBefore.get(id)
          if (!b) continue
          const owner = sectors.value.find((s) => s.id === b.sectorId)
          const target = owner?.seats.find((s) => s.id === id)
          if (!owner || !target) continue
          target.x = b.x + dx
          target.y = b.y + dy
          // Соседей по выделению двигаем вручную: watcher не перерисовывает
          // холст во время drag (см. watch ниже), а Konva двигает мышью
          // только тот узел, за который тянут. id глобален на сцене — ищем
          // узел по всему stage, а не только в группе текущего сектора.
          if (id !== seat.id) {
            const node = stage?.findOne<Konva.Circle>(`#${id}`)
            node?.position({ x: target.x + SEAT / 2, y: target.y + SEAT / 2 })
          }
        }
      })
      rect.on('dragend', () => {
        // Места живут в координатах сектора: если место уехало за пределы
        // ряда/сектора — это «пересадка», её учтёт finalizeSeatMove.
        finalizeSeatMove()
        endMoveSnapshot()
        scheduleAutosave()
        seatDragIds = new Set()
        seatDragBefore.clear()
      })
      rect.on('mouseenter', () => { if (stage) stage.container().style.cursor = 'pointer' })
            rect.on('mouseleave', () => { if (stage) stage.container().style.cursor = 'default' })

            group.add(rect)

            // Номера показываем только у выделенного места: плотные карты остаются
            // читаемыми на общем плане, но точный номер виден при работе с местом.
            if (isSelected) {
              group.add(new Konva.Text({
                x: seat.x - 8,
                y: seat.y + SEAT + 2,
                width: SEAT + 16,
                text: String(seat.number),
                fontSize: 9,
                fill: '#475569',
                align: 'center',
                listening: false,
              }))
            }
          }

    group.on('click', (e) => {
      if (tool.value !== 'select') return
      if (e.target === group || (e.target as Konva.Node).name() === 'sector-label') selectedSectorId.value = sector.id
    })
    group.on('dragstart', () => { beginMoveSnapshot() })
    group.on('dragend', () => {
      // Перетаскивание сектора целиком сдвигает все его места в
      // canvas-пространстве: если сектор «въехал» местами в соседний,
      // сервер отклонил бы черновик 422 и правка потерялась бы после F5 —
      // тот же дефект, что и с местами, поэтому порог и откат те же.
      // Срабатывает и при драге места (dragend всплывает от круга к группе),
      // но тогда group.x() не изменился и проверка просто не выполняется.
      const nx = Math.round(group.x())
      const ny = Math.round(group.y())
      if (nx !== sector.x || ny !== sector.y) {
        const clashes = sectors.value.some((other) =>
          other.id !== sector.id
          && other.seats.some((o) =>
            sector.seats.some((s) =>
              Math.abs(nx + s.x - (other.x + o.x)) < 16 && Math.abs(ny + s.y - (other.y + o.y)) < 16,
            ),
          ),
        )
        if (clashes) {
          group.position({ x: sector.x, y: sector.y })
          ui.notify('sun', 'Сектор возвращён', 'На новом месте его места наложились бы на соседний сектор — сервер отклонил бы схему целиком. Отпустите сектор на свободное место.')
        } else {
          sector.x = nx
          sector.y = ny
        }
      }
      endMoveSnapshot()
      scheduleAutosave()
    })
    sectorLayer?.add(group)
  }

  // Слой 4: подсветка выделенного сектора
  if (selectedSectorId.value && !selectedSeatIds.value.size) {
    const sector = sectors.value.find((s) => s.id === selectedSectorId.value)
    if (sector) {
      const bb = bbox(sector)
      selectionLayer?.add(
        new Konva.Rect({
          x: sector.x + bb.x - 4,
          y: sector.y + bb.y - 4,
          width: bb.width + 8,
          height: bb.height + 8,
          stroke: '#8E74FF',
          dash: [4, 4],
          strokeWidth: 1,
        }),
      )
    }
  }

  bgLayer?.draw()
  staticLayer?.draw()
  sectorLayer?.draw()
  selectionLayer?.draw()
}

/*
 * Щипок двумя пальцами: Konva не даёт готового жеста, а колесо на планшете
 * недоступно. Масштабируем вокруг середины пальцев инкрементально — так центр
 * остаётся под пальцами даже при движении руки.
 */
let pinch: { lastDistance: number } | null = null

function touchPair(e: unknown): { distance: number; x: number; y: number } | null {
  // Konva отдаёт обёртку: сам жест лежит в `e.evt`, а не в `e`.
  const evt = e as { evt?: { touches?: Array<{ clientX: number; clientY: number }> } }
  const touches = evt?.evt?.touches
  if (!touches || touches.length < 2) return null
  const [a, b] = touches
  return {
    distance: Math.max(1, Math.hypot(a.clientX - b.clientX, a.clientY - b.clientY)),
    x: (a.clientX + b.clientX) / 2,
    y: (a.clientY + b.clientY) / 2,
  }
}

/**
 * Один палец повторяет мышиный жест (рамка, standing, сектор, перенос мест),
 * два — масштаб. Эмулированные браузером mouse-события после касания игнорируются.
 */
function onStageTouchStart(e: unknown): void {
  lastTouchAt = Date.now()
  const pair = touchPair(e)
  if (!pair) {
    onStageMouseDown(e as Konva.KonvaEventObject<MouseEvent>, 'touch')
    return
  }
  // Оба пальца — это масштаб, а не создание зоны/рамки выделения.
  pinch = { lastDistance: pair.distance }
  dragMode = null
  const evt = e as { evt?: { preventDefault?: () => void } }
  evt.evt?.preventDefault?.()
}

function onStageTouchMove(e: unknown): void {
  if (!pinch) {
    onStageMouseMove(e as Konva.KonvaEventObject<MouseEvent>)
    return
  }
  const pair = touchPair(e)
  if (!pair) return
  const evt = e as { evt?: { preventDefault?: () => void } }
  evt.evt?.preventDefault?.()
  const factor = pair.distance / pinch.lastDistance
  pinch.lastDistance = pair.distance
  zoomAt(factor, pair.x, pair.y)
}

function onStageTouchEnd(e: unknown): void {
  if (pinch) {
    if (touchPair(e) === null) pinch = null
    return
  }
  onStageMouseUp(e as Konva.KonvaEventObject<MouseEvent>)
}

function zoomBy(factor: number): void {
  if (!stage) return
  const next = Math.min(MAX_ZOOM, Math.max(MIN_ZOOM, stage.scaleX() * factor))
  stage.scale({ x: next, y: next })
  zoomLevel.value = next
  stage.batchDraw()
}

/** Масштабирование вокруг точки клика: указанная точка холста остаётся под курсором. */
function zoomAt(factor: number, clientX: number, clientY: number): void {
  if (!stage) return
  const bounds = stage.container().getBoundingClientRect()
  const pointer = { x: clientX - bounds.left, y: clientY - bounds.top }
  const oldScale = stage.scaleX() || 1
  const next = Math.min(MAX_ZOOM, Math.max(MIN_ZOOM, oldScale * factor))
  const pointInCanvas = {
    x: (pointer.x - stage.x()) / oldScale,
    y: (pointer.y - stage.y()) / oldScale,
  }
  stage.scale({ x: next, y: next })
  stage.position({
    x: pointer.x - pointInCanvas.x * next,
    y: pointer.y - pointInCanvas.y * next,
  })
  zoomLevel.value = next
  stage.batchDraw()
}

function fit(): void {
  if (!stage) return
  stage.scale({ x: 1, y: 1 })
  stage.position({ x: 0, y: 0 })
  zoomLevel.value = 1
  stage.batchDraw()
}

/**
 * Вписать схему в видимую область холста (масштаб + смещение stage).
 * Используется после загрузки/импорта: координаты схемы могут выходить за
 * пределы типового окна (холст БД-формата нормализуется к области 900×620,
 * реальный холст при этом шире/выше или наоборот).
 */
function fitToContent(): void {
  if (!stage) return
  const pts: Array<{ x: number; y: number }> = []
  for (const sector of sectors.value) {
    const bb = bbox(sector)
    pts.push({ x: sector.x + bb.x, y: sector.y + bb.y })
    pts.push({ x: sector.x + bb.x + bb.width, y: sector.y + bb.y + bb.height })
  }
  // Зал может состоять только из standing-зон и фона — без учёта статики
  // «Вписать содержимое» сбрасывало вид к 100 % вместо вписывания.
  for (const item of statics.value) {
    pts.push({ x: item.x, y: item.y })
    pts.push({ x: item.x + (item.width ?? 80), y: item.y + (item.height ?? 40) })
  }
  for (const bg of backgrounds.value) {
    pts.push({ x: bg.x, y: bg.y })
    pts.push({ x: bg.x + bg.width, y: bg.y + bg.height })
  }
  if (pts.length === 0) { fit(); return }
  let minX = Infinity, minY = Infinity, maxX = -Infinity, maxY = -Infinity
  for (const p of pts) {
    if (p.x < minX) minX = p.x
    if (p.y < minY) minY = p.y
    if (p.x > maxX) maxX = p.x
    if (p.y > maxY) maxY = p.y
  }
  const pad = 48
  const w = Math.max(1, maxX - minX)
  const h = Math.max(1, maxY - minY)
  const viewW = Math.max(viewportSize.value.width, 1)
  const viewH = Math.max(viewportSize.value.height, 1)
  const scale = Math.min(MAX_ZOOM, Math.max(MIN_ZOOM, Math.min((viewW - pad * 2) / w, (viewH - pad * 2) / h)))
  stage.scale({ x: scale, y: scale })
  stage.position({
    x: (viewW - w * scale) / 2 - minX * scale,
    y: (viewH - h * scale) / 2 - minY * scale,
  })
  zoomLevel.value = scale
  stage.batchDraw()
}

onMounted(() => {
  // Ширина контейнера: панели статические только при запасе места (см. overlayPanels).
  if (editorRoot.value) {
    applyContentWidth(editorRoot.value.clientWidth)
    layoutObserver = new ResizeObserver((entries) => {
      applyContentWidth(entries[0]?.contentRect.width ?? 0)
    })
    layoutObserver.observe(editorRoot.value)
  }

  // ВАЖНО: порядок инициализации критичен. `void loadFromServer()` асинхронно
  // перезапишет sectors/statics/backgrounds из черновика на сервере; демо-данные
  // должны быть созданы ДО загрузки, иначе они перетирают серверную схему
  // (и автосейв, сработавший на deep-watch, сохранит демо поверх реальных правок).
  if (!canvasHost.value) {
    // Холст ещё не примонтирован (SSR/безоконный стенд) — дождёмся nextTick.
    void nextTick(() => initCanvasAndLoad())
    return
  }
  initCanvasAndLoad()
})

function initCanvasAndLoad(): void {
  const host = canvasHost.value
  if (!host) return
  viewportSize.value = { width: host.clientWidth || 900, height: host.clientHeight || 520 }

  stage = new Konva.Stage({
    container: host,
    width: viewportSize.value.width,
    height: viewportSize.value.height,
    draggable: tool.value === 'pan' || spaceHeld.value,
  })
  bgLayer = new Konva.Layer()
  staticLayer = new Konva.Layer()
  sectorLayer = new Konva.Layer()
  guidesLayer = new Konva.Layer()
  selectionLayer = new Konva.Layer()
  stage.add(bgLayer, staticLayer, sectorLayer, guidesLayer, selectionLayer)

  // Фон-подложка холста: нужен «клик по пустому месту» для рамки выделения
  // (§48) и инструментов создания (§47). Без него stage.on('click') по
  // пустой области не генерируется Konva вообще (нет цели под курсором).
  const canvasBg = new Konva.Rect({
    name: 'canvas-bg',
    x: -100000,
    y: -100000,
    width: 200000,
    height: 200000,
    fill: 'rgba(0,0,0,0)',
    listening: true,
  })
  bgLayer.add(canvasBg)

  stage.on('wheel', (e) => {
    e.evt.preventDefault()
    zoomBy(e.evt.deltaY < 0 ? 1.12 : 0.9)
  })

  // Инструменты §47: клик по холсту создаёт объект выбранного инструмента.
  stage.on('click', (e) => {
    handleToolClick(e.evt.clientX, e.evt.clientY, e.evt.altKey, e.target)
  })
  stage.on('mousedown', onStageMouseDown)
  stage.on('mousemove', onStageMouseMove)
  stage.on('mouseup', onStageMouseUp)
  // Щипок: масштаб на планшете без колеса мыши.
  stage.on('touchstart', onStageTouchStart)
  stage.on('touchmove', onStageTouchMove)
  stage.on('touchend', onStageTouchEnd)
  stage.on('touchcancel', onStageTouchEnd)

  observer = new ResizeObserver((entries) => {
    const rect = entries[0]?.contentRect
    if (!rect || !stage) return
    viewportSize.value = { width: rect.width, height: rect.height }
    stage.size(viewportSize.value)
    draw()
  })
  observer.observe(host)

  // Пустой холст (A1): демо-секторы больше не генерируются — новый зал
  // стартует с чистой схемой; сектора создаёт пользователь (§47/§49).
  void loadFromServer().then(() => {
    draw()
    if (sectors.value.length > 0) {
      fitToContent()
    } else {
      fit()
    }
  })
}

onUnmounted(() => {
  if (saveTimer) clearTimeout(saveTimer)
  observer?.disconnect()
  layoutObserver?.disconnect()
  stage?.destroy()
})

watch([sectors, statics, backgrounds, selectedSeatIds, selectedSectorId, tool, spaceHeld], () => {
  if (stage) stage.draggable(tool.value === 'pan' || spaceHeld.value)
  // Во время Konva-drag полная перерисовка СМЕРТЕЛЬНА: draw() пересоздаёт
  // узлы слоёв (destroyChildren), и тянущийся узел отсоединяется от сцены —
  // Konva теряет stage у _dragNode, и жест замирает после первого движения
  // («места не перемещаются»). Модель к этому моменту уже обновлена в
  // dragmove; после mouseup финализация меняет модель, watcher придёт сюда
  // снова и перерисует уже законченный жест. Проверка на typeof — для
  // тестовых двойников Konva без isDragging.
  if (typeof Konva.isDragging === 'function' && Konva.isDragging()) return
  draw()
}, { deep: true })

/* ── Горячие клавиши (§52 + §48) ───────────────────────────────────── */

/** Ввод идёт в поле — клавиши принадлежат полю, а не холсту. */
function isTypingTarget(target: EventTarget | null): boolean {
  const el = target as HTMLElement | null
  if (!el) return false
  const tag = el.tagName
  // BUTTON тоже исключён: пробел/буквы должны принадлежать кнопке (активация,
  // доступность), а не переключать инструмент редактора.
  return tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || tag === 'BUTTON' || el.isContentEditable
}

/**
 * Сдвиг выделения стрелками. Одно нажатие — шаг сетки привязки (или 1 px, если
 * привязка выключена), Shift — сразу на десять шагов. Без этого подвинуть место
 * на пару пикселей можно было только мышью, с промахом и потерей ряда.
 */
function nudgeSelection(dx: number, dy: number): boolean {
  if (isLocked.value) return false
  const hasSeats = selectedSeatIds.value.size > 0
  const hasStatics = selectedStaticIds.value.size > 0
  if (!hasSeats && !hasStatics) return false
  const step = snapEnabled.value ? SNAP_STEP : 1
  snapshot()
  if (hasSeats) {
    // Пересадка рядов и проверка наложений — те же правила, что и у мышиного
    // drag. Раньше стрелки меняли только x/y, и место оставалось в старом ряду
    // (неверная цена и номер на билете), а при 16 нажатиях возникал 422.
    seatDragIds = new Set(selectedSeatIds.value)
    seatDragBefore.clear()
    for (const sector of sectors.value) {
      for (const seat of sector.seats) {
        if (!seatDragIds.has(seat.id)) continue
        seatDragBefore.set(seat.id, { sectorId: sector.id, row: seat.row, x: seat.x, y: seat.y })
        seat.x += dx * step
        seat.y += dy * step
      }
    }
    finalizeSeatMove()
    seatDragIds = new Set()
    seatDragBefore.clear()
  }
  if (hasStatics) {
    for (const item of statics.value) {
      if (selectedStaticIds.value.has(item.id) && !item.locked) {
        item.x += dx * step
        item.y += dy * step
      }
    }
  }
  return true
}

function onKeyDown(e: KeyboardEvent): void {
  if (editorBusy.value) return
  if (e.code === 'Space' && !isTypingTarget(e.target)) {
    // Панорама по Space не должна прокручивать страницу или переключать инструмент.
    e.preventDefault()
    spaceHeld.value = true
    return
  }
  if (isTypingTarget(e.target)) return

  // Модификаторы + буква — раскладка не должна влиять на срабатывание.
  const key = e.key.toLowerCase()
  if ((e.ctrlKey || e.metaKey) && key === 'z') {
    e.preventDefault()
    e.shiftKey ? redo() : undo()
    return
  }
  if ((e.ctrlKey || e.metaKey) && key === 'a') {
    e.preventDefault()
    selectAllSeats()
    return
  }
  // Ctrl+D — дублировать (как в графических редакторах), а не заложить в закладки.
  if ((e.ctrlKey || e.metaKey) && key === 'd') {
    if (selectedSeatIds.value.size === 0) return
    e.preventDefault()
    duplicateSelection()
    return
  }
  if (e.ctrlKey || e.metaKey || e.altKey) return

  if (e.key === 'Delete' || e.key === 'Backspace') {
    e.preventDefault()
    deleteSelection()
    return
  }
  if (e.key === 'Escape') {
    selectedSeatIds.value = new Set()
    selectedStaticIds.value = new Set()
    selectedBgIds.value = new Set()
    selectedSectorId.value = null
    return
  }

  // Стрелки — точный сдвиг выделенного.
  const arrowStep: Record<string, [number, number]> = {
    ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1],
  }
  const arrow = arrowStep[e.key]
  if (arrow) {
    const mult = e.shiftKey ? 10 : 1
    if (nudgeSelection(arrow[0] * mult, arrow[1] * mult)) e.preventDefault()
    return
  }

  // Одиночная буква — выбор инструмента (см. TOOLS[].key). Наборы совпадают
  // с привычными из графических редакторов: V — выделение, H — панорама.
  const picked = TOOLS.find((t) => t.key && t.key.toLowerCase() === key)
  if (picked && !(isLocked.value && picked.value !== 'select' && picked.value !== 'pan' && picked.value !== 'zoom')) {
    e.preventDefault()
    selectTool(picked.value)
  }
}
function onKeyUp(e: KeyboardEvent): void {
  if (e.code === 'Space') spaceHeld.value = false
}

function onWindowBlur(): void {
  spaceHeld.value = false
}

onMounted(() => {
  window.addEventListener('keydown', onKeyDown)
  window.addEventListener('keyup', onKeyUp)
  // Если фокус ушёл из окна, пока Space был зажат, панорама не должна «залипнуть».
  window.addEventListener('blur', onWindowBlur)
})
onUnmounted(() => {
  window.removeEventListener('keydown', onKeyDown)
  window.removeEventListener('keyup', onKeyUp)
  window.removeEventListener('blur', onWindowBlur)
})

/* ── Инспектор ─────────────────────────────────────────────────────── */

const selectedSector = computed(() => sectors.value.find((s) => s.id === selectedSectorId.value) ?? null)
const singleSelectedSeat = computed(() => {
  if (selectedSeatIds.value.size !== 1) return null
  const [id] = selectedSeatIds.value
  return sectors.value.flatMap((s) => s.seats).find((s) => s.id === id) ?? null
})
/** Единственный выделенный статический объект — панель свойств статики. */
const selectedStatic = computed<EStatic | null>(() => {
  if (selectedStaticIds.value.size !== 1) return null
  const [id] = selectedStaticIds.value
  return statics.value.find((s) => s.id === id) ?? null
})
/** Единственный выделенный фон (панель «Фон» в инспекторе, §51). */
const selectedBackground = computed<EBackground | null>(() => {
  if (selectedBgIds.value.size !== 1) return null
  const [id] = selectedBgIds.value
  return backgrounds.value.find((b) => b.id === id) ?? null
})
const totalSeats = computed(() => sectors.value.reduce((sum, s) => sum + s.seats.length, 0))

/** Целевой сектор для переназначения выделенных мест (§54). */
const reassignTarget = ref<string>('')
/** Сектора, в которые можно перенести (кроме текущего). */
const reassignOptions = computed(() =>
  sectors.value
    .filter((s) => s.id !== selectedSectorId.value)
    .map((s) => ({ value: s.id, label: s.name })),
)
/**
 * Цена (в КОПЕЙКАХ) первого выделенного места — для группового поля «Цена всех
 * выбранных».
 *
 * Единица в имени — не педантизм. Здесь стояло `groupSeatPriceRub` со значением
 * `effectiveSeatPrice(…) / 100` (то есть уже в рублях), а шаблон делил его на
 * 100 ещё раз: место за 1500 ₽ показывалось как 15 ₽. Пока переменная хранит
 * копейки, «поделить ещё раз» видно как ошибку, а не как правку формата.
 */
const groupSeatPriceMinor = computed(() => {
  for (const sector of sectors.value) {
    for (const seat of sector.seats) {
      if (selectedSeatIds.value.has(seat.id)) {
        return effectiveSeatPrice(seat, sector)
      }
    }
  }
  return 0
})

/**
 * У места без СВОЕЙ цены поле должно быть пустым: `null` означает «наследовать
 * ряд/сектор», а не ноль с красной ошибкой.
 */
const singleSeatPriceField = computed(() => {
  const own = singleSelectedSeat.value?.priceMinor
  return own == null ? '' : priceRubField(own)
})
const singleSeatPriceError = computed(() => {
  const own = singleSelectedSeat.value?.priceMinor
  return own == null ? undefined : rowPriceError(minorToRub(own))
})

/* ── Валидация числовых полей (§50: цены в копейках) ──────────────────
 * Нечисло / NaN / отрицательное значение / ноль для цены — ошибка: поле
 * подсвечивается, значение НЕ попадает в модель и, соответственно, в
 * payload автосохранения. Границы — как на сервере (HallService::
 * validateSchemaPayload): цена ≥ 1 копейки, ряд/место ≥ 1.
 *
 * Сами правила (rowPriceError, requiredNonNegativeError, rubToMinor,
 * clampIntOrNull, clampFloatOrNull, normalizeRotation) вынесены в
 * ./hallEditorFields — чистый модуль без Vue и состояния, покрытый vitest.
 * Здесь остаются только сеттеры: снимок истории + запись в модель.
 */

const sectorNameDraft = ref<string | null>(null)
watch(selectedSectorId, () => { sectorNameDraft.value = null })
const displayedSectorName = computed(() => sectorNameDraft.value ?? selectedSector.value?.name ?? '')
const sectorNameError = computed(() =>
  displayedSectorName.value.trim() === '' ? 'Название сектора не может быть пустым' : undefined,
)

function setSectorName(value: string): void {
  sectorNameDraft.value = value
  const sector = selectedSector.value
  if (!sector || isLocked.value) return
  const trimmed = value.trim()
  // Пустое имя сервер отвергает (422), поэтому в модель его не пишем.
  if (!trimmed) return
  if (sector.name === trimmed) {
    sectorNameDraft.value = null
    return
  }
  snapshot()
  sector.name = trimmed
  sectorNameDraft.value = null
}

function setSectorPriceRub(v: unknown): void {
  const sector = selectedSector.value
  if (!sector || isLocked.value) return
  const next = rubToMinor(v)
  if (next === null || sector.priceMinor === next) return
  snapshot()
  sector.priceMinor = next
}

/** Живая ошибка для поля «Цена сектора» в инспекторе (§50). */
const sectorPriceError = computed<string | undefined>(() => {
  const s = selectedSector.value
  if (!s) return undefined
  return rowPriceError(minorToRub(s.priceMinor))
})

/** Число мест за банкетным столом (инспектор): 1..60, центр стола сохраняется. */
function setTableSeatCount(sector: ESector, raw: unknown): void {
  if (isLocked.value || sector.shape !== 'table') return
  const n = clampIntOrNull(Math.floor(Number(raw) || 1), 1, 60) ?? 1
  if (n === sector.seats.length) return // пустой шаг undo без видимых изменений
  snapshot()
  rebuildTableSeats(sector, n, nextId, undefined, sector.seats)
  const alive = new Set(sector.seats.map((s) => s.id))
  selectedSeatIds.value = new Set([...selectedSeatIds.value].filter((id) => alive.has(id)))
  selectedSectorId.value = sector.id
}

/**
 * Выровнять места выбранного стола ровным кольцом (инспектор).
 *
 * Схемы, снятые с витрины Яндекса, несут «сырые» координаты: у части столов
 * «Вавилона» радиус плывёт почти вдвое, а угловой шаг — от 16° до 151°.
 * Выравнивание возвращает кольцу идеальную форму `buildTableSeats`, не меняя
 * число мест, их нумерацию (обход по часовой) и положение стола на холсте.
 */
function alignTableSeats(sector: ESector): void {
  if (isLocked.value || sector.shape !== 'table' || sector.seats.length < 2) return
  const seatsTotal = sector.seats.length
  snapshot()
  alignTableSeatsEvenly(sector)
  selectedSectorId.value = sector.id
  ui.notify('mint', 'Места выровнены по кольцу', `${sector.name} · ${seatsLabel(seatsTotal)}`)
}

/** Сколько банкетных столов в схеме — для доступности кнопки «Выровнять все столы». */
const tableSectorsCount = computed(() => sectors.value.filter((s) => s.shape === 'table').length)

/**
 * Выровнять места ВСЕХ банкетных столов схемы (шапка редактора).
 *
 * Одно действие вместо обхода 62 столов «Вавилона» вручную. Столы с
 * меньшим количеством мест, чем 2, пропускаются (выравнивать нечего).
 */
function alignAllTables(): void {
  if (isLocked.value) return
  const tables = sectors.value.filter((s) => s.shape === 'table' && s.seats.length >= 2)
  if (tables.length === 0) return
  snapshot()
  let aligned = 0
  for (const t of tables) {
    const before = JSON.stringify(t.seats)
    alignTableSeatsEvenly(t)
    if (JSON.stringify(t.seats) !== before) aligned += 1
  }
  selectedSectorId.value = null
  ui.notify('mint', 'Столы выровнены', `Переставлено ${aligned} из ${tables.length} столов`)
}

/**
 * Введённая цена ряда (₽) с точки зрения валидации; undefined — ошибки нет.
 * Пустой ввод легален: он снимает переопределение (ряд берёт цену сектора).
 */
function rowPriceInputError(row: number): string | undefined {
  const s = selectedSector.value
  if (!s) return undefined
  const v = s.rowPrices[row]
  if (v === undefined) return undefined
  return rowPriceError(minorToRub(v))
}

/** Ошибка с учётом «сырого» некорректного ввода: модель при нём не менялась. */
function displayedRowPriceError(row: number): string | undefined {
  return rowPriceInvalidRow.value === row
    ? 'Цена должна быть числом больше нуля'
    : rowPriceInputError(row)
}

watch(selectedSectorId, () => { rowPriceInvalidRow.value = null })

/**
 * Цена ряда из <input type=number> (§50): '' снимает переопределение;
 * нечисло/ноль/отрицательное — отклоняется (в модель и payload не попадает).
 */
function onRowPriceInput(row: number, raw: string): void {
  const sector = selectedSector.value
  if (!sector) return
  rowPriceInvalidRow.value = null
  if (raw.trim() === '') { setRowPrice(row, null); return }
  if (rubToMinor(raw) === null) {
    rowPriceInvalidRow.value = row
    ui.notify('rose', 'Некорректная цена ряда', 'Цена должна быть числом больше нуля')
    return
  }
  // Сырое значение, а не Number(raw): запятая («1250,50») корректно
  // разбирается в rubToMinor, но превращалась в NaN при Number().
  setRowPrice(row, raw)
}

/** Индивидуальная цена ряда в рублях; пустая строка снимает переопределение (§50). */
function setRowPrice(row: number, rub: unknown): void {
  const sector = selectedSector.value
  if (!sector || isLocked.value) return
  if (rub === '' || rub === null || rub === undefined) {
    if (sector.rowPrices[row] === undefined) return
    snapshot()
    delete sector.rowPrices[row]
    return
  }
  const next = rubToMinor(rub)
  if (next === null) return
  if (sector.rowPrices[row] === next) return
  snapshot()
  sector.rowPrices[row] = next
}

/**
 * Цена сектора генератора (форма «Новый сектор»): ввод в РУБЛЯХ, модель — в копейках.
 *
 * Раньше поле было подписано «коп.» и писало сырое число в `form.priceMinor`,
 * хотя все остальные ценовые поля редактора (инспектор сектора, ряд, место,
 * стоячая зона) работают в рублях. Оператор вводил «1500», ожидая 1500 ₽,
 * а получал 1500 копеек = 15 ₽ — и это молча уезжало в опубликованную схему.
 */
function setFormPriceRub(v: unknown): void {
  const n = rubToMinor(v)
  if (n === null) return
  form.value.priceMinor = n
}

/** Целочисленное поле формы-генератора с нижней границей (ряды, места, VIP). */
function clampIntField<K extends 'rows' | 'seatsPerRow' | 'vipRows' | 'arcSpread' | 'seatStep' | 'rowStep'>(key: K, v: unknown, min: number, max: number): void {
  const n = clampIntOrNull(v, min, max)
  if (n !== null) form.value[key] = n
}

/** Размер/поворот/вместимость статики: валидируем до записи в модель. */
function setStaticNum(s: EStatic, key: 'x' | 'y' | 'width' | 'height' | 'rotation' | 'capacity', v: unknown, min: number, max: number): void {
  if (isLocked.value) return
  const next = clampIntOrNull(v, min, max)
  if (next === null || s[key] === next) return
  snapshot()
  ;(s[key] as number) = next
}

function setStaticText(s: EStatic, value: string): void {
  if (isLocked.value || s.text === value) return
  snapshot()
  s.text = value
}

function setStandingPriceRub(s: EStatic, raw: unknown): void {
  if (isLocked.value || s.kind !== 'standing') return
  const next = rubToMinor(raw)
  if (next === null || s.priceMinor === next) return
  snapshot()
  s.priceMinor = next
}

function setStaticOpacity(s: EStatic, value: unknown): void {
  if (isLocked.value) return
  const next = clampFloatOrNull(value, 0, 1)
  if (next === null || (s.opacity ?? 1) === next) return
  snapshot()
  s.opacity = next
}

/** Свойства фона (масштаб/поворот/прозрачность/позиция), §51. */
function setBackgroundNum(bg: EBackground, key: 'x' | 'y' | 'width' | 'height' | 'rotation' | 'opacity', v: unknown): void {
  if (isLocked.value || bg.locked) return
  const n = Number(v)
  if (!Number.isFinite(n)) return
  let next: number
  if (key === 'opacity') {
    next = clampFloatOrNull(n, 0, 1) ?? n
  } else if (key === 'width' || key === 'height') {
    next = clampIntOrNull(n, 1, 20000) ?? n
  } else if (key === 'rotation') {
    next = normalizeRotation(n)
  } else {
    next = roundOrNull(n) ?? n
  }
  if (bg[key] === next) return
  snapshot()
  bg[key] = next
}

function toggleBackgroundLocked(): void {
  const bg = selectedBackground.value
  if (!bg) return
  snapshot()
  bg.locked = !bg.locked
}

/** Блокировка выбранной статики (защита от случайного перетаскивания). */
function toggleStaticLocked(): void {
  const s = selectedStatic.value
  if (!s) return
  snapshot()
  s.locked = !s.locked
}

/** Удалить выбранный статический объект из панели свойств. */
function removeSelectedStatic(): void {
  if (isLocked.value) return
  if (selectedStaticIds.value.size === 0) return
  deleteSelection()
}

function removeBackground(): void {
  if (isLocked.value) return
  const bg = selectedBackground.value
  if (!bg) return
  snapshot()
  backgrounds.value = backgrounds.value.filter((b) => b.id !== bg.id)
  selectedBgIds.value = new Set()
  ui.notify('brand', 'Фон удалён', 'Схема сохранится без подложки')
}

const KIND_OPTIONS = [
  { value: 'standard', label: 'Обычное' },
  { value: 'vip', label: 'VIP' },
  { value: 'accessible', label: 'Для маломобильных' },
]

function setSeatKind(value: string): void {
  const seat = singleSelectedSeat.value
  if (!seat) return
  snapshot()
  seat.kind = value as SeatKind
}

/** Тип выделенных мест, если он у всех один; иначе '' (селект показывает «не менять»). */
const groupSeatKind = computed(() => {
  const seats = selectedSeatObjects()
  if (seats.length === 0) return ''
  const first = seats[0].kind
  return seats.every((s) => s.kind === first) ? first : ''
})

/** Назначить тип всем выделенным местам (обычное / VIP / для маломобильных). */
function setSeatKindForSelection(kind: SeatKind): void {
  if (isLocked.value || selectedSeatIds.value.size === 0) return
  snapshot()
  let changed = 0
  for (const sector of sectors.value) {
    for (const seat of sector.seats) {
      if (selectedSeatIds.value.has(seat.id) && seat.kind !== kind) {
        seat.kind = kind
        changed += 1
      }
    }
  }
  if (changed === 0) {
    editorHistory.undo()
    return
  }
  const label = KIND_OPTIONS.find((o) => o.value === kind)?.label ?? kind
  ui.notify('mint', 'Тип места изменён', `${label} · ${seatsLabel(changed)}`)
}

/**
 * Индивидуальная цена выделенных мест (минорные единицы). `null` снимает
 * переопределение — место снова берёт цену ряда/сектора. Работает и для
 * группового выделения (на все выбранные места сразу).
 *
 * Как у `setSeatKindForSelection`: снапшот истории только при фактических
 * изменениях (пустой прогон не захламляет undo), и группа получает
 * уведомление с числом изменённых мест.
 */
function setSeatPriceRub(value: unknown): void {
  if (selectedSeatIds.value.size === 0) return
  snapshot()
  let changed = 0
  for (const sector of sectors.value) {
    for (const seat of sector.seats) {
      const next = rubToMinor(value)
      if (selectedSeatIds.value.has(seat.id) && seat.priceMinor !== next) {
        seat.priceMinor = next
        changed += 1
      }
    }
  }
  if (changed === 0) {
    editorHistory.undo()
    return
  }
  if (selectedSeatIds.value.size > 1) {
    ui.notify('mint', 'Цена обновлена', seatsLabel(changed))
  }
}

/**
 * Переназначить выделенные места в другой сектор (§54: «переназначать места»).
 * Координаты мест переводятся так, чтобы они сохранили положение на холсте,
 * а не «прыгнули» к нулю целевого сектора. id пересоздаётся, чтобы не было
 * коллизий с uuid сектора-источника.
 */
function reassignSelectedSeats(targetSectorId: string): void {
  if (selectedSeatIds.value.size === 0) return
  const target = sectors.value.find((s) => s.id === targetSectorId)
  if (!target) return
  snapshot()
  const moving: ESeat[] = []
  const sourceRows = new Map<string, Set<number>>()

  for (const sector of sectors.value) {
    if (sector.id === targetSectorId) continue
    const kept: ESeat[] = []
    for (const seat of sector.seats) {
      if (!selectedSeatIds.value.has(seat.id)) {
        kept.push(seat)
        continue
      }
      const rows = sourceRows.get(sector.id) ?? new Set<number>()
      rows.add(seat.row)
      sourceRows.set(sector.id, rows)

      const dx = sector.x - target.x
      const dy = sector.y - target.y
      const copy: ESeat = { ...seat, id: nextId('seat'), x: seat.x + dx, y: seat.y + dy }

      // Стол — одно кольцо (ряд 1). У дуги места обязаны лежать на окружности,
      // иначе перенос ломает геометрию и даёт наложения.
      if (target.shape === 'table') {
        copy.row = 1
        // У стола номера идут по часовой стрелке, а не слева направо —
        // renumberRows() здесь переставил бы их неправильно.
        copy.number = target.seats.filter((s) => s.row === 1).length + 1
      } else if (target.shape === 'arc') {
        const perRow = Math.max(1, ...rowNumbers(target).map((r) => seatsInRow(target, r).length))
        const rowNo = target.seats.some((s) => s.row === copy.row) ? copy.row : 1
        const inRow = target.seats.filter((s) => s.row === rowNo).length
        const p = arcSeatXY(target, rowNo - 1, inRow, perRow)
        copy.row = rowNo
        copy.x = p.x
        copy.y = p.y
      }
      moving.push(copy)
    }
    sector.seats = kept
    const rows = sourceRows.get(sector.id)
    if (rows) renumberRows(sector, rows)
  }

  target.seats = [...target.seats, ...moving]
  if (target.shape !== 'table') {
    renumberRows(target, new Set(moving.map((s) => s.row)))
  }
  selectedSectorId.value = targetSectorId
  selectedSeatIds.value = new Set(moving.map((s) => s.id))
  reassignTarget.value = ''
  ui.notify('brand', 'Места переназначены', `${moving.length} → «${target.name}»`)
}
</script>

<template>
  <!--
    Раскладка редактора подчинена одному требованию: канвас занимает всё, что
    осталось от экрана, а панели при желании убираются совсем.

    Высота считается от вьюпорта (`h-dvh` минус 4rem шапки оболочки): раньше
    холст был зафиксирован на 680 px и на большом мониторе обрезал и без того
    тесное поле работы с рядами. Отрицательные отступы компенсируют паддинги
    <main> оболочки (`px-4 py-5` → `sm:px-6 sm:py-6`), чтобы редактор занял
    область целиком, без полосы вокруг холста. Шапка редактора сжата в одну
    строку — версия, автосохранение и действия переехали в неё.
  -->
  <div ref="editorRoot" class="-mx-4 -my-5 flex h-[calc(100dvh-4rem)] flex-col sm:-mx-6 sm:-my-6">
    <!-- Шапка редактора: одна строка, чтобы не отъедать высоту у холста -->
    <header class="flex flex-none flex-wrap items-center gap-x-3 gap-y-2 border-b border-line px-3 py-2">
      <div class="flex min-w-0 items-center gap-2">
        <h1 class="truncate text-sm font-semibold tracking-tight text-content">Схема зала</h1>
        <NBadge :tone="published !== null ? 'mint' : 'sun'" dot>
          {{ published !== null ? `Опубликовано v${published}` : `Черновик v${draftVersion}` }}
        </NBadge>
        <span class="hidden text-2xs text-subtle sm:inline">{{ totalSeats }} {{ plural(totalSeats, 'место', 'места', 'мест') }}</span>
      </div>

      <!-- Индикатор автосохранения: точка + текст, без отдельного блока -->
      <span
        role="status"
        aria-live="polite"
        :class="cn(
          'flex items-center gap-1 text-2xs',
          autosave === 'saving' && 'text-sun-400',
          autosave === 'saved' && 'text-mint-400',
          autosave === 'error' && 'text-rose-400',
          autosave === 'offline' && 'text-subtle',
        )"
        :title="autosave === 'error' && autosaveErrors.length ? autosaveErrors.join('\n') : undefined"
      >
        <span aria-hidden="true">
          <template v-if="autosave === 'saving'">⟳</template>
          <template v-else-if="autosave === 'saved'">●</template>
          <template v-else-if="autosave === 'error'">!</template>
          <template v-else>○</template>
        </span>
        {{
          autosave === 'saving' ? 'Сохраняется…'
          : autosave === 'saved' ? 'Сохранено'
          : autosave === 'error' ? (
            autosaveErrorKind === 'validation' ? 'Схема отклонена'
            : autosaveErrorKind === 'conflict' ? 'Конфликт версий'
            : 'Не сохранено'
          )
          : 'Нет связи'
        }}
        <span v-if="autosave === 'saved' && lastSavedLabel" class="text-subtle">· {{ lastSavedLabel }}</span>
      </span>

      <button
        v-if="draftConflict"
        type="button"
        class="rounded-lg border border-rose-500/40 px-2.5 py-1 text-2xs text-rose-400 hover:bg-rose-500/10"
        title="Схема изменена другим редактором: повторные сохранения будут отвергнуты"
        @click="reloadAfterConflict"
      >
        Схема изменена другим редактором — перезагрузить
      </button>

      <div class="flex-1" />

      <div class="flex flex-wrap items-center gap-1.5">
        <NButton variant="ghost" size="sm" @click="exportSchema">Экспорт</NButton>
        <NButton variant="ghost" size="sm" :disabled="editorBusy" @click="importJsonClick">Импорт</NButton>
        <NButton v-if="hasUnsavedChanges && !draftConflict" variant="secondary" size="sm" :disabled="editorBusy" @click="retrySave">Сохранить</NButton>
        <NButton
          v-if="tableSectorsCount > 0"
          variant="ghost"
          size="sm"
          :disabled="isLocked"
          title="Идеальные кольца мест для каждого банкетного стола — поправить «сырые» координаты импорта"
          @click="alignAllTables"
        >
          Выровнять все столы
        </NButton>
        <NButton v-if="published !== null" variant="secondary" size="sm" :disabled="editorBusy" @click="newVersion">Новая версия</NButton>
        <NButton v-else variant="primary" size="sm" :disabled="editorBusy || draftConflict" @click="publish">{{ isPublishing ? 'Публикуется…' : 'Опубликовать' }}</NButton>
      </div>
    </header>

    <!-- Детали отклонения черновика (422, конверт §66) — отдельной строкой под шапкой -->
    <p v-if="importWarning" role="status" class="border-b border-sun-400/30 bg-sun-400/10 px-3 py-2 text-xs text-content">{{ importWarning }}</p>
    <div v-if="importReport" role="status" class="border-b border-sun-400/20 bg-sun-400/5 px-3 py-2 text-xs text-content">
      <span>Импорт: секторов {{ importReport.result_sectors }}, рядов {{ importReport.rows }},
        известных мест {{ importReport.known_seats }}, восстановлено {{ importReport.reconstructed_seats }},
        неизвестных цен {{ importReport.unknown_prices }}, неподтверждённых зон {{ importReport.unknown_capacity }}.</span>
      <ul v-if="Array.isArray(importReport.warnings)" class="mt-1 list-disc pl-4">
        <li v-for="(warning, i) in importReport.warnings" :key="i">{{ warning }}</li>
      </ul>
      <p v-if="importDiff" class="mt-1">
        Сравнение с черновиком: добавлено {{ importDiff.added_count }}, удалено {{ importDiff.removed_count }},
        перемещено {{ importDiff.moved_count }}, изменено {{ importDiff.changed_count }}.
      </p>
    </div>
    <ul
      v-if="autosave === 'error' && autosaveErrors.length > 0"
      class="flex-none border-b border-rose-500/30 bg-rose-500/10 px-3 py-1.5 text-2xs text-rose-300"
    >
      <li v-for="(line, i) in autosaveErrors" :key="i">{{ line }}</li>
    </ul>

    <!-- Рабочая область: инструменты · холст · свойства, каждый блок сворачивается.
         `relative` — потому что на узком экране панели выезжают ПОВЕРХ холста,
         а не сжимают его: место для работы с рядами важнее одновременного показа. -->
    <div v-if="hallLoadState === 'error'" role="alert" class="flex items-center gap-3 border-b border-line px-3 py-2 text-sm">
      Не удалось загрузить схему.
      <NButton variant="secondary" size="sm" @click="loadFromServer">Повторить загрузку</NButton>
    </div>
    <div v-if="isPublishing || isLeaving || hallLoadState === 'loading'" role="status" class="border-b border-line px-3 py-2 text-sm">
      {{ isPublishing ? 'Сохраняем и публикуем схему…' : isLeaving ? 'Сохраняем изменения перед выходом…' : 'Загружаем схему…' }}
    </div>
    <div class="relative flex min-h-0 flex-1" :inert="editorBusy || undefined" :aria-busy="editorBusy">
      <aside
        v-if="showTools"
        :class="cn(
          'flex min-h-0 flex-none flex-col border-r border-line bg-surface',
          overlayPanels ? 'absolute inset-y-0 left-0 z-20 shadow-xl' : 'relative z-auto shadow-none',
          toolsWide ? 'w-[232px]' : 'w-[60px]',
        )"
      >
        <div class="flex flex-none items-center justify-between gap-1 border-b border-line px-2 py-1.5">
          <h2 v-if="toolsWide" class="px-1 text-2xs font-semibold uppercase tracking-wide text-subtle">Инструменты</h2>
          <div class="flex flex-1 justify-end gap-0.5">
            <button
              type="button"
              class="grid h-6 w-6 place-items-center rounded text-xs text-muted transition-colors hover:bg-surface-3 hover:text-content"
              :title="toolsWide ? 'Компактный вид' : 'Развёрнутый вид'"
              @click="toolsWide = !toolsWide"
            >{{ toolsWide ? '⇤' : '⇥' }}</button>
            <button
              type="button"
              class="grid h-6 w-6 place-items-center rounded text-xs text-muted transition-colors hover:bg-surface-3 hover:text-content"
              title="Скрыть инструменты (освободить место)"
              @click="showTools = false"
            >✕</button>
          </div>
        </div>

        <div class="min-h-0 flex-1 overflow-y-auto">
          <!-- Сначала действие, затем тип объектов, которые оно создаёт. -->
          <div class="space-y-1.5 p-2" role="group" aria-label="Инструменты схемы">
            <section v-for="group in TOOL_GROUPS" :key="group.label" class="space-y-0.5">
              <h3 v-if="toolsWide" class="px-1 pb-0.5 text-2xs font-medium text-subtle">{{ group.label }}</h3>
              <button
                v-for="item in group.tools"
                :key="item.value"
                type="button"
                :title="`${item.label}: ${item.hint}${item.key ? ` · Клавиша ${item.key}` : ''}`"
                :aria-label="`${item.label}${item.key ? `, клавиша ${item.key}` : ''}`"
                :aria-pressed="tool === item.value"
                :disabled="isLocked && item.value !== 'select' && item.value !== 'pan' && item.value !== 'zoom'"
                :class="cn(
                  'flex w-full items-center rounded-md text-2xs transition-colors',
                  toolsWide ? 'gap-2 px-2 py-1.5 text-left' : 'justify-center px-1 py-2',
                  tool === item.value ? 'bg-brand-500/15 text-brand-300 ring-1 ring-brand-500/30' : 'text-muted hover:bg-surface-3 hover:text-content',
                  isLocked && item.value !== 'select' && item.value !== 'pan' && item.value !== 'zoom' && 'cursor-not-allowed opacity-40',
                )"
                @click="selectTool(item.value)"
              >
                <span aria-hidden="true" class="grid size-5 flex-none place-items-center text-base leading-none">{{ item.icon }}</span>
                <span v-if="toolsWide" class="min-w-0 flex-1 truncate">{{ item.label }}</span>
                <kbd v-if="toolsWide && item.key" class="rounded border border-line px-1 font-mono text-[10px] text-subtle">{{ item.key }}</kbd>
              </button>
            </section>
          </div>

          <!-- История §52 -->
          <div class="border-t border-line px-2 py-2">
            <div :class="cn('flex gap-1', toolsWide ? '' : 'flex-col')">
              <NButton variant="secondary" size="sm" block :disabled="isLocked || !canUndo" @click="undo">↶<span v-if="toolsWide"> Отменить</span></NButton>
              <NButton variant="secondary" size="sm" block :disabled="isLocked || !canRedo" @click="redo">↷<span v-if="toolsWide"> Повторить</span></NButton>
            </div>
            <p v-if="toolsWide" class="px-1 pt-1.5 text-2xs text-subtle">
              <kbd class="rounded border border-line px-1 font-mono">Ctrl Z</kbd> · <kbd class="rounded border border-line px-1 font-mono">Ctrl ⇧ Z</kbd>
            </p>
          </div>

          <!-- Секторы -->
          <div class="border-t border-line">
            <h2 v-if="toolsWide" class="px-3 pt-2 text-2xs font-semibold uppercase tracking-wide text-subtle">Секторы</h2>
            <ul class="divide-y divide-line">
              <li v-if="sectors.length === 0" class="px-3 py-3 text-center text-2xs leading-relaxed text-subtle">
                Задайте число рядов и мест в панели «Свойства», затем нажмите «Создать сектор».
              </li>
              <li v-for="sector in sectors" :key="sector.id">
                <button
                  type="button"
                  :title="sector.name"
                  :class="cn(
                    'flex w-full items-center justify-between gap-2 py-2 text-left text-sm transition-colors',
                    toolsWide ? 'px-3' : 'justify-center px-1',
                    selectedSectorId === sector.id ? 'bg-brand-500/10 text-brand-300' : 'text-muted hover:bg-surface-2',
                  )"
                  @click="selectedSectorId = sector.id; selectedSeatIds = new Set()"
                >
                  <span :class="cn('truncate', !toolsWide && 'text-2xs')">{{ toolsWide ? sector.name : (sector.name.slice(0, 2) || '--') }}</span>
                  <span v-if="toolsWide" class="flex-none text-2xs tabular-nums text-subtle">{{ sector.seats.length }}</span>
                </button>
              </li>
            </ul>
          </div>
        </div>
      </aside>

      <!-- Колонка холста -->
      <section class="flex min-h-0 min-w-0 flex-1 flex-col">
        <div class="flex-none space-y-2 border-b border-line bg-surface px-3 py-2.5">
          <div class="flex flex-wrap items-center gap-2" role="group" aria-label="Основные действия со схемой">
            <NButton :variant="tool === 'select' ? 'primary' : 'secondary'" size="sm" :aria-pressed="tool === 'select'" @click="selectTool('select')">↖ Выбрать / переместить</NButton>
            <NButton :variant="tool === 'seat' ? 'primary' : 'secondary'" size="sm" :disabled="isLocked" :aria-pressed="tool === 'seat'" @click="selectTool('seat')">+ Добавить место</NButton>
            <NButton variant="secondary" size="sm" :disabled="isLocked || !selectedSector" :title="selectedSector ? `Добавить ряд в ${selectedSector.name}` : 'Сначала выберите сектор по названию в списке или щёлкните по его месту'" @click="addRowToSelected">+ Добавить ряд</NButton>
            <NButton variant="secondary" size="sm" :disabled="isLocked" @click="openSectorGenerator">Новый сектор</NButton>
          </div>
          <p class="text-xs leading-relaxed text-muted" aria-live="polite">{{ canvasInstruction }}</p>
          <p v-if="selectedSector" class="text-2xs text-subtle">Выбран сектор: <span class="font-medium text-content">{{ selectedSector.name }}</span> · {{ seatsLabel(selectedSeatIds.size) }} выделено</p>
        </div>
        <!-- Тулбар холста: текущий инструмент, масштаб, режимы привязки -->
        <div class="flex flex-none flex-wrap items-center gap-2 border-b border-line px-2 py-1.5">
          <button
            v-if="!showTools"
            type="button"
            class="grid h-7 place-items-center rounded border border-line px-2 text-2xs text-muted transition-colors hover:text-content"
            title="Показать инструменты"
            @click="showTools = true"
          >Инструменты</button>

          <div class="hidden min-w-0 flex-1 flex-wrap items-center gap-x-2 gap-y-0.5 text-2xs text-subtle sm:flex" role="status" aria-live="polite">
            <span data-testid="active-canvas-tool" class="rounded bg-surface-3 px-1.5 py-0.5 font-medium text-content">{{ currentTool?.label }}</span>
            <span class="min-w-0 text-muted">{{ currentTool?.hint }}</span>
          </div>

          <div class="hidden flex-1 sm:block" />

          <!-- Режимы, влияющие на работу с рядами/местами -->
          <div class="flex items-center gap-1">
            <button
              type="button"
              :class="cn(
                'grid h-7 place-items-center rounded border px-2 text-2xs transition-colors',
                snapEnabled ? 'border-brand-500/40 bg-brand-500/10 text-brand-300' : 'border-line text-muted hover:text-content',
              )"
              title="Привязка к сетке при перетаскивании"
              @click="snapEnabled = !snapEnabled"
            >Сетка</button>
            <button
              type="button"
              class="grid h-7 place-items-center rounded border border-line px-2 text-2xs text-muted transition-colors hover:text-content"
              title="Выделить все места (Ctrl A)"
              @click="selectAllSeats"
            >Все</button>
          </div>

          <div class="flex gap-1">
            <button type="button" class="grid h-7 w-7 place-items-center rounded border border-line text-xs text-muted hover:text-content" aria-label="Приблизить" @click="zoomBy(1.15)">+</button>
            <button type="button" class="grid h-7 w-7 place-items-center rounded border border-line text-xs text-muted hover:text-content" aria-label="Отдалить" @click="zoomBy(0.87)">−</button>
            <button type="button" class="grid h-7 w-7 place-items-center rounded border border-line text-2xs text-muted hover:text-content" aria-label="Вписать содержимое" title="Вписать схему в окно" @click="fitToContent">⤢</button>
            <span class="grid h-7 min-w-[3rem] place-items-center rounded border border-line px-1 text-2xs tabular-nums text-subtle" title="Текущий масштаб">{{ zoomPercent }}%</span>
          </div>

          <button
            v-if="!showInspector"
            type="button"
            class="grid h-7 place-items-center rounded border border-line px-2 text-2xs text-muted transition-colors hover:text-content"
            title="Показать свойства"
            @click="showInspector = true"
          >Свойства</button>
        </div>

        <input
          ref="imageInput"
          type="file"
          accept="image/png,image/jpeg,image/webp,image/svg+xml"
          class="hidden"
          @change="onImageChosen"
          @cancel="tool = 'select'"
        />
        <input ref="jsonInput" type="file" accept=".json,application/json" class="hidden" @change="onJsonChosen" />

        <!-- Холст: занимает всю оставшуюся высоту. Обёртка relative — подложка
             для баннера опубликованной версии (поверх холста, не в потоке). -->
        <div class="relative min-h-0 flex-1">
          <div
            ref="canvasHost"
            :class="cn(
              'absolute inset-0 bg-surface-2',
              tool === 'pan' ? 'cursor-grab active:cursor-grabbing' : tool === 'select' ? 'cursor-default' : 'cursor-crosshair',
              isLocked && 'cursor-default',
            )"
          />

          <!-- Опубликованная версия: схема неизменяема (ТЗ §6). Раньше
               единственным напоминанием был маленький «Новая версия» в шапке
               и строка в подвале — человек открывал зал, видел серые
               инструменты и делал вывод «конструктор не работает». Баннер
               называет причину и даёт одно очевидное действие. -->
          <div
            v-if="isLocked"
            class="pointer-events-none absolute inset-x-0 top-3 z-10 flex justify-center px-4"
          >
            <div class="pointer-events-auto flex items-center gap-3 rounded-lg border border-sun-500/40 bg-surface px-4 py-2.5 shadow-xl">
              <span class="text-lg leading-none" aria-hidden="true">🔒</span>
              <div class="min-w-0">
                <p class="text-xs font-semibold text-content">Версия {{ published }} опубликована и неизменяема</p>
                <p class="text-2xs text-muted">Правки создадут черновик новой версии — схема останется в продаже</p>
              </div>
              <NButton variant="primary" size="sm" @click="newVersion">Новая версия</NButton>
            </div>
          </div>
        </div>

        <div v-if="seatPriceLegend.length" class="flex flex-none flex-wrap items-center gap-x-3 gap-y-1 border-t border-line px-3 py-1.5" aria-label="Цены мест на схеме">
          <span class="text-2xs font-medium text-subtle">Цены:</span>
          <span v-for="item in seatPriceLegend" :key="item.price" class="flex items-center gap-1.5 text-2xs text-muted">
            <i class="size-2.5 rounded-full" :style="{ backgroundColor: item.color }" /> {{ money(item.price) }}
          </span>
        </div>

        <div class="flex flex-none flex-wrap items-center justify-between gap-2 border-t border-line px-3 py-1 text-2xs text-subtle">
          <span class="truncate">
            Колесо — масштаб · <kbd class="rounded border border-line px-1 font-mono">Space</kbd>+тяга — панорама · <kbd class="rounded border border-line px-1 font-mono">V</kbd>/<kbd class="rounded border border-line px-1 font-mono">H</kbd> — инструменты · тяга за место двигает место, за подпись сектора — весь сектор
          </span>
          <span v-if="isLocked" class="flex-none">Опубликованная версия неизменяема</span>
        </div>
      </section>

      <!-- Подложка под выезжающие свойства: клик мимо закрывает панель и
           возвращает холст целиком (только в режиме «поверх холста»). -->
      <div
        v-if="overlayPanels && showInspector"
        class="absolute inset-0 z-10 bg-black/25"
        @click="showInspector = false"
      />

      <!-- Инспектор -->
      <aside
        v-if="showInspector"
        :class="cn(
          'flex min-h-0 w-[320px] flex-none flex-col border-l border-line bg-surface',
          overlayPanels
            ? 'absolute inset-y-0 right-0 z-20 shadow-xl'
            : 'relative z-auto shadow-none',
        )"
      >
        <div class="flex flex-none items-center justify-between gap-1 border-b border-line px-2 py-1.5">
          <h2 class="px-1 text-2xs font-semibold uppercase tracking-wide text-subtle">Свойства</h2>
          <button
            type="button"
            class="grid h-6 w-6 place-items-center rounded text-xs text-muted transition-colors hover:bg-surface-3 hover:text-content"
            title="Скрыть свойства (освободить место)"
            @click="showInspector = false"
          >✕</button>
        </div>

        <div class="min-h-0 flex-1 space-y-3 overflow-y-auto p-3">
        <!-- Генератор сектора (§49) -->
        <div ref="generatorPanel" class="surface-card overflow-hidden">
          <div class="border-b border-line px-3 py-2.5">
            <h2 class="text-sm font-semibold text-content">Создать сектор</h2>
            <p class="mt-0.5 text-xs text-subtle">Укажите размер рядов — места расставятся автоматически.</p>
          </div>
          <div class="space-y-3 p-3">
            <NInput v-model="form.name" label="Название" placeholder="Партер A" :error="form.name.trim() === '' ? 'Введите название сектора' : undefined" />
            <NSegmented
              v-model="form.shape"
              :segments="[{ value: 'grid', label: 'Прямоугольник' }, { value: 'arc', label: 'Амфитеатр' }]"
              block
              aria-label="Форма рядов"
            />
            <p v-if="form.shape === 'arc'" class="text-2xs text-subtle">
              Места раскладываются по дуге, как в амфитеатре. Угол раствора 180° даёт полукруг.
            </p>
            <div v-if="form.shape === 'arc'" class="grid grid-cols-2 gap-2">
              <NInput :model-value="form.arcSpread" label="Угол раствора, °" type="number" hint="180 — полукруг" @update:model-value="clampIntField('arcSpread', $event, 10, 180)" />
            </div>
            <div class="grid grid-cols-2 gap-2">
              <NInput :model-value="form.rows" label="Рядов" type="number" @update:model-value="clampIntField('rows', $event, 1, 100)" />
              <NInput :model-value="form.seatsPerRow" label="Мест в ряду" type="number" @update:model-value="clampIntField('seatsPerRow', $event, 1, 100)" />
            </div>
            <NInput
              :model-value="priceRubField(form.priceMinor)"
              label="Цена по умолчанию, ₽"
              type="number"
              hint="Целое число рублей; в схеме сохраняется в копейках. Можно переопределить для каждого ряда ниже"
              @update:model-value="setFormPriceRub($event)"
            />
            <NInput :model-value="form.vipRows" label="VIP-рядов сверху" type="number" @update:model-value="clampIntField('vipRows', $event, 0, 50)" />
            <NButton block :disabled="isLocked" @click="generateSector()">Создать сектор</NButton>
          </div>
        </div>

        <!-- Свойства сектора + цены по рядам (§50) -->
        <div v-if="selectedSector" class="surface-card overflow-hidden">
          <div class="border-b border-line px-3 py-2.5">
            <h2 class="text-sm font-semibold text-content">Сектор · {{ selectedSector.name }}</h2>
          </div>
          <div class="space-y-3 p-3">
            <NInput :model-value="displayedSectorName" label="Название" :disabled="isLocked" :error="sectorNameError" @update:model-value="setSectorName" />
            <NInput
              :model-value="priceRubField(selectedSector.priceMinor)"
              label="Цена по умолчанию, ₽"
              type="number"
              :disabled="isLocked"
              :error="sectorPriceError"
              hint="Целое число рублей; в payload сохраняется в копейках (§50)"
              @update:model-value="setSectorPriceRub"
            />
            <dl class="flex justify-between rounded-lg bg-surface-2 px-3 py-2 text-sm">
              <dt class="text-muted">Мест</dt>
              <dd class="tabular-nums text-content">{{ selectedSector.seats.length }}</dd>
            </dl>
            <template v-if="selectedSector.shape === 'table'">
              <NInput
                :model-value="String(selectedSector.seats.length)"
                label="Мест за столом"
                type="number"
                :min="1"
                :max="60"
                :disabled="isLocked"
                @update:model-value="setTableSeatCount(selectedSector!, $event)"
              />
              <NButton
                variant="secondary"
                block
                size="sm"
                :disabled="isLocked || selectedSector.seats.length < 2"
                @click="alignTableSeats(selectedSector!)"
              >
                Выровнять места по кольцу
              </NButton>
              <p class="text-2xs text-subtle">
                Банкетный стол: места по кольцу, одна цена на весь стол. Выравнивание
                приводит «сырые» координаты импорта к ровному кольцу, не сдвигая стол.
              </p>
            </template>
            <template v-if="selectedSector.shape !== 'table'">
              <!-- Ряды: выбор, вставка, удаление, цены — всё в одном месте.
                   Ряд это единица работы (зал на 400 мест правят рядами, а не
                   местами), поэтому его операции стоят выше по списку, чем
                   свойства отдельного места. -->
              <details v-if="selectedSector.seats.length" open class="text-xs">
                <summary class="cursor-pointer select-none text-muted hover:text-content">
                  Ряды · {{ selectedRowNumbers.length }} · §48
                </summary>
                <div class="mt-2 max-h-56 space-y-1 overflow-y-auto rounded bg-surface-2 p-2">
                  <div
                    v-for="row in selectedRowNumbers"
                    :key="row"
                    :class="cn(
                      'flex items-center gap-1.5 rounded px-1.5 py-1 transition-colors',
                      activeRow === row ? 'bg-brand-500/10' : 'hover:bg-surface-3',
                    )"
                  >
                    <button
                      type="button"
                      class="flex-1 truncate text-left text-subtle transition-colors hover:text-content"
                      :title="`Выделить все места ряда ${row}`"
                      @click="activeRow = row; selectRow(row)"
                    >Ряд {{ row }}</button>
                    <span class="flex-none text-2xs tabular-nums text-subtle">{{ seatsInRow(selectedSector, row).length }}</span>
                    <input
                      :value="selectedSector.rowPrices[row] != null ? Math.round(minorToRub(selectedSector.rowPrices[row])) : ''"
                      type="number"
                      min="1"
                      step="1"
                      placeholder="—"
                      :disabled="isLocked"
                      :title="displayedRowPriceError(row)"
                      class="h-7 w-16 flex-none rounded-md border bg-surface px-1.5 text-right text-xs text-content tabular-nums focus:outline-none disabled:opacity-50"
                      :class="displayedRowPriceError(row) ? 'border-rose-500' : 'border-line focus:border-brand-400'"
                      @change="onRowPriceInput(row, ($event.target as HTMLInputElement).value)"
                    />
                    <button
                      type="button"
                      class="grid h-6 w-6 flex-none place-items-center rounded text-2xs text-muted transition-colors hover:bg-surface-3 hover:text-content"
                      :disabled="isLocked"
                      title="Вставить ряд ниже"
                      @click="addRowAfter(row)"
                    >＋</button>
                    <button
                      type="button"
                      class="grid h-6 w-6 flex-none place-items-center rounded text-2xs text-muted transition-colors hover:bg-rose-500/10 hover:text-rose-400 disabled:opacity-40"
                      :disabled="isLocked"
                      title="Удалить ряд"
                      @click="removeRow(row)"
                    >✕</button>
                  </div>
                </div>
              </details>

              <!-- Шаг сетки: плотность рассадки в пикселях -->
              <details class="text-xs">
                <summary class="cursor-pointer select-none text-muted hover:text-content">Шаг мест и рядов</summary>
                <div class="mt-2 grid grid-cols-2 gap-2">
                  <NInput
                    :model-value="String(SEAT + GAP)"
                    label="Шаг мест, px"
                    type="number"
                    :min="1"
                    :disabled="isLocked"
                    hint="Расстояние между центрами соседних мест"
                    @update:model-value="(v: string | number) => clampIntField('seatStep', v, 1, 400)"
                  />
                  <NInput
                    :model-value="String(SEAT + ROW_GAP)"
                    label="Шаг рядов, px"
                    type="number"
                    :min="1"
                    :disabled="isLocked"
                    hint="Расстояние между рядами"
                    @update:model-value="(v: string | number) => clampIntField('rowStep', v, 1, 400)"
                  />
                </div>
                <NButton
                  variant="secondary" size="sm" block class="mt-2"
                  :disabled="isLocked || selectedSector.shape !== 'grid'"
                  @click="applyStep(form.seatStep, form.rowStep)"
                >Применить шаг</NButton>
                <p v-if="selectedSector.shape !== 'grid'" class="mt-1 text-2xs text-subtle">
                  Дуга и стол строятся по радиусу — шаг к ним не применяется.
                </p>
              </details>

              <div class="flex gap-2">
                <NButton variant="secondary" size="sm" block :disabled="isLocked" @click="addRowToSelected">+ Ряд</NButton>
                <NButton variant="secondary" size="sm" block :disabled="isLocked" @click="resequenceSelectedSector">Нумерация</NButton>
              </div>
            </template>
            <NButton variant="danger" block :disabled="isLocked" @click="selectedSector && deleteSector(selectedSector.id)">Удалить сектор</NButton>
          </div>
        </div>

        <!-- Свойства места / мультивыделение -->
        <div v-if="selectedSeatIds.size > 0" class="surface-card overflow-hidden">
          <div class="border-b border-line px-3 py-2.5">
            <h2 class="text-sm font-semibold text-content">
              {{ selectedSeatIds.size === 1 ? 'Место' : `Выбрано: ${seatsLabel(selectedSeatIds.size)}` }}
            </h2>
          </div>
          <div class="space-y-3 p-3">
            <template v-if="singleSelectedSeat">
              <div class="grid grid-cols-2 gap-2">
                <NInput :model-value="String(singleSelectedSeat.row)" label="Ряд" type="number" disabled />
                <NInput :model-value="String(singleSelectedSeat.number)" label="Место" type="number" disabled />
              </div>
              <NSelect
                :model-value="singleSelectedSeat?.kind ?? 'standard'"
                :options="KIND_OPTIONS"
                label="Тип места"
                :disabled="isLocked"
                @update:model-value="setSeatKind"
              />
              <NInput
                :model-value="singleSeatPriceField"
                label="Цена места, ₽"
                type="number"
                :min="0"
                hint="Пусто — цена ряда/сектора"
                :disabled="isLocked"
                :error="singleSeatPriceError"
                @update:model-value="(v: string | number) => setSeatPriceRub(String(v).trim() === '' ? null : String(v))"
              />
            </template>
            <p v-else class="text-xs text-subtle">Групповые операции действуют на все выделенные места.</p>
            <template v-if="selectedSeatIds.size > 1">
              <NInput
                :model-value="priceRubField(groupSeatPriceMinor)"
                label="Цена всех выбранных, ₽"
                type="number"
                :min="0"
                hint="Установит индивидуальную цену каждому месту"
                :disabled="isLocked"
                @update:model-value="(v: string | number) => setSeatPriceRub(String(v).trim() === '' ? null : String(v))"
              />
              <!-- Тип места для группы: без этого «сделать ряд VIP» требовало
                   бы выбирать место за местом — а ряд это ровно тот случай,
                   когда тип назначают всем сразу. -->
              <NSelect
                :model-value="groupSeatKind"
                :options="[{ value: '', label: '— не менять —' }, ...KIND_OPTIONS]"
                label="Тип всех выбранных"
                :disabled="isLocked"
                @update:model-value="(v: string) => { if (v) setSeatKindForSelection(v as SeatKind) }"
              />
              <!-- Выравнивание и распределение: тонкая правка уже расставленного -->
              <div>
                <span class="mb-1 block text-sm font-medium text-content">Выравнивание</span>
                <div class="grid grid-cols-3 gap-1">
                  <button
                    v-for="a in ALIGN_ACTIONS" :key="a.edge"
                    type="button"
                    class="rounded-md border border-line px-1 py-1.5 text-2xs text-muted transition-colors hover:bg-surface-3 hover:text-content"
                    :disabled="isLocked"
                    :title="a.hint"
                    @click="alignSelected(a.edge)"
                  >{{ a.label }}</button>
                </div>
                <div class="mt-1 grid grid-cols-2 gap-1">
                  <button
                    type="button"
                    class="rounded-md border border-line px-1 py-1.5 text-2xs text-muted transition-colors hover:bg-surface-3 hover:text-content"
                    :disabled="isLocked"
                    title="Расставить выбранные места с равным шагом по горизонтали"
                    @click="distributeSelected('x')"
                  >Ровно по X</button>
                  <button
                    type="button"
                    class="rounded-md border border-line px-1 py-1.5 text-2xs text-muted transition-colors hover:bg-surface-3 hover:text-content"
                    :disabled="isLocked"
                    title="Расставить выбранные места с равным шагом по вертикали"
                    @click="distributeSelected('y')"
                  >Ровно по Y</button>
                </div>
              </div>
            </template>
            <div v-if="sectors.length > 1">
              <NSelect
                :model-value="reassignTarget"
                :options="reassignOptions"
                label="Переназначить в сектор"
                hint="Переносит выбранные места, сохраняя их положение на холсте"
                :disabled="isLocked"
                @update:model-value="(v: string) => { reassignTarget = v; if (v) reassignSelectedSeats(v) }"
              />
            </div>
            <div class="flex gap-2">
              <NButton variant="secondary" size="sm" block :disabled="isLocked" @click="duplicateSelection">Дублировать</NButton>
              <NButton variant="danger" size="sm" block :disabled="isLocked" @click="deleteSelection">Удалить</NButton>
            </div>
          </div>
        </div>

        <!-- Свойства выбранного статического объекта (§47: stage/entrance/table/text/standing) -->
        <div v-if="selectedStatic" class="surface-card overflow-hidden">
          <div class="border-b border-line px-3 py-2.5">
            <h2 class="text-sm font-semibold text-content">{{ STATIC_KIND_LABELS[selectedStatic.kind] ?? 'Объект' }}</h2>
          </div>
          <div class="space-y-3 p-3">
            <NInput
              :model-value="selectedStatic.text ?? ''"
              label="Подпись"
              :disabled="isLocked"
              @update:model-value="(v: string) => setStaticText(selectedStatic!, v)"
            />
            <div class="grid grid-cols-2 gap-2">
              <NInput
                :model-value="String(Math.round(selectedStatic.x))" label="X, пикс." type="number" :min="0" :max="20000" :disabled="isLocked"
                @update:model-value="(v: string | number) => setStaticNum(selectedStatic!, 'x', v, 0, 20000)"
              />
              <NInput
                :model-value="String(Math.round(selectedStatic.y))" label="Y, пикс." type="number" :min="0" :max="20000" :disabled="isLocked"
                @update:model-value="(v: string | number) => setStaticNum(selectedStatic!, 'y', v, 0, 20000)"
              />
              <NInput
                :model-value="String(Math.round(selectedStatic.width ?? 0))" label="Ширина, пикс." type="number" :min="1" :max="20000" :disabled="isLocked"
                @update:model-value="(v: string | number) => setStaticNum(selectedStatic!, 'width', v, 1, 20000)"
              />
              <NInput
                :model-value="String(Math.round(selectedStatic.height ?? 0))" label="Высота, пикс." type="number" :min="1" :max="20000" :disabled="isLocked"
                @update:model-value="(v: string | number) => setStaticNum(selectedStatic!, 'height', v, 1, 20000)"
              />
              <NInput
                :model-value="String(Math.round(selectedStatic.rotation ?? 0))" label="Поворот, °" type="number" :min="-360" :max="360" :disabled="isLocked"
                @update:model-value="(v: string | number) => setStaticNum(selectedStatic!, 'rotation', v, -360, 360)"
              />
              <NInput
                v-if="selectedStatic.kind === 'standing'"
                :model-value="String(selectedStatic.capacity ?? 0)" label="Вместимость" type="number" :min="1" :max="100000" :disabled="isLocked"
                :error="requiredNonNegativeError(selectedStatic.capacity ?? 0, 'Вместимость')"
                @update:model-value="(v: string | number) => setStaticNum(selectedStatic!, 'capacity', v, 1, 100000)"
              />
              <NInput
                v-if="selectedStatic.kind === 'standing'"
                :model-value="priceRubField(selectedStatic.priceMinor ?? 0)"
                label="Цена за место, ₽" type="number" :min="1" :disabled="isLocked"
                :error="rowPriceError(minorToRub(selectedStatic.priceMinor ?? 0))"
                @update:model-value="(v: string | number) => setStandingPriceRub(selectedStatic!, v)"
              />
            </div>
            <label class="block">
              <span class="mb-1 flex justify-between text-sm font-medium text-content">
                Прозрачность <span class="tabular-nums text-subtle">{{ Math.round((selectedStatic.opacity ?? 1) * 100) }}%</span>
              </span>
              <input
                type="range" min="0" max="1" step="0.05"
                :value="selectedStatic.opacity ?? 1"
                :disabled="isLocked"
                class="w-full accent-brand-500"
                @input="(e) => setStaticOpacity(selectedStatic!, (e.target as HTMLInputElement).value)"
              />
            </label>
            <div class="flex gap-2">
              <NButton variant="secondary" size="sm" block :disabled="isLocked" @click="toggleStaticLocked">
                {{ selectedStatic.locked ? '🔓 Разблокировать' : '🔒 Заблокировать' }}
              </NButton>
              <NButton variant="danger" size="sm" block :disabled="isLocked" @click="removeSelectedStatic">Удалить</NButton>
            </div>
          </div>
        </div>

        <!-- Групповое выделение статики без единственного объекта -->
        <div v-else-if="selectedStaticIds.size > 1" class="surface-card overflow-hidden">
          <div class="border-b border-line px-3 py-2.5">
            <h2 class="text-sm font-semibold text-content">Выбрано объектов: {{ selectedStaticIds.size }}</h2>
          </div>
          <div class="space-y-2 p-3">
            <p class="text-xs text-subtle">Объекты можно перемещать группой. Свойства доступны при одиночном выделении.</p>
            <NButton variant="danger" size="sm" block :disabled="isLocked" @click="deleteSelection">Удалить выбранные</NButton>
          </div>
        </div>

        <!-- Свойства фона (§51): позиция, масштаб, поворот, прозрачность, блокировка -->
        <div v-if="selectedBackground" class="surface-card overflow-hidden">
          <div class="border-b border-line px-3 py-2.5">
            <h2 class="text-sm font-semibold text-content">Фон · изображение</h2>
          </div>
          <div class="space-y-3 p-3">
            <div class="grid grid-cols-2 gap-2">
              <NInput
                :model-value="String(Math.round(selectedBackground.x))" label="X, пикс." type="number" :disabled="isLocked || selectedBackground.locked"
                @update:model-value="(v: string | number) => setBackgroundNum(selectedBackground!, 'x', v)"
              />
              <NInput
                :model-value="String(Math.round(selectedBackground.y))" label="Y, пикс." type="number" :disabled="isLocked || selectedBackground.locked"
                @update:model-value="(v: string | number) => setBackgroundNum(selectedBackground!, 'y', v)"
              />
              <NInput
                :model-value="String(Math.round(selectedBackground.width))" label="Ширина, пикс." type="number" :min="1" :max="20000" :disabled="isLocked || selectedBackground.locked"
                @update:model-value="(v: string | number) => setBackgroundNum(selectedBackground!, 'width', v)"
              />
              <NInput
                :model-value="String(Math.round(selectedBackground.height))" label="Высота, пикс." type="number" :min="1" :max="20000" :disabled="isLocked || selectedBackground.locked"
                @update:model-value="(v: string | number) => setBackgroundNum(selectedBackground!, 'height', v)"
              />
              <NInput
                :model-value="String(Math.round(selectedBackground.rotation))" label="Поворот, °" type="number" :min="-360" :max="360" :disabled="isLocked || selectedBackground.locked"
                @update:model-value="(v: string | number) => setBackgroundNum(selectedBackground!, 'rotation', v)"
              />
            </div>
            <label class="block">
              <span class="mb-1 flex justify-between text-sm font-medium text-content">
                Прозрачность <span class="tabular-nums text-subtle">{{ Math.round(selectedBackground.opacity * 100) }}%</span>
              </span>
              <input
                type="range" min="0" max="1" step="0.05"
                :value="selectedBackground.opacity"
                :disabled="isLocked || selectedBackground.locked"
                class="w-full accent-brand-500"
                @input="(e) => setBackgroundNum(selectedBackground!, 'opacity', (e.target as HTMLInputElement).value)"
              />
            </label>
            <div class="flex gap-2">
              <NButton variant="secondary" size="sm" block :disabled="isLocked" @click="toggleBackgroundLocked">
                {{ selectedBackground.locked ? '🔓 Разблокировать' : '🔒 Заблокировать' }}
              </NButton>
              <NButton variant="danger" size="sm" block :disabled="isLocked" @click="removeBackground">Удалить фон</NButton>
            </div>
          </div>
        </div>

        <p v-if="!selectedSector && selectedSeatIds.size === 0 && selectedStaticIds.size === 0 && !selectedBackground" class="px-1 text-xs text-subtle">
          Выберите сектор, место, объект или фон на холсте — здесь появятся их свойства
        </p>
        </div>
      </aside>
    </div>
  </div>
</template>
