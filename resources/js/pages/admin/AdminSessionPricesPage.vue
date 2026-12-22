<script setup lang="ts">
/**
 * Цены на ряды сеанса (админка).
 *
 * Источник списка рядов — инвентарь сеанса (GET /inventory?session_id=N):
 *   - сидячие места группируются по seat.row_id (hall_rows.id),
 *   - стоячие зоны — по standing_zone_id (standing_zones.id).
 * Применение цен — PATCH /inventory/sessions/{sessionId}/prices
 * (сервис не трогает холды и sold, синхронизирует открытые корзины).
 */
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import NButton from '@/components/ui/NButton.vue'
import NCheckbox from '@/components/ui/NCheckbox.vue'
import NInput from '@/components/ui/NInput.vue'
import NSelect from '@/components/ui/NSelect.vue'
import { useUiStore } from '@/stores/ui'
import { get, send } from '@/lib/api'
import { fetchInventory, type InventoryItem } from '@/lib/inventory'
import { buildSeatPricePalette } from '@/lib/hall'
import { money, plural, rowsLabel, seatsLabel } from '@/lib/format'
import { minorToRub, rubToMinor } from '@/lib/money'

const props = defineProps<{ sessionId?: number }>()
const route = useRoute()
const router = useRouter()
const ui = useUiStore()

interface ApiSession {
  id: number
  event_id: number
  hall_id: number
  schema_version_id?: number | null
  starts_at: string
  status: string
  sales_start_at?: string | null
  event?: { id: number; title: string } | null
  hall?: { id: number; name: string } | null
}

interface RowEntry {
  /** Ключ запроса: row_id (сидячие) или standing_zone_id (стоячие). */
  id: number
  kind: 'seat' | 'standing'
  label: string
  /** Сектор/стол из схемы — нужен для сортировки и подписи. */
  sector: string
  /** Настоящий номер ряда (`hall_rows.number`), а не внутренний row_id. */
  rowNumber: string
  seatsCount: number
  /** Текущая цена ряда с сервера (минорные единицы). */
  currentMinor: number
  /** Минимум/максимум по ряду: в ряду бывают VIP-места с индивидуальной ценой. */
  minMinor: number
  maxMinor: number
  /** Цены внутри ряда различаются — в ряду есть места со своей ценой из схемы. */
  mixed: boolean
  /** Сколько свободных мест ряда имеют свою цену в схеме (VIP и т.п.). */
  individualCount: number
  /** Введленная цена в рублях ('' — не менять). */
  priceRub: string
}

const sessionId = computed(() => props.sessionId ?? Number(route.params.id))
const session = ref<ApiSession | null>(null)
const rows = ref<RowEntry[]>([])

/* ── Копирование цен из другого сеанса этого же мероприятия ───────────── */
interface SessionOption {
  id: number
  starts_at: string
  hall?: { name?: string } | null
}
const availableSessions = ref<SessionOption[]>([])

function unwrapList<T>(payload: unknown): T[] {
  if (Array.isArray(payload)) return payload as T[]
  const inner = (payload as { data?: unknown } | null)?.data
  return Array.isArray(inner) ? (inner as T[]) : []
}
const copySourceSessionId = ref('')
const copyingPrices = ref(false)
const copyError = ref<string | null>(null)
const copyNotice = ref<string | null>(null)
const inventory = ref<InventoryItem[]>([])
const loading = ref(true)
const loadError = ref<string | null>(null)
const saving = ref(false)
const saveError = ref<string | null>(null)
/** После применения — сводка сервера (rows_updated / items_updated / …). */
const savedSummary = ref<string | null>(null)
/**
 * «Только этот сеанс» — по умолчанию ВКЛ.
 *
 * Флаг `session_only` в `PATCH /inventory/sessions/{id}/prices` отвязывает цены
 * концерта от сетки зала: без него `updateRowPrices()` перезаписывает
 * `hall_rows.price_amount`, который `generateFromSchema()` берёт источником
 * истины ряда, и следующая дата в том же зале наследует разовую лесенницу.
 *
 * Дефолт именно такой, потому что базовая сетка — цены импорта/схемы, «общие для
 * зала», а цены конкретного концерта у нас свои. Кто хочет задать цены залу
 * «на все будущие сеансы» — снимает галочку.
 */
const sessionOnly = ref(true)

/* ── Визуальный редактор цен ─────────────────────────────────────────
 * Карта зала с местами, раскрашенными по текущей цене. Клик по месту
 * выделяет весь его ряд (все места ряда); выделенные ряды можно массово
 * оценить одним числом. Легенда и оценка выручки — рядом.
 */
const selectedRows = ref<Set<string>>(new Set())
const bulkPriceRub = ref('')
const visualError = ref<string | null>(null)

function rowKey(r: RowEntry): string {
  return `${r.kind}-${r.id}`
}

function toggleRowSelection(key: string): void {
  const next = new Set(selectedRows.value)
  if (next.has(key)) next.delete(key)
  else next.add(key)
  selectedRows.value = next
}

function selectAllRows(): void {
  selectedRows.value = new Set(rows.value.map(rowKey))
}

function clearSelection(): void {
  selectedRows.value = new Set()
}

const seatItems = computed(() => inventory.value.filter((i) => i.type === 'seat' && i.seat))
const standingItems = computed(() => inventory.value.filter((i) => i.type === 'standing'))

const pricePalette = computed(() => buildSeatPricePalette(seatItems.value.map((i) => Number(i.price_amount ?? 0))))

function seatColor(item: InventoryItem): string {
  return pricePalette.value.get(Math.round(Number(item.price_amount ?? 0))) ?? '#8E74FF'
}

function seatRowKey(item: InventoryItem): string {
  if (item.type === 'standing' || item.standing_zone_id != null) {
    return `z${Number(item.standing_zone_id ?? 0)}`
  }
  return `r${Number(item.seat?.row_id ?? 0)}`
}

function standingZonePos(z: InventoryItem): { x: number; y: number } {
  const meta = z.metadata_json
  const raw = meta && typeof meta === 'object' ? (meta as Record<string, unknown>).standing_zone : null
  const point = raw && typeof raw === 'object' ? (raw as Record<string, unknown>) : null
  const x = Number(point?.x ?? 0)
  const y = Number(point?.y ?? 0)
  return { x: Number.isFinite(x) ? x : 0, y: Number.isFinite(y) ? y : 0 }
}

const visualBounds = computed(() => {
  const seatXs = seatItems.value.map((i) => Number(i.seat?.x ?? 0))
  const seatYs = seatItems.value.map((i) => Number(i.seat?.y ?? 0))
  const standingXs = standingItems.value.map((i) => standingZonePos(i).x)
  const standingYs = standingItems.value.map((i) => standingZonePos(i).y)
  const xs = [...seatXs, ...standingXs]
  const ys = [...seatYs, ...standingYs]
  if (xs.length === 0) return { minX: 0, minY: 0, maxX: 900, maxY: 520 }
  return {
    minX: Math.min(...xs) - 20,
    minY: Math.min(...ys) - 20,
    maxX: Math.max(...xs) + 20,
    maxY: Math.max(...ys) + 20,
  }
})

const visualViewBox = computed(() => {
  const b = visualBounds.value
  return `${b.minX} ${b.minY} ${b.maxX - b.minX} ${b.maxY - b.minY}`
})

const legendPrices = computed(() => {
  const counts = new Map<number, number>()
  for (const s of seatItems.value) {
    const p = Math.round(Number(s.price_amount ?? 0))
    counts.set(p, (counts.get(p) ?? 0) + 1)
  }
  return [...counts.entries()]
    .sort((a, b) => a[0] - b[0])
    .map(([price, count]) => ({ price, count, color: pricePalette.value.get(price) ?? '#8E74FF' }))
})

const estimatedRevenueMinor = computed(() =>
  rows.value.reduce((sum, r) => {
    const price = r.priceRub.trim() !== '' ? (toMinor(r.priceRub) ?? r.currentMinor) : r.currentMinor
    return sum + price * r.seatsCount
  }, 0),
)

const globalMinPrice = computed(() => (rows.value.length ? Math.min(...rows.value.map((r) => r.currentMinor)) : 0))
const globalMaxPrice = computed(() => (rows.value.length ? Math.max(...rows.value.map((r) => r.currentMinor)) : 0))

async function applySelected(): Promise<void> {
  if (saving.value || selectedRows.value.size === 0) return
  const minor = toMinor(bulkPriceRub.value)
  if (minor === null) {
    visualError.value = 'Проверьте цену: нужно неотрицательное число (рубли, разделитель — точка или запятая).'
    return
  }
  saving.value = true
  visualError.value = null
  try {
    const payloadRows = rows.value
      .filter((r) => selectedRows.value.has(rowKey(r)))
      .map((r) => ({
        ...(r.kind === 'standing' ? { standing_zone_id: r.id } : { row_id: r.id }),
        price_amount: minor,
      }))
    const res = await send<{
      rows_updated: number
      items_updated: number
      items_kept_individual: number
      cart_items_updated: number
    }>(
      `/inventory/sessions/${sessionId.value}/prices`, 'PATCH', { rows: payloadRows, session_only: sessionOnly.value },
    )
    const d = res.data
    ui.notify('mint', 'Цены применены', `Сеанс #${sessionId.value}: ${rowsLabel(payloadRows.length)}`)
    selectedRows.value = new Set()
    bulkPriceRub.value = ''
    await load()
    savedSummary.value = `Обновлено: ${rowsLabel(d.rows_updated)}, ${seatsLabel(d.items_updated)}, ${plural(d.cart_items_updated, 'позиция', 'позиции', 'позиций')} в корзинах.`
      + (d.items_kept_individual > 0
        ? ` ${d.items_kept_individual} ${plural(d.items_kept_individual, 'место', 'места', 'мест')} со своей ценой из схемы (VIP и др.) не изменены.`
        : '')
  } catch (e) {
    visualError.value = e instanceof Error ? e.message : String(e)
  } finally {
    saving.value = false
  }
}

async function load(): Promise<void> {
  loading.value = true
  loadError.value = null
  savedSummary.value = null
  try {
    const [sesRes, inv] = await Promise.all([
      get<ApiSession>(`/sessions/${sessionId.value}`),
      fetchInventory(sessionId.value),
    ])
    // GET /sessions/{id} отдаёт плоский объект внутри { data: {...} } —
    // sesRes.data уже является сеансом.
    session.value = sesRes.data
    inventory.value = (inv.items ?? []) as InventoryItem[]
    void loadAvailableSessions()

    // Группировка мест по рядам / стоячим зонам.
    //
    // ПОДПИСЬ РЯДА — ПО СЕКТОРУ И НОМЕРУ РЯДА, А НЕ ПО `seat.label`.
    //   В залах-«столах» (Вавилон) у каждого стола своя схема с одним рядом
    //   «Ряд 1», поэтому `seat.label` у ВСЕХ 54 столов одинаковый — список
    //   превращался в 54 неотличимые строки «Ряд 1 Место 1», и админ правил
    //   цену наугад. `InventoryController::index()` уже добавляет к `seat`
    //   `sector_name` и `row_number` именно для этого.
    const byKey = new Map<string, RowEntry>()
    for (const item of inv.items as InventoryItem[]) {
      const isStanding = item.type === 'standing' || item.standing_zone_id != null
      const keyId = isStanding ? Number(item.standing_zone_id ?? 0) : Number(item.seat?.row_id ?? 0)
      if (!keyId) continue
      const key = `${isStanding ? 'z' : 'r'}${keyId}`
      const price = Number(item.price_amount ?? 0)
      const meta = (item.metadata_json ?? null) as { zone_name?: string; sector_name?: string } | null
      const sector = String(item.seat?.sector_name ?? meta?.sector_name ?? '')
      const rowNumber = String(item.seat?.row_number ?? item.seat?.row_id ?? keyId)
      const existing = byKey.get(key)
      if (existing) {
        const cap = isStanding ? Number(item.capacity ?? 1) : 1
        existing.seatsCount += cap
        existing.minMinor = Math.min(existing.minMinor, price)
        existing.maxMinor = Math.max(existing.maxMinor, price)
        // Разные цены внутри ряда — это VIP-место из схемы, а не ошибка.
        // Показываем диапазон и счётчик: цена ряда НЕ перезаписывает такие
        // места (приоритет «место → ряд → сектор»), это надо видеть заранее.
        if (price !== existing.currentMinor) existing.mixed = true
        if (Number(item.seat?.price_amount ?? 0) > 0) existing.individualCount += 1
        continue
      }
      byKey.set(key, {
        id: keyId,
        kind: isStanding ? 'standing' : 'seat',
        label: isStanding
          ? String(item.standing_zone?.name ?? meta?.zone_name ?? meta?.sector_name ?? `Стоячая зона #${keyId}`)
          : sector
            ? `${sector} · ряд ${rowNumber}`
            : `Ряд ${rowNumber}`,
        sector,
        rowNumber,
        seatsCount: isStanding ? Number(item.capacity ?? 1) : 1,
        currentMinor: price,
        minMinor: price,
        maxMinor: price,
        mixed: false,
        individualCount: isStanding ? 0 : Number(item.seat?.price_amount ?? 0) > 0 ? 1 : 0,
        priceRub: '',
      })
    }
    // Порядок как в зале: сначала сектора/столы (натуральная сортировка, чтобы
    // «Стол 9» стоял до «Стол 44»), внутри — по номеру ряда. По `id` список
    // шёл в порядке генерации инвентаря и не совпадал ни с чем на канвасе.
    rows.value = [...byKey.values()].sort((a, b) => {
      if (a.kind !== b.kind) return a.kind === 'seat' ? -1 : 1
      const bySector = a.sector.localeCompare(b.sector, 'ru', { numeric: true })
      if (bySector !== 0) return bySector
      const an = Number(a.rowNumber)
      const bn = Number(b.rowNumber)
      if (Number.isFinite(an) && Number.isFinite(bn) && an !== bn) return an - bn
      return a.id - b.id
    })
    if (inv.truncated) {
      loadError.value = 'Инвентарь обрезан по лимиту страниц — список рядов может быть неполным.'
    }
  } catch (e) {
    loadError.value = e instanceof Error ? e.message : String(e)
  } finally {
    loading.value = false
  }
}

const changedCount = computed(() => rows.value.filter((r) => r.priceRub.trim() !== '').length)

/**
 * Ввод в рублях → минорные единицы; пустой ввод не участвует в запросе.
 *
 * `allowZero` — потому что бесплатный ряд здесь легален, в отличие от цены
 * сетки зала: там ноль отвергает серверная валидация. Само умножение на 100 —
 * правило `lib/money`, а не этой страницы.
 */
function toMinor(value: string): number | null {
  return rubToMinor(value, { allowZero: true })
}

const invalidEntries = computed(() =>
  rows.value.filter((r) => r.priceRub.trim() !== '' && toMinor(r.priceRub) === null),
)

async function apply(): Promise<void> {
  if (saving.value || changedCount.value === 0) return
  if (invalidEntries.value.length > 0) {
    saveError.value = 'Проверьте цены: нужно неотрицательное число (рубли, разделитель — точка или запятая).'
    return
  }
  saving.value = true
  saveError.value = null
  try {
    const payloadRows = rows.value
      .filter((r) => r.priceRub.trim() !== '')
      .map((r) => ({
        ...(r.kind === 'standing' ? { standing_zone_id: r.id } : { row_id: r.id }),
        price_amount: toMinor(r.priceRub) as number,
      }))
    // Контракт: PATCH /inventory/sessions/{id}/prices отдаёт { data: {...} };
    // send<D>() уже типизирован как Promise<{ data: D }>, поэтому D — сама статистика.
    const res = await send<{
      rows_updated: number
      items_updated: number
      items_kept_individual: number
      cart_items_updated: number
    }>(
      `/inventory/sessions/${sessionId.value}/prices`, 'PATCH', { rows: payloadRows, session_only: sessionOnly.value },
    )
    const d = res.data
    ui.notify('mint', 'Цены применены', `Сеанс #${sessionId.value}: ${rowsLabel(payloadRows.length)}`)
    const only = sessionOnly.value
    await load()
    savedSummary.value = `Обновлено: ${rowsLabel(d.rows_updated)}, ${seatsLabel(d.items_updated)}, ${plural(d.cart_items_updated, 'позиция', 'позиции', 'позиций')} в корзинах.`
      + (d.items_kept_individual > 0
        ? ` ${d.items_kept_individual} ${plural(d.items_kept_individual, 'место', 'места', 'мест')} со своей ценой из схемы (VIP и др.) не изменены.`
        : '')
      + (only
        ? ' Цены применены только к этому сеансу — сетка зала не тронута.'
        : ' Цены также записаны в сетку зала и унаследуются будущими сеансами.')
  } catch (e) {
    saveError.value = e instanceof Error ? e.message : String(e)
  } finally {
    saving.value = false
  }
}

/** Быстрое заполнение всех полей текущими ценами (чтобы править от них). */
function fillCurrent(): void {
  for (const r of rows.value) r.priceRub = String(minorToRub(r.currentMinor))
}

/* ── Копирование цен из другого сеанса ─────────────────────────────────── */
async function loadAvailableSessions(): Promise<void> {
  const ev = session.value?.event_id
  if (!ev) return
  try {
    const res = await get<unknown>(`/sessions?event_id=${ev}&per_page=100`)
    const list = unwrapList<SessionOption>((res as { data: unknown }).data)
    availableSessions.value = list.filter((s) => s.id !== sessionId.value)
    if (!availableSessions.value.some((s) => String(s.id) === copySourceSessionId.value)) {
      copySourceSessionId.value = availableSessions.value[0] ? String(availableSessions.value[0].id) : ''
    }
  } catch {
    availableSessions.value = []
  }
}

async function copyPricesFromSession(): Promise<void> {
  if (!copySourceSessionId.value || copyingPrices.value) return
  copyingPrices.value = true
  copyError.value = null
  copyNotice.value = null
  try {
    const srcInv = await fetchInventory(Number(copySourceSessionId.value))
    const items = (srcInv.items ?? []) as InventoryItem[]
    // Собираем цену по ряду/стоячей зоне из исходного сеанса.
    const byKey = new Map<string, number>()
    for (const it of items) {
      const isStanding = it.type === 'standing' || it.standing_zone_id != null
      const keyId = isStanding ? Number(it.standing_zone_id ?? 0) : Number(it.seat?.row_id ?? 0)
      if (!keyId) continue
      const k = `${isStanding ? 'z' : 'r'}${keyId}`
      if (!byKey.has(k)) byKey.set(k, Number(it.price_amount ?? 0))
    }
    const payloadRows = rows.value
      .map((r) => {
        const k = `${r.kind === 'standing' ? 'z' : 'r'}${r.id}`
        const price = byKey.get(k)
        if (price === undefined) return null
        return {
          ...(r.kind === 'standing' ? { standing_zone_id: r.id } : { row_id: r.id }),
          price_amount: price,
        }
      })
      .filter((x): x is NonNullable<typeof x> => x !== null)
    if (payloadRows.length === 0) {
      copyError.value = 'В исходном сеансе нет совпадающих рядов.'
      return
    }
    await send(`/inventory/sessions/${sessionId.value}/prices`, 'PATCH', { rows: payloadRows, session_only: true })
    copyNotice.value = `Скопировано цен: ${payloadRows.length}.`
    await load()
  } catch (e) {
    copyError.value = e instanceof Error ? e.message : String(e)
  } finally {
    copyingPrices.value = false
  }
}

/* ── Тарифные шаблоны ─────────────────────────────────────────────────
 * Шаблон хранит цены по сектору+номеру ряда и названию стоячей зоны,
 * поэтому применяется к любому сеансу этого зала, включая новую дату.
 */
interface PriceTemplate {
  id: string
  name: string
  rows: Array<{ kind: string; sector: string; row_number: string; zone_name: string; price_amount: number }>
}

const templates = ref<PriceTemplate[]>([])
const templateId = ref('')
const templateName = ref('')
const templateBusy = ref(false)
const templateError = ref<string | null>(null)
const templateNotice = ref<string | null>(null)
const templateOptions = computed(() => templates.value.map((t) => ({ value: t.id, label: t.name })))

async function loadTemplates(): Promise<void> {
  try {
    const res = await get<PriceTemplate[]>('/price-templates')
    templates.value = res.data ?? []
    if (!templates.value.some((t) => t.id === templateId.value)) {
      templateId.value = templates.value[0]?.id ?? ''
    }
  } catch (e) {
    templateError.value = e instanceof Error ? e.message : String(e)
  }
}

async function saveTemplate(): Promise<void> {
  const name = templateName.value.trim()
  if (!name || templateBusy.value) {
    templateError.value = name ? null : 'Укажите название тарифа.'
    return
  }
  templateBusy.value = true
  templateError.value = null
  templateNotice.value = null
  try {
    await send<PriceTemplate>('/price-templates', 'POST', { name, session_id: sessionId.value })
    templateName.value = ''
    await loadTemplates()
    templateNotice.value = `Тариф «${name}» сохранён по текущим ценам сеанса.`
  } catch (e) {
    templateError.value = e instanceof Error ? e.message : String(e)
  } finally {
    templateBusy.value = false
  }
}

async function applyTemplate(): Promise<void> {
  if (!templateId.value || templateBusy.value) return
  templateBusy.value = true
  templateError.value = null
  templateNotice.value = null
  try {
    const res = await send<{ matched_rows: number; unmatched_rows: number }>(
      `/price-templates/${templateId.value}/apply`, 'POST', { session_id: sessionId.value },
    )
    await load()
    const d = res.data
    templateNotice.value = `Тариф применён: ${rowsLabel(d.matched_rows)}`
      + (d.unmatched_rows > 0 ? `; ${d.unmatched_rows} строк(и) шаблона не найдены в этом зале.` : '.')
  } catch (e) {
    templateError.value = e instanceof Error ? e.message : String(e)
  } finally {
    templateBusy.value = false
  }
}

async function deleteTemplate(): Promise<void> {
  if (!templateId.value || templateBusy.value) return
  const current = templates.value.find((t) => t.id === templateId.value)
  if (!window.confirm(`Удалить тариф «${current?.name ?? templateId.value}»?`)) return
  templateBusy.value = true
  templateError.value = null
  templateNotice.value = null
  try {
    await send(`/price-templates/${templateId.value}`, 'DELETE')
    templateId.value = ''
    await loadTemplates()
    templateNotice.value = 'Тариф удалён.'
  } catch (e) {
    templateError.value = e instanceof Error ? e.message : String(e)
  } finally {
    templateBusy.value = false
  }
}

watch(() => route.params.id, () => { void load(); void loadTemplates() })
onMounted(() => { void load(); void loadTemplates() })
</script>

<template>
  <div class="mx-auto max-w-[860px]">
    <div class="mb-5">
      <button type="button" class="text-sm text-muted hover:text-content" @click="router.push('/admin/sessions')">← Сеансы</button>
      <h1 class="mt-1 text-2xl font-bold tracking-tight text-content">
        Цены на ряды<span v-if="session?.event?.title"> — {{ session.event.title }}</span>
      </h1>
      <p v-if="session" class="mt-1 text-sm text-muted">
        Сеанс #{{ session.id }} · {{ session.hall?.name ?? `Зал #${session.hall_id}` }} · статус: {{ session.status }}
      </p>
    </div>

    <div v-if="loadError" class="surface-card mb-4 border-rose-500/30 px-4 py-3 text-sm text-rose-400">{{ loadError }}</div>
    <div v-if="savedSummary" class="surface-card mb-4 border-mint-500/30 px-4 py-3 text-sm text-mint-400">{{ savedSummary }}</div>
    <div v-if="loading" class="surface-card px-4 py-6 text-center text-sm text-muted">Загрузка…</div>
    <div v-else-if="rows.length === 0" class="surface-card px-4 py-6 text-center text-sm text-muted">
      У сеанса нет инвентаря — сначала опубликуйте схему зала и создайте сеанс (места генерируются автоматически).
    </div>

    <form v-else class="surface-card space-y-3 p-5" @submit.prevent="apply">
      <div class="flex items-start justify-between gap-4">
        <span class="text-sm text-muted">
          Цены в рублях. Пустое поле — не менять. Холды и проданные билеты сохраняют свою цену.
          Места со своей ценой в схеме (VIP и др.) цена ряда НЕ меняет — они отмечены в строке ряда.
        </span>
        <button type="button" class="shrink-0 text-sm text-brand-500 hover:underline" @click="fillCurrent">Подставить текущие</button>
      </div>

      <div class="rounded-xl bg-surface-2/60 px-3.5 py-3">
        <NCheckbox v-model="sessionOnly" label="Только этот сеанс" description="Цены не записываются в сетку зала — будущие сеансы сохранят базовые цены схемы. Снимите, чтобы задать цены залу «на все даты»." />
      </div>

      <div class="space-y-3 rounded-xl bg-surface-2/60 px-3.5 py-3">
        <div class="text-sm font-medium text-content">Тарифный шаблон</div>
        <p class="text-xs text-muted">
          Сохраните текущие цены сеанса как именованный тариф и применяйте его к другим сеансам этого зала.
          Применение меняет цены только этого сеанса: сетка зала, холды и проданные места не затрагиваются.
        </p>
        <div class="flex flex-wrap items-end gap-2">
          <div class="min-w-[220px] flex-1">
            <NInput v-model="templateName" label="Название тарифа" placeholder="Например, Партер / Балкон / Галёрка" />
          </div>
          <NButton type="button" variant="secondary" :loading="templateBusy" @click="saveTemplate">
            Сохранить текущие цены
          </NButton>
        </div>
        <div v-if="templates.length > 0" class="flex flex-wrap items-end gap-2">
          <div class="min-w-[220px] flex-1">
            <NSelect v-model="templateId" label="Сохранённый тариф" :options="templateOptions" />
          </div>
          <NButton type="button" variant="accent" :loading="templateBusy" @click="applyTemplate">
            Применить тариф
          </NButton>
          <NButton type="button" variant="ghost" :loading="templateBusy" @click="deleteTemplate">
            Удалить
          </NButton>
        </div>
        <p v-if="templateError" class="text-xs text-rose-400">{{ templateError }}</p>
        <p v-if="templateNotice" class="text-xs text-mint-400">{{ templateNotice }}</p>
      </div>

      <!-- Копирование цен из другого сеанса этого же мероприятия. -->
      <div v-if="availableSessions.length > 0" class="space-y-2 rounded-xl bg-surface-2/60 px-3.5 py-3">
        <div class="text-sm font-medium text-content">Копировать цены из другого сеанса</div>
        <div class="flex flex-wrap items-end gap-2">
          <div class="min-w-[220px] flex-1">
            <NSelect v-model="copySourceSessionId" label="Исходный сеанс" :options="availableSessions.map((s) => ({ value: String(s.id), label: `#${s.id} · ${s.starts_at}${s.hall?.name ? ' · ' + s.hall.name : ''}` }))" />
          </div>
          <NButton type="button" variant="secondary" :loading="copyingPrices" @click="copyPricesFromSession">
            Скопировать цены
          </NButton>
        </div>
        <p v-if="copyError" class="text-xs text-rose-400">{{ copyError }}</p>
        <p v-if="copyNotice" class="text-xs text-mint-400">{{ copyNotice }}</p>
      </div>

      <!-- Визуальный редактор цен: карта зала, выделение рядов, массовое назначение. -->
      <div v-if="seatItems.length > 0 || standingItems.length > 0" class="rounded-xl bg-surface-2/60 p-3">
        <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
          <span class="text-sm font-medium text-content">Карта зала</span>
          <div class="flex flex-wrap gap-2 text-xs text-muted">
            <button type="button" class="text-brand-500 hover:underline" @click="selectAllRows">Выделить все ряды</button>
            <button type="button" class="text-brand-500 hover:underline" @click="clearSelection">Снять выделение</button>
          </div>
        </div>
        <div class="relative overflow-hidden rounded-lg border border-line bg-surface">
          <svg :viewBox="visualViewBox" class="block h-[360px] w-full select-none" role="img" aria-label="Схема зала с ценами">
            <circle
              v-for="s in seatItems"
              :key="s.id"
              :cx="Number(s.seat?.x ?? 0)"
              :cy="Number(s.seat?.y ?? 0)"
              r="6"
              :fill="seatColor(s)"
              :stroke="selectedRows.has(seatRowKey(s)) ? '#ffffff' : 'transparent'"
              stroke-width="2"
              class="cursor-pointer"
              @click="toggleRowSelection(seatRowKey(s))"
            />
            <!-- Стоячие зоны -->
            <rect
              v-for="z in inventory.filter(i => i.type === 'standing')"
              :key="`z-${z.id}`"
              :x="standingZonePos(z).x - 30"
              :y="standingZonePos(z).y - 15"
              width="60"
              height="30"
              rx="6"
              :fill="seatColor(z as any)"
              :stroke="selectedRows.has(`z${Number(z.standing_zone_id ?? 0)}`) ? '#ffffff' : 'transparent'"
              stroke-width="2"
              class="cursor-pointer"
              @click="toggleRowSelection(`z${Number(z.standing_zone_id ?? 0)}`)"
            />
          </svg>
        </div>
        <div class="mt-2 flex flex-wrap gap-2 text-xs">
          <span v-for="l in legendPrices" :key="l.price" class="flex items-center gap-1.5">
            <i class="inline-block size-2.5 rounded-full" :style="{ backgroundColor: l.color }" />
            {{ money(l.price) }} · {{ l.count }}
          </span>
        </div>
        <div class="mt-3 flex flex-wrap items-end gap-3">
          <div class="flex-1 min-w-[160px]">
            <NInput v-model="bulkPriceRub" label="Цена для выделенных, ₽" type="number" min="0" step="0.01" placeholder="0" />
          </div>
          <NButton type="button" variant="accent" :loading="saving" :disabled="selectedRows.size === 0" @click="applySelected">
            Применить к выделенным{{ selectedRows.size ? ` (${selectedRows.size})` : '' }}
          </NButton>
        </div>
        <div v-if="visualError" class="mt-2 rounded-lg border border-rose-500/30 bg-rose-500/10 px-3 py-2 text-sm text-rose-400">{{ visualError }}</div>
        <div class="mt-2 text-xs text-muted">
          Выручка при текущих ценах: {{ money(estimatedRevenueMinor) }} · мин. цена: {{ money(globalMinPrice) }} · макс. цена: {{ money(globalMaxPrice) }} · выделено рядов: {{ selectedRows.size }}
        </div>
      </div>

      <div
        v-for="r in rows"
        :key="`${r.kind}-${r.id}`"
        class="grid grid-cols-[1fr_auto] items-end gap-3 rounded-xl bg-surface-2/60 px-3.5 py-3"
      >
        <div>
          <div class="text-sm font-medium text-content">
            {{ r.label }}
            <span class="ml-1 text-xs text-subtle">({{ r.kind === 'standing' ? 'стоячая зона' : seatsLabel(r.seatsCount) }})</span>
          </div>
          <div class="text-xs text-muted tabular-nums">
            сейчас:
            <template v-if="r.mixed">{{ money(r.minMinor) }} — {{ money(r.maxMinor) }}</template>
            <template v-else>{{ money(r.currentMinor) }}</template>
            <!-- `amber` — дефолтная палитра Tailwind: рисуется, но обходит
                 семантику проекта, где «внимание» — это `sun`. -->
            <span v-if="r.mixed" class="ml-1 text-sun-500">разные цены</span>
            <span v-if="r.individualCount" class="ml-1 text-subtle">
              · {{ plural(r.individualCount, 'место со своей ценой', 'места со своей ценой', 'мест со своей ценой') }} — не изменится
            </span>
          </div>
        </div>
        <NInput v-model="r.priceRub" label="Новая цена, ₽" type="number" min="0" step="0.01" placeholder="не менять" class="w-40" />
      </div>

      <div v-if="saveError" class="rounded-lg border border-rose-500/30 bg-rose-500/10 px-3 py-2 text-sm text-rose-400">{{ saveError }}</div>

      <div class="flex justify-end gap-2 border-t border-line pt-4">
        <NButton variant="secondary" @click="router.push('/admin/sessions')">Отмена</NButton>
        <NButton type="submit" variant="accent" :loading="saving" :disabled="changedCount === 0">
          Применить{{ changedCount ? ` (${changedCount})` : '' }}
        </NButton>
      </div>
    </form>
  </div>
</template>
