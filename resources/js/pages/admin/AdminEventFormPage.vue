<script setup lang="ts">
/**
 * Форма мероприятия (админка) — удобное создание/редактирование события.
 *
 * Секции: Основное · Афиша (drag&drop-загрузка файла ИЛИ URL, живое превью) ·
 * Дополнительные фото и видео · Сеансы (площадка, зал, дата) · Шаблон билета ·
 * Описание · SEO.
 * Создание: POST /api/v1/events (multipart при выбранном файле), обновление:
 * PATCH /api/v1/events/{id}. Ошибки валидации API (error.details.fields)
 * привязываются к конкретным полям формы.
 *
 * ПРО ДАТУ, ВРЕМЯ И ПЛОЩАДКУ. Их здесь нет и не может быть как полей карточки:
 * в таблице `events` таких колонок не существует, а `venue_id`, `hall_id` и
 * `starts_at` — NOT NULL в `sessions`. Одно мероприятие идёт несколько дней в
 * разных залах, и «дата мероприятия» без сеанса не определена. Поэтому форма не
 * притворяется, что хранит дату, а даёт создать сеанс на месте — секция
 * «Сеансы». Раньше отсюда вела только кнопка «К сеансам →» на другой экран, и
 * администратор не находил ответа на «где и когда» вообще.
 *
 * ПРО СТАТУС. Здесь его больше НЕЛЬЗЯ выбрать. Раньше в форме стоял
 * `<select>` со статусами, и на обновлении он ничего не делал:
 * `UpdateEventRequest` вырезает `status` из payload, потому что смена состояния
 * — не правка атрибута, а переход с проверками (`EventPublicationPolicy`:
 * без сеансов публиковать нельзя, с продажами отменять нельзя). Поле, которое
 * молча ничего не сохраняет, хуже отсутствующего — администратор выбирал
 * «Опубликовано», видел успех и оставался с черновиком. Теперь статус показан
 * как есть, а меняется кнопками, которые зовут `POST /events/{id}/publish` и
 * `/cancel` и показывают ответ политики.
 */
import { computed, ref, watch, onMounted } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import NButton from '@/components/ui/NButton.vue'
import NInput from '@/components/ui/NInput.vue'
import NSelect from '@/components/ui/NSelect.vue'
import NStatusBadge from '@/components/ui/NStatusBadge.vue'
import SessionFormModal from '@/components/admin/SessionFormModal.vue'
import EventGallerySection from '@/components/admin/EventGallerySection.vue'
import MediaPicker from '@/components/admin/MediaPicker.vue'
import { useUiStore } from '@/stores/ui'
import AdminSessionPricesPage from '@/pages/admin/AdminSessionPricesPage.vue'
import DuplicateEventModal from '@/components/admin/DuplicateEventModal.vue'

import { ApiError, BASE_URL, buyerHeaders, get, request, send, upload } from '@/lib/api'
import { storageSrc } from '@/lib/mediaLibrary'
import { dateFull, time, formatDateTimeLong, humanSize } from '@/lib/format'
import {
  buildSessionPayload,
  emptySessionForm,
  type SessionFormState,
  type SessionRecord,
} from '@/lib/sessionForm'
import type { MediaAsset } from '@/lib/mediaLibrary'

const route = useRoute()
const router = useRouter()
const ui = useUiStore()

/* ── Черновик: автосохранение и восстановление ──────────────────────────── */
const DRAFT_KEY = 'nabilet:event-form-draft'
function saveDraft(): void {
  if (isEdit.value) return
  try {
    localStorage.setItem(DRAFT_KEY, JSON.stringify({ form: form.value, sessionDraft: sessionDraft.value, createSessionEnabled: createSessionEnabled.value, savedAt: Date.now() }))
  } catch {
    // ignore
  }
}
function restoreDraft(): void {
  if (isEdit.value) return
  try {
    const raw = localStorage.getItem(DRAFT_KEY)
    if (!raw) return
    const parsed = JSON.parse(raw) as { form?: typeof form.value; sessionDraft?: SessionFormState; createSessionEnabled?: boolean }
    if (parsed.form) form.value = { ...form.value, ...parsed.form }
    if (parsed.sessionDraft) sessionDraft.value = { ...sessionDraft.value, ...parsed.sessionDraft }
    if (typeof parsed.createSessionEnabled === 'boolean') createSessionEnabled.value = parsed.createSessionEnabled
  } catch {
    // ignore
  }
}
function clearDraft(): void {
  try { localStorage.removeItem(DRAFT_KEY) } catch { /* ignore */ }
}

const duplicateOpen = ref(false)
const createdEventId = ref<number | null>(null)
const createdSessionId = ref<number | null>(null)
const created = ref(false)
const isEdit = computed(() => route.params.id !== undefined && !Number.isNaN(Number(route.params.id)))
const eventId = computed(() => (isEdit.value ? Number(route.params.id) : createdEventId.value))


/** Шаг мастера хранится в query (?step=N): F5 возвращает на тот же шаг. */
function readStepFromRoute(): number {
  const raw = Number(route.query.step)
  return Number.isInteger(raw) && raw >= 1 && raw <= 5 ? raw : 1
}
const step = ref(readStepFromRoute())

const loading = ref(false)
const saving = ref(false)
const error = ref<string | null>(null)
const fieldErrors = ref<Record<string, string>>({})
/** updated_at версии с сервера — для оптимистичной блокировки при сохранении. */
const serverUpdatedAt = ref<string | null>(null)
const savedSnapshot = ref('')
const saveState = ref<'idle' | 'saving' | 'saved' | 'error'>('idle')
/** Конфликт версий: автосохранение остановлено до перезагрузки. */
const autosaveBlocked = ref(false)
let autosaveTimer: ReturnType<typeof setTimeout> | null = null
const downloadingPdf = ref(false)

const form = ref({
  title: '',
  slug: '',
  description: '',
  short_description: '',
  status: 'draft',
  poster: '',
  age_limit: '',
  duration_minutes: '',
  seo_title: '',
  seo_description: '',
  // '' — без явного выбора: сервер при создании назначит макет по умолчанию,
  // при правке сбросит назначение (`ticket_template_id = NULL`, сработает фолбэк резолвера).
  ticket_template_id: '',
})

/* ── Черновик сеанса для режима создания (дефолт 1:1 = концерт + сеанс сразу) ──
 * Концерт обычно однократен: одна дата, одна площадка, один зал. Поэтому сеанс
 * создаём прямо из формы создания мероприятия, вместе с ним — один экран, один
 * клик. Справочники площадок/залов нужны только для этого блока.
 */
interface VenueOption {
  id: number
  name: string
}
interface HallOption {
  id: number
  name: string
  venue_id?: number | null
  public_id?: string
}

const venues = ref<VenueOption[]>([])
const halls = ref<HallOption[]>([])
/** На создании сеанс создаётся вместе с мероприятием — 1:1 дефолт. */
const createSessionEnabled = ref(true)
const sessionDraft = ref<SessionFormState>(emptySessionForm({ status: 'scheduled' }))
const sessionFormError = ref<string | null>(null)

/* ── Факты, которые форма не редактирует ────────────────────────────────────
 * Читаются с сервера и показываются как есть. Держать их в `form` нельзя:
 * `fillFields()` отправляет всё, что лежит в `form`, обратно на сервер, и
 * `published_at` уехал бы в PATCH как поле, которое клиент не имеет права
 * назначать (публикация проставляет момент сама — см. EventPublicationService).
 */
const publishedAt = ref<string | null>(null)
const eventTimezone = ref<string | null>(null)
const sessionCount = ref<number | null>(null)

/* ── Публикация ─────────────────────────────────────────────────────────── */
const publishing = ref(false)
const cancelling = ref(false)
const actionNotice = ref<{ tone: 'mint' | 'sun' | 'rose'; text: string } | null>(null)

/** Продажи: готовность и управление. */
const salesReadiness = ref<{
  ready: boolean
  checks: Record<string, boolean>
  labels?: Record<string, string>
  steps?: Record<string, number>
  messages?: Record<string, string>
  unpriced_items: number
} | null>(null)
const salesLoading = ref(false)
const launching = ref(false)
const stopping = ref(false)
const resuming = ref(false)
const scheduledAt = ref('')

/* ── Шаблоны билетов ────────────────────────────────────────────────────────
 * `ticket_templates` — модуль Tickets; список нужен, чтобы выбрать макет в
 * форме. Ошибка загрузки НЕ блокирует сохранение карточки: сервер при
 * создании сам назначит макет по умолчанию (`EventController::store`), а
 * явный выбор здесь — переопределение.
 */
interface TemplateOption {
  id: number
  name: string
  active: boolean
}

const templates = ref<TemplateOption[]>([])
const templatesLoading = ref(false)
const templatesError = ref<string | null>(null)

/* ── Афиша: файл + URL + превью ─────────────────────────────────────────── */
const posterFile = ref<File | null>(null)
const posterPreview = ref<string>('')          // локальный object-URL выбранного файла
const dragOver = ref(false)
const fileInput = ref<HTMLInputElement | null>(null)
const posterError = ref<string | null>(null)

// Медиатека: выбор афиши из уже загруженных файлов (модалка в стиле WordPress).
// Раньше афишу вне загрузки с компьютера задавали вставкой URL в текстовое поле.
const mediaOpen = ref(false)

const POSTER_MAX_BYTES = 5 * 1024 * 1024
const POSTER_TYPES = ['image/jpeg', 'image/png', 'image/webp']

function setPosterFile(file: File | null): void {
  posterError.value = null
  if (posterPreview.value) {
    URL.revokeObjectURL(posterPreview.value)
    posterPreview.value = ''
  }
  posterFile.value = null
  if (!file) return

  if (!POSTER_TYPES.includes(file.type)) {
    posterError.value = 'Поддерживаются только jpg, png и webp.'
    return
  }
  if (file.size > POSTER_MAX_BYTES) {
    posterError.value = `Файл ${humanSize(file.size)} превышает лимит 5 МБ.`
    return
  }
  posterFile.value = file
  posterPreview.value = URL.createObjectURL(file)
}

function onPosterInputChange(e: Event): void {
  const input = e.target as HTMLInputElement
  setPosterFile(input.files && input.files[0] ? input.files[0] : null)
}

function onDrop(e: DragEvent): void {
  dragOver.value = false
  const file = e.dataTransfer?.files?.[0] ?? null
  setPosterFile(file)
  if (fileInput.value) fileInput.value.value = ''
}

function clearPoster(): void {
  setPosterFile(null)
  form.value.poster = ''
  posterError.value = null
  if (fileInput.value) fileInput.value.value = ''
}

/**
 * Афиша выбрана из медиатеки.
 *
 * В `events.poster` исторически хранится абсолютный URL (так же поступает
 * серверная загрузка файла), а правило валидации требует `url`. Поэтому
 * относительный адрес медиатеки приводим к абсолютному от текущего origin.
 */
function onSelectPoster(asset: MediaAsset): void {
  setPosterFile(null)
  try {
    form.value.poster = new URL(asset.url, window.location.origin).href
  } catch {
    form.value.poster = asset.url
  }
  posterError.value = null
}

/** Что показывать в превью: выбранный файл важнее сохранённого URL. */
/** Хранимый URL — абсолютный от APP_URL, а админка может быть открыта с
 * другого хоста (локально): собственный /storage/... показываем same-origin,
 * иначе превью «сломано» при живом файле (см. storageSrc). */
const posterShown = computed(() => posterPreview.value || storageSrc(form.value.poster))

/* ── Slug-автогенерация ─────────────────────────────────────────────────── */
const slugTouched = ref(false)

/**
 * Транслитерация кириллицы в латиницу.
 *
 * slug — часть публичного URL, и кириллица в нём превращается в процентную
 * «кракозябру» (`/%D0%BA%D0%BE%D0%BD…`), ломает читаемость ссылки и внешние
 * превью. Поэтому переводим буквы ДО очистки от недопустимых символов.
 */
const TRANSLIT: Record<string, string> = {
  а: 'a', б: 'b', в: 'v', г: 'g', д: 'd', е: 'e', ё: 'e', ж: 'zh', з: 'z',
  и: 'i', й: 'y', к: 'k', л: 'l', м: 'm', н: 'n', о: 'o', п: 'p', р: 'r',
  с: 's', т: 't', у: 'u', ф: 'f', х: 'h', ц: 'ts', ч: 'ch', ш: 'sh',
  щ: 'sch', ъ: '', ы: 'y', ь: '', э: 'e', ю: 'yu', я: 'ya',
}

function makeSlug(title: string): string {
  const translit = title
    .toLowerCase()
    .split('')
    .map((ch) => TRANSLIT[ch] ?? ch)
    .join('')

  return translit
    .trim()
    .replace(/[^a-z0-9\s-]/g, '')
    .replace(/[\s_]+/g, '-')
    .replace(/-+/g, '-')
    .replace(/^-|-$/g, '')
}

watch(
  () => form.value.title,
  (title) => {
    if (!slugTouched.value) form.value.slug = makeSlug(title)
  },
)

function regenerateSlug(): void {
  form.value.slug = makeSlug(form.value.title)
}

/* ── Счётчики символов ──────────────────────────────────────────────────── */
function len(v: string): number {
  return v.trim().length
}

/* ── Загрузка/сброс ─────────────────────────────────────────────────────── */
function resetForm(e: Record<string, unknown>): void {
  form.value = {
    title: String(e.title ?? ''),
    slug: String(e.slug ?? ''),
    description: String(e.description ?? ''),
    short_description: String(e.short_description ?? ''),
    status: String(e.status ?? 'draft'),
    // FIX: API отдаёт поле `poster` (колонка БД), а форма читала image_url —
    // после сохранения превью афиши терялось.
    poster: String(e.poster ?? e.image_url ?? ''),
    age_limit: String(e.age_limit ?? ''),
    duration_minutes: e.duration_minutes != null ? String(e.duration_minutes) : '',
    seo_title: String(e.seo_title ?? ''),
    seo_description: String(e.seo_description ?? ''),
    // `null` от сервера — это «стандартный вид билета», а не «неизвестно»:
    // в `<select>` ему соответствует пустая строка.
    ticket_template_id: e.ticket_template_id != null ? String(e.ticket_template_id) : '',
  }
  slugTouched.value = Boolean(form.value.slug)
  applyServerFacts(e)
}

/**
 * Обновить нередактируемые факты.
 *
 * `sessions` приходит только от `GET /events/{id}` (`whenLoaded`). Ответы
 * `publish`/`cancel` отдают `EventResource` от `fresh()` без загруженных связей,
 * поэтому отсутствие ключа означает «неизвестно», а не «ноль» — иначе счётчик
 * сеансов обнулялся бы сразу после публикации, ровно в тот момент, когда он
 * подтверждает, что публикация была осмысленной.
 */
function applyServerFacts(e: Record<string, unknown>): void {
  publishedAt.value = e.published_at != null ? String(e.published_at) : null
  // Публикация/отмена меняют updated_at на сервере; без обновления здесь
  // автосейв отправит устаревший expected_updated_at и получит 409.
  if (e.updated_at != null) serverUpdatedAt.value = String(e.updated_at)
  if (Array.isArray(e.sessions)) sessionCount.value = e.sessions.length
}

/**
 * Список макетов билетов для выбора.
 *
 * Отдельный запрос, а не часть `GET /events/{id}`: справочник нужен и на
 * создании, где события ещё нет. Ошибка здесь не мешает сохранить карточку —
 * поэтому она попадает в `templatesError`, а не в общий `error`.
 */
async function loadTemplates(): Promise<void> {
  templatesLoading.value = true
  templatesError.value = null
  try {
    const res = await get<TemplateOption[]>('/ticket-templates')
    const payload = (res as unknown as { data?: unknown }).data ?? res
    const list = Array.isArray(payload) ? payload : ((payload as { data?: TemplateOption[] }).data ?? [])
    templates.value = list as TemplateOption[]
    // Новое мероприятие стартует с макета по умолчанию (первый активный) —
    // сервер сделает то же при сохранении, но администратор должен ВИДЕТЬ,
    // что будет назначено, а не пустой выбор. Тронутое вручную не перезаписываем.
    if (!isEdit.value && !form.value.ticket_template_id) {
      const firstActive = templates.value.find((t) => t.active)
      if (firstActive) form.value.ticket_template_id = String(firstActive.id)
    }
  } catch (err) {
    templates.value = []
    templatesError.value = err instanceof Error ? err.message : String(err)
  } finally {
    templatesLoading.value = false
  }
}

/* ── Свой макет для мероприятия ───────────────────────────────────────────
 * Дубликат текущего (или первого активного) макета с привязкой к событию:
 * дальше его правят в конструкторе (типографика, фон), исходник при этом не
 * меняется — им продолжают пользоваться другие мероприятия.
 */
const duplicatingTemplate = ref(false)
const duplicateError = ref<string | null>(null)

async function duplicateTemplateForEvent(): Promise<void> {
  if (!isEdit.value || !eventId.value || duplicatingTemplate.value) return
  const sourceId = form.value.ticket_template_id || templates.value.find((t) => t.active)?.id
  if (!sourceId) return
  duplicatingTemplate.value = true
  duplicateError.value = null
  try {
    const res = await send<{ id: number }>(`/ticket-templates/${sourceId}/duplicate`, 'POST', {
      name: `${form.value.title.trim() || 'Мероприятие'} — билет`,
      event_id: eventId.value,
    })
    const saved = (res as unknown as { data?: { id: number } }).data ?? res
    const newId = (saved as { id: number }).id
    form.value.ticket_template_id = String(newId)
    await loadTemplates()
    ui.notify('mint', 'Макет создан', 'Откройте его в конструкторе и настройте оформление.')
    router.push(`/admin/ticket-templates?template=${newId}&return=${encodeURIComponent(route.fullPath)}`)
  } catch (err) {
    duplicateError.value = err instanceof Error ? err.message : String(err)
  } finally {
    duplicatingTemplate.value = false
  }
}

/* ── Сеансы: где и когда ────────────────────────────────────────────────────
 * Дата, время, площадка и зал живут в `sessions`, а не в `events`: в самой
 * таблице `events` таких колонок нет вообще, а в `sessions` они NOT NULL.
 * Значит, «назначить дату и площадку» — это всегда создание сеанса, и карточка
 * мероприятия обязана уметь это делать сама: без сеанса публикация отклоняется
 * (`NO_SESSIONS`), а покупателю нечего показать — ни даты, ни зала, ни цены.
 */
const sessions = ref<SessionRecord[]>([])
const sessionsLoading = ref(false)
const sessionsError = ref<string | null>(null)
const sessionModalOpen = ref(false)
const editingSession = ref<SessionRecord | null>(null)
/** Якорь для «настроить» в блоке готовности: не уводим со страницы. */
const sessionsSection = ref<HTMLElement | null>(null)

/**
 * Сеансы этого мероприятия.
 *
 * Счётчик готовности берётся ОТСЮДА, а не из `GET /events/{id}`: здесь приходит
 * весь список, и он же обновляется после создания сеанса. Ответ
 * `publish`/`cancel` отдаёт `EventResource` без загруженных связей, поэтому
 * опираться на него в счётчике нельзя.
 */
async function loadSessions(): Promise<void> {
  if (!isEdit.value) {
    sessions.value = []
    sessionCount.value = 0
    return
  }

  sessionsLoading.value = true
  sessionsError.value = null

  try {
    const res = await get<SessionRecord[]>(`/sessions?event_id=${eventId.value}&per_page=100`)
    // `/sessions` отдаёт пагинатор внутри `data`, а не плоский массив.
    const inner = res.data as unknown as { data?: SessionRecord[] } | SessionRecord[]
    sessions.value = Array.isArray(inner) ? inner : (inner.data ?? [])
    sessionCount.value = sessions.value.length
    if (createdSessionId.value === null && sessions.value.length > 0) {
      createdSessionId.value = sessions.value[0].id
    }
  } catch (err) {
    sessionsError.value = err instanceof Error ? err.message : String(err)
  } finally {
    sessionsLoading.value = false
  }
}

function openNewSession(): void {
  editingSession.value = null
  sessionModalOpen.value = true
}

function openEditSession(session: SessionRecord): void {
  editingSession.value = session
  sessionModalOpen.value = true
}

/**
 * После сохранения сеанса — обновить список и снять прошлый вердикт политики.
 * Вердикт снимается потому, что он относился к прошлому состоянию: «нет сеансов»
 * после создания сеанса уже неправда, и оставлять это сообщение на экране значит
 * утверждать то, чего больше нет.
 */
async function onSessionSaved(): Promise<void> {
  actionNotice.value = null
  await loadSessions()
  await loadSalesReadiness()
}

/** Площадка сеанса — по названию: администратор читает имена, а не id. */
function venueNameOf(session: SessionRecord): string {
  return session.venue?.name ?? '—'
}

/** Показать секцию сеансов вместо перехода на другой экран. */
function scrollToSessions(): void {
  sessionsSection.value?.scrollIntoView({ behavior: 'smooth', block: 'start' })
}

/* ── Встроенный сеанс при создании (дефолт 1:1) ────────────────────────────
 * Концерт обычно однократен: одна дата, одна площадка, один зал. Поэтому сеанс
 * создаём прямо из формы создания мероприятия вместе с ним — один экран, один
 * клик. Справочники площадок/залов грузим параллельно с прочим.
 */
/**
 * Второй экземпляр того же списка. В `SessionFormModal` лежала побайтово
 * одинаковая копия — включая `held`, которого у сеанса не существует. Две
 * копии одного словаря означают, что исправлять пришлось бы обе, и вторую
 * обязательно забыли бы. Список — из `statusOptions('session')`.
 */

/** Мероприятие уже создано, а сеанс — нет: храним id для ссылки на карточку. */
const eventCreatedId = ref<number | null>(null)

function unwrapList<T>(payload: unknown): T[] {
  if (Array.isArray(payload)) return payload as T[]
  const inner = (payload as { data?: unknown } | null)?.data
  return Array.isArray(inner) ? (inner as T[]) : []
}

async function loadVenueHalls(): Promise<void> {
  try {
    const [venuesRes, hallsRes] = await Promise.all([
      get<unknown>('/venues?per_page=100'),
      get<unknown>('/halls?per_page=100'),
    ])
    venues.value = unwrapList<VenueOption>((venuesRes as { data: unknown }).data)
    halls.value = unwrapList<HallOption>((hallsRes as { data: unknown }).data)
  } catch {
    venues.value = []
    halls.value = []
  }
}

const venueOptions = computed<Array<{ value: string; label: string }>>(() => [
  { value: '', label: '— выберите площадку —' },
  ...venues.value.map((v) => ({ value: String(v.id), label: v.name })),
])

const hallOptions = computed<Array<{ value: string; label: string }>>(() => {
  const venueId = sessionDraft.value.venue_id
  const list = venueId ? halls.value.filter((h) => String(h.venue_id ?? '') === venueId) : []
  if (!venueId) return [{ value: '', label: '— сначала выберите площадку —' }]
  if (list.length === 0) return [{ value: '', label: '— у этой площадки нет залов —' }]
  return [
    { value: '', label: '— выберите зал —' },
    ...list.map((h) => ({ value: String(h.id), label: h.name })),
  ]
})

const venueHasNoHalls = computed(
  () => sessionDraft.value.venue_id !== '' && hallOptions.value.length === 1,
)

function onVenueChangeDraft(): void {
  // Зал принадлежит площадке — при её смене зал сбрасывается, чтобы не уйти
  // на сервер с несогласованной парой «площадка + зал».
  sessionDraft.value.hall_id = ''
  sessionDraft.value.schema_version_id = ''
}

/**
 * Создать сеанс для только что сохранённого мероприятия.
 *
 * Сеанс несёт площадку, зал и дату — их нет в `events`. Бэкенд сам доберёт
 * площадку из зала и схему зала, если их не прислать, но мы шлём явно, чтобы
 * проверка пары «площадка + зал» сработала на осмысленном значении, а не на
 * выведенном.
 */
async function load(): Promise<void> {
  setPosterFile(null)
  fieldErrors.value = {}
  actionNotice.value = null
  step.value = readStepFromRoute()
  // Справочник шаблонов нужен обеим веткам, поэтому грузится параллельно и
  // не блокирует показ формы: `templatesLoading` рисует состояние в самом поле.
  void loadTemplates()
  void loadVenueHalls()
  // Сеансы — тоже параллельно: они нужны и для списка «где и когда», и для
  // счётчика готовности, но форма не должна их ждать.
  void loadSessions()

  if (!isEdit.value) {
    error.value = null
    resetForm({ status: 'draft' })
    // У нового мероприятия сеансов нет по определению. Явно, а не «оставить
    // как было»: переход из карточки существующего события в «Новое» не должен
    // показывать чужие два сеанса.
    sessionCount.value = 0
    // Сброс встроенного сеанса (дефолт 1:1): новый черновик, чекбокс вкл,
    // прошлые ошибки и «уже создано» — чисто, чтобы повторное открытие формы
    // не показывало старый сеанс или мёртвую ссылку на прошлое событие.
    eventCreatedId.value = null
    sessionFormError.value = null
    createSessionEnabled.value = true
    sessionDraft.value = emptySessionForm({ status: 'scheduled' })
    loading.value = false
    return
  }
  loading.value = true
  error.value = null
  try {
    // GET /events/{id} отдаёт { data: {...} }; get<D>() типизирован как
    // Promise<{ data: D; meta? }>, поэтому D — сам объект события.
    const res = await get<Record<string, unknown>>(`/events/${eventId.value}`)
    resetForm(res.data)
    eventTimezone.value = res.data.timezone != null ? String(res.data.timezone) : null
    serverUpdatedAt.value = res.data.updated_at != null ? String(res.data.updated_at) : null
    savedSnapshot.value = snapshotForm()
    created.value = true
    const primaryId = Number(res.data.primary_session_id ?? 0)
    if (primaryId > 0) createdSessionId.value = primaryId
    if (step.value === 5) void loadSalesReadiness()
  } catch (err) {
    error.value = err instanceof Error ? err.message : String(err)
  } finally {
    loading.value = false
  }
}

watch(
  () => route.params.id,
  () => load(),
)

watch(
  () => route.query.step,
  () => {
    step.value = readStepFromRoute()
    if (step.value === 5 && eventId.value) void loadSalesReadiness()
  },
)

onMounted(() => {
  load()
  if (!isEdit.value) restoreDraft()
})

watch([form, sessionDraft, createSessionEnabled], saveDraft, { deep: true })

function snapshotForm(): string {
  return JSON.stringify(form.value)
}

function scheduleAutosave(): void {
  if (!eventId.value || autosaveBlocked.value || !savedSnapshot.value) return
  if (savedSnapshot.value === snapshotForm()) return
  if (autosaveTimer) clearTimeout(autosaveTimer)
  autosaveTimer = setTimeout(() => { void save(false, true) }, 1500)
}

watch(form, () => {
  if (loading.value) return
  scheduleAutosave()
}, { deep: true })

/* ── Шаги мастера ───────────────────────────────────────────────────────── */
function showStep(n: number): boolean {
  return step.value === n
}

function goToStep(n: number): void {
  const target = Math.min(5, Math.max(1, n))
  step.value = target
  if (route.query.step !== String(target)) {
    void router.replace({ query: { ...route.query, step: String(target) } })
  }
  if (target === 5 && eventId.value) void loadSalesReadiness()
}

const selectedHallPublicId = computed<string | null>(() => {
  const hall = halls.value.find((h) => String(h.id) === sessionDraft.value.hall_id)
  return hall?.public_id ? String(hall.public_id) : null
})

/** Есть ли у выбранного зала опубликованная схема. null — не проверяли/нет зала. */
const hallSchemaStatus = ref<'unknown' | 'published' | 'missing'>('unknown')
const hallSchemaChecking = ref(false)

async function checkHallSchema(publicId: string | null): Promise<void> {
  if (!publicId) {
    hallSchemaStatus.value = 'unknown'
    return
  }
  hallSchemaChecking.value = true
  try {
    await get<unknown>(`/halls/${publicId}/schema`)
    hallSchemaStatus.value = 'published'
  } catch {
    hallSchemaStatus.value = 'missing'
  } finally {
    hallSchemaChecking.value = false
  }
}

watch(selectedHallPublicId, (pid) => {
  void checkHallSchema(pid)
}, { immediate: true })

async function nextStep(): Promise<void> {
  if (saving.value) return
  if (!validate()) {
    error.value = 'Проверьте выделенные поля.'
    return
  }
  error.value = null
  if (!eventId.value) {
    const ok = await save(false)
    if (!ok) return
    clearDraft()
    ui.notify('mint', 'Черновик создан', 'Теперь выберите площадку, зал и дату сеанса.')
    await router.replace({ path: `/admin/events/${createdEventId.value}`, query: { step: '2' } })
    return
  }
  if (!(await save(false))) return
  goToStep(2)
}

async function createPrimarySession(): Promise<void> {
  if (!eventId.value || saving.value) return
  if (createdSessionId.value && sessions.value.length > 0) {
    goToStep(3)
    return
  }
  saving.value = true
  error.value = null
  sessionFormError.value = null
  try {
    if (!sessionDraft.value.venue_id) throw new Error('Выберите площадку.')
    if (!sessionDraft.value.hall_id) throw new Error('Выберите зал.')
    const session = buildSessionPayload(sessionDraft.value, { includeEvent: false })
    const payload: Record<string, unknown> = {
      venue_id: session.venue_id,
      starts_at: session.starts_at,
    }
    if (session.schema_version_id !== undefined) payload.schema_version_id = session.schema_version_id
    if (session.sales_start_at) payload.sales_start_at = session.sales_start_at
    if (session.sales_end_at) payload.sales_end_at = session.sales_end_at
    if (serverUpdatedAt.value) payload.expected_updated_at = serverUpdatedAt.value
    const res = await send<SavedEvent>(`/events/${eventId.value}`, 'PATCH', payload)
    const sid = Number(res.data?.primary_session_id ?? 0)
    if (!sid) throw new Error('Сервер не вернул основной сеанс мероприятия.')
    if (res.data.updated_at != null) serverUpdatedAt.value = String(res.data.updated_at)
    savedSnapshot.value = snapshotForm()
    createdSessionId.value = sid
    created.value = true
    sessionDraft.value = emptySessionForm({ status: 'scheduled' })
    clearDraft()
    await loadSessions()
    await loadSalesReadiness()
    ui.notify('mint', 'Сеанс создан', 'Назначьте цены и переходите к билету.')
    goToStep(3)
  } catch (err) {
    const msg = err instanceof Error ? err.message : String(err)
    sessionFormError.value = msg
    error.value = msg
    // Структурированная ошибка отсутствующей/неопубликованной схемы: показываем
    // предупреждение и ведём в конструктор, а не общее сообщение на английском.
    if (err instanceof ApiError && err.details && (err.details as Record<string, unknown>).schema_version_id) {
      hallSchemaStatus.value = 'missing'
    }
  } finally {
    saving.value = false
  }
}

/* ── Клиентская валидация ───────────────────────────────────────────────── */
function validate(): boolean {
  const errs: Record<string, string> = {}
  if (!form.value.title.trim()) errs.title = 'Укажите название мероприятия.'
  if (!form.value.slug.trim()) errs.slug = 'Slug обязателен — по нему строится адрес страницы.'
  else if (!/^[a-z0-9-]+$/.test(form.value.slug.trim())) errs.slug = 'Slug: только латиница, цифры и дефисы.'
  if (len(form.value.short_description) > 500) errs.short_description = 'Не больше 500 символов.'
  if (form.value.duration_minutes && (!/^\d+$/.test(form.value.duration_minutes) || Number(form.value.duration_minutes) < 1)) {
    errs.duration_minutes = 'Продолжительность — целое число минут (≥ 1).'
  }
  if (!posterFile.value && form.value.poster.trim()) {
    try {
      new URL(form.value.poster.trim())
    } catch {
      errs.poster = 'Ссылка на афишу должна быть полным URL (https://…).'
    }
  }
  fieldErrors.value = errs
  return Object.keys(errs).length === 0
}

/* ── Сохранение ─────────────────────────────────────────────────────────── */
interface SavedEvent {
  id: number
  primary_session_id?: number | null
  ticket_template_id?: number | null
  updated_at?: string | null
}

/** Текстовые поля формы → в FormData или JSON-объект одним проходом. */
function fillFields(set: (k: string, v: string | null) => void): void {
  set('title', form.value.title.trim())
  set('slug', form.value.slug.trim() || makeSlug(form.value.title))
  set('description', form.value.description.trim() || null)
  set('short_description', form.value.short_description.trim() || null)
  set('age_limit', form.value.age_limit.trim() || null)
  set('duration_minutes', form.value.duration_minutes || null)
  set('seo_title', form.value.seo_title.trim() || null)
  set('seo_description', form.value.seo_description.trim() || null)
  // `null` — «стандартный вид билета». Отправлять сюда `''` нельзя: правило
  // `integer|nullable` на пустую строку отвечает VALIDATION_ERROR, и карточка
  // переставала бы сохраняться у того, кто просто не выбирал макет.
  set('ticket_template_id', form.value.ticket_template_id || null)
  // `status` НЕ отправляется. На обновлении его вырезает `UpdateEventRequest`
  // (смена состояния — отдельный эндпоинт с политикой), на создании у него
  // больше нет правила, поэтому он всё равно не дойдёт до модели. Слать поле,
  // которое сервер гарантированно игнорирует, значит поддерживать иллюзию, что
  // `<select>` в форме что-то решает.
}

/**
 * Сохранить карточку.
 *
 * @param goToSessions после создания уйти к сеансам
 * @param notify       показать уведомление об успехе
 * @returns true, если запись действительно прошла — на это опирается
 *          `publishFlow()`, который иначе публиковал бы несохранённую карточку.
 */
async function save(notify = true, silent = false): Promise<boolean> {
  if (saving.value) return false
  if (autosaveBlocked.value && !silent) return false
  if (!silent) error.value = null
  if (!validate()) {
    if (!silent) error.value = 'Проверьте выделенные поля.'
    return false
  }
  saving.value = true
  saveState.value = 'saving'
  let savedId = 0
  try {
    const isUpdate = isEdit.value || created.value || eventId.value !== null
    const expected: Record<string, string> = {}
    if (isUpdate && serverUpdatedAt.value) expected.expected_updated_at = serverUpdatedAt.value
    let res: { data: SavedEvent }
    if (posterFile.value) {
      const fd = new FormData()
      fillFields((k, v) => {
        if (v !== null) fd.append(k, v)
      })
      for (const [k, v] of Object.entries(expected)) fd.append(k, v)
      fd.append('poster_file', posterFile.value, posterFile.value.name)
      res = isUpdate
        ? await upload<SavedEvent>(`/events/${eventId.value}`, fd, 'PATCH')
        : await upload<SavedEvent>('/events', fd, 'POST')
    } else {
      const payload: Record<string, string | null> = {}
      fillFields((k, v) => {
        payload[k] = v
      })
      payload.poster = form.value.poster.trim() || null
      Object.assign(payload, expected)
      res = isUpdate
        ? await send<SavedEvent>(`/events/${eventId.value}`, 'PATCH', payload)
        : await send<SavedEvent>('/events', 'POST', payload)
    }
    savedId = res.data.id
    createdEventId.value = savedId
    created.value = true
    if (res.data.updated_at != null) serverUpdatedAt.value = String(res.data.updated_at)
    if (res.data.ticket_template_id != null && !form.value.ticket_template_id) {
      form.value.ticket_template_id = String(res.data.ticket_template_id)
    }
    if (posterFile.value) {
      setPosterFile(null)
      if (fileInput.value) fileInput.value.value = ''
    }
    savedSnapshot.value = snapshotForm()
    saveState.value = 'saved'
    const title = form.value.title.trim()
    if (notify) ui.notify('mint', isUpdate ? 'Мероприятие обновлено' : 'Мероприятие создано', title)
    if (eventId.value) void loadSalesReadiness()
    return true
  } catch (err) {
    saveState.value = 'error'
    if (err instanceof ApiError && err.code === 'EVENT_CONFLICT') {
      autosaveBlocked.value = true
      error.value = err.message
      return false
    }
    if (!silent) {
      if (err instanceof ApiError && err.details) {
        const mapped: Record<string, string> = {}
        for (const [field, messages] of Object.entries(err.details)) {
          const key = field === 'poster_file' ? 'poster' : field.replace(/\..*$/, '')
          if (messages.length) mapped[key] = messages[0]
        }
        fieldErrors.value = mapped
        error.value = err.message || 'Сохранить не удалось — проверьте выделенные поля.'
      } else {
        fieldErrors.value = {}
        error.value = err instanceof Error ? err.message : String(err)
      }
    }
    return false
  } finally {
    saving.value = false
  }
}
/* ── Пробный PDF билета ─────────────────────────────────────────────────── */
async function downloadTrialPdf(): Promise<void> {
  const id = form.value.ticket_template_id || templates.value.find((t) => t.active)?.id
  if (!id || downloadingPdf.value) return
  downloadingPdf.value = true
  try {
    const res = await fetch(`${BASE_URL}/ticket-templates/${id}/preview?format=pdf`, {
      headers: buyerHeaders('application/pdf', '', 'staff'),
    })
    if (!res.ok) throw new Error(`Не удалось получить пробный PDF (${res.status}).`)
    const blob = await res.blob()
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = url
    a.download = `ticket-sample-${id}.pdf`
    document.body.appendChild(a)
    a.click()
    a.remove()
    setTimeout(() => URL.revokeObjectURL(url), 1000)
  } catch (err) {
    duplicateError.value = err instanceof Error ? err.message : String(err)
  } finally {
    downloadingPdf.value = false
  }
}

/* ── Готовность к продаже и переходы состояния ──────────────────────────── */

/** Макеты билетов для `<select>`: пустое значение — «стандартный вид». */
const templateOptions = computed<Array<{ value: string; label: string }>>(() => {
  const options = [{ value: '', label: 'Стандартный вид билета' }]
  for (const template of templates.value) {
    options.push({
      value: String(template.id),
      // Выключенный макет выбирать бессмысленно, но и прятать нельзя: он может
      // быть назначен событию прямо сейчас, и тогда `<select>` показал бы
      // пустое значение и «потерял» назначение при сохранении.
      label: template.active ? template.name : `${template.name} (выключен)`,
    })
  }
  return options
})

/** Выбранный макет, если он есть в списке — для строки готовности. */
const selectedTemplateName = computed<string | null>(() => {
  const id = form.value.ticket_template_id
  if (!id) return null
  return templates.value.find((t) => String(t.id) === id)?.name ?? null
})

const isPublished = computed(() => form.value.status === 'published')
const isCancelled = computed(() => form.value.status === 'cancelled')

/** Публиковать имеет смысл только сохранённое и неопубликованное. */
const canPublish = computed(() => (isEdit.value || created.value) && !isPublished.value && !isCancelled.value)
/** Отменять — сохранённое, ещё не отменённое. */
const canCancel = computed(() => (isEdit.value || created.value) && !isCancelled.value)

/**
 * Тексты отказов политики.
 *
 * Сообщения `EventPublicationPolicy` написаны по-английски и адресованы
 * разработчику («Event 12 has no sessions: publishing it would put up a page
 * with no date, no price and nothing to buy»). Показывать их администратору
 * нельзя, а решать по тексту нельзя тем более — поэтому ветвление идёт по
 * `error.code`, который политика и без того отдаёт (`strtoupper($verdict)`).
 */
const VERDICT_TEXT: Record<string, string> = {
  NO_SESSIONS:
    'Публикация отменена: у мероприятия нет ни одного сеанса. Пока нет сеанса, у страницы нет ни даты, ни цены, ни кнопки «Купить» — публиковать нечего. Создайте сеанс и вернитесь сюда.',
  EVENT_DELETED: 'Публикация отменена: мероприятие помечено удалённым. Сначала восстановите его.',
  PUBLISHED_WITHOUT_A_MOMENT:
    'Мероприятие опубликовано без даты публикации. Нажмите «Готова к продаже» ещё раз — дата проставится, и карта сайта получит корректный lastmod.',
  HAS_SOLD_UNITS:
    'Отмена запрещена: по мероприятию уже есть оплаченные заказы. Билеты нельзя аннулировать раньше, чем покупателям вернут деньги — сначала оформите возвраты.',
}

/**
 * Оформление ответа политики. Те же пары «фон/текст», что в `NToastHost`,
 * чтобы сообщение в форме и всплывающее уведомление читались как одно и то же.
 */
const NOTICE_CLASS: Record<'mint' | 'sun' | 'rose', string> = {
  mint: 'bg-mint-500/10 text-mint-400',
  sun: 'bg-sun-500/10 text-sun-400',
  rose: 'bg-rose-500/10 text-rose-400',
}

/**
 * Показать ответ политики на переход состояния.
 *
 * `no_change` — не ошибка и не «ничего не произошло»: политика сообщает, что
 * писать нечего, потому что состояние уже такое. Это важно показать, иначе
 * повторное нажатие выглядит как сломанная кнопка.
 */
function reportDecision(
  action: 'publish' | 'cancel',
  verdict: string,
  changed: boolean,
): void {
  if (verdict === 'no_change') {
    actionNotice.value = {
      tone: 'sun',
      text:
        action === 'publish'
          ? 'Мероприятие уже было опубликовано — повторной записи не потребовалось, дата публикации не переписана.'
          : 'Мероприятие уже отменено.',
    }
    return
  }

  if (verdict === 'scheduled') {
    actionNotice.value = {
      tone: 'sun',
      text: 'Мероприятие помечено опубликованным, но дата публикации в будущем — покупатели увидят кассу только с этой даты.',
    }
    return
  }

  actionNotice.value =
    action === 'publish'
      ? {
          tone: 'mint',
          text: changed
            ? 'Анонс опубликован: страница попала в афишу и в карту сайта. Запуск продаж — отдельная кнопка ниже.'
            : 'Мероприятие уже опубликовано.',
        }
      : { tone: 'mint', text: 'Мероприятие отменено.' }
}

/**
 * Перевести мероприятие в другое состояние.
 *
 * Глагол — `POST`, а не `PATCH`: это переход состояния, а не правка поля.
 * Ответ приходит с `meta.verdict` и `meta.changed`; отказ — 409 в конверте §66
 * с `error.code`, равным вердикту политики.
 */
async function changePublication(action: 'publish' | 'cancel'): Promise<void> {
  if (!(isEdit.value || created.value) || publishing.value || cancelling.value) return
  if (action === 'publish') publishing.value = true
  else cancelling.value = true
  actionNotice.value = null

  try {
    const res = await request<{
      data: Record<string, unknown>
      meta?: { verdict?: string; changed?: boolean }
    }>(`/events/${eventId.value}/${action}`, { method: 'POST' })

    const verdict = res.meta?.verdict ?? 'allowed'
    resetForm(res.data)
    applyServerFacts(res.data)
    // Отказ политики по «нет сеансов» — единственный случай, когда счётчик
    // сеансов заведомо известен, даже если `sessions` не пришёл.
    if (action === 'publish' && verdict === 'allowed') sessionCount.value = sessionCount.value ?? 0

    reportDecision(action, verdict, res.meta?.changed ?? false)

    if (verdict === 'allowed') {
      ui.notify(
        'mint',
        action === 'publish' ? 'Анонс опубликован' : 'Мероприятие отменено',
        form.value.title,
      )
    }
  } catch (err) {
    if (err instanceof ApiError && err.code && VERDICT_TEXT[err.code]) {
      actionNotice.value = { tone: 'rose', text: VERDICT_TEXT[err.code]! }
      if (err.code === 'NO_SESSIONS') sessionCount.value = 0
    } else if (err instanceof ApiError) {
      actionNotice.value = { tone: 'rose', text: err.message }
    } else {
      actionNotice.value = {
        tone: 'rose',
        text: err instanceof Error ? err.message : String(err),
      }
    }
  } finally {
    publishing.value = false
    cancelling.value = false
  }
}

/**
 * «Готова к продаже»: сначала сохранить карточку, потом публиковать.
 *
 * Публикация не требует сохранения — но администратор, поправивший название и
 * сразу нажавший «Готова к продаже», ожидает, что поправка уйдёт вместе с
 * публикацией. Без этого шага он увидел бы опубликованное событие со старым
 * названием и не понял бы, почему.
 */
async function publishFlow(): Promise<void> {
  if (publishing.value || saving.value) return
  // `notify = false`: одно действие — одно уведомление. Второе придёт от
  // `changePublication()` и будет про публикацию, а не про сохранение.
  if (!(await save(false))) return
  await changePublication('publish')
}

/** Отмена — необратимо для покупателя, поэтому подтверждение. */
async function cancelFlow(): Promise<void> {
  if (cancelling.value || saving.value) return
  if (!window.confirm('Отменить мероприятие? Покупатели перестанут видеть кассу. Действие затронет страницу события.')) {
    return
  }
  await changePublication('cancel')
}

/** Перейти к месту, где исправляется конкретная проверка готовности. */
function fixReadiness(key: string): void {
  if (key === 'payment_configured') {
    void router.push('/admin/payment-settings')
    return
  }
  if (key === 'ticket_template_active') {
    goToStep(4)
    return
  }
  if (['has_venue', 'has_sessions', 'has_sellable_sessions', 'has_published_schema', 'has_inventory'].includes(key)) {
    goToStep(2)
    return
  }
  if (['all_prices_positive', 'sales_window_valid'].includes(key)) {
    goToStep(3)
    return
  }
  goToStep(salesReadiness.value?.steps?.[key] ?? 1)
}

function readinessActionLabel(key: string): string {
  if (key === 'payment_configured') return 'Настроить платежи'
  if (key === 'ticket_template_active') return 'Выбрать макет'
  if (key === 'has_venue') return 'Указать площадку'
  return 'Исправить'
}

/** Загрузить готовность к продажам. */
async function loadSalesReadiness(): Promise<void> {
  if (!(isEdit.value || created.value) || !eventId.value) return
  salesLoading.value = true
  try {
    const res = await get<{
      ready: boolean
      checks: Record<string, boolean>
      labels?: Record<string, string>
      steps?: Record<string, number>
      messages?: Record<string, string>
      unpriced_items: number
    }>(`/events/${eventId.value}/sales-readiness`)
    salesReadiness.value = res.data
  } catch (e) {
    salesReadiness.value = null
    actionNotice.value = { tone: 'rose', text: e instanceof Error ? e.message : String(e) }
  } finally {
    salesLoading.value = false
  }
}

async function launchSales(): Promise<void> {
  if (!(isEdit.value || created.value) || !eventId.value || launching.value) return
  launching.value = true
  actionNotice.value = null
  try {
    const payload: Record<string, unknown> = {}
    if (scheduledAt.value) payload.scheduled_at = new Date(scheduledAt.value).toISOString()
    await send<{ data: Record<string, unknown> }>(`/events/${eventId.value}/sales/launch`, 'POST', payload)
    actionNotice.value = { tone: 'mint', text: scheduledAt.value ? 'Продажи запланированы.' : 'Продажи запущены.' }
    await loadSalesReadiness()
  } catch (e) {
    actionNotice.value = { tone: 'rose', text: e instanceof Error ? e.message : String(e) }
  } finally {
    launching.value = false
  }
}

async function stopSales(): Promise<void> {
  if (!(isEdit.value || created.value) || !eventId.value || stopping.value) return
  stopping.value = true
  actionNotice.value = null
  try {
    await send(`/events/${eventId.value}/sales/stop`, 'POST', {})
    actionNotice.value = { tone: 'sun', text: 'Продажи остановлены.' }
    await loadSalesReadiness()
  } catch (e) {
    actionNotice.value = { tone: 'rose', text: e instanceof Error ? e.message : String(e) }
  } finally {
    stopping.value = false
  }
}

async function resumeSales(): Promise<void> {
  if (!(isEdit.value || created.value) || !eventId.value || resuming.value) return
  resuming.value = true
  actionNotice.value = null
  try {
    await send(`/events/${eventId.value}/sales/resume`, 'POST', {})
    actionNotice.value = { tone: 'mint', text: 'Продажи возобновлены.' }
    await loadSalesReadiness()
  } catch (e) {
    actionNotice.value = { tone: 'rose', text: e instanceof Error ? e.message : String(e) }
  } finally {
    resuming.value = false
  }
}

/** Дата публикации в читаемом виде — единственный владелец: lib/format.ts. */
const publishedAtText = computed<string | null>(() => {
  if (!publishedAt.value) return null
  return formatDateTimeLong(publishedAt.value)
})
</script>

<template>
  <div class="mx-auto max-w-[860px]">
    <div class="mb-5">
      <div class="flex items-start justify-between gap-3">
        <div>
          <button type="button" class="text-sm text-muted hover:text-content" @click="router.push('/admin/events')">← Мероприятия</button>
          <h1 class="mt-1 text-2xl font-bold tracking-tight text-content">{{ isEdit ? 'Редактировать мероприятие' : 'Новое мероприятие' }}</h1>
        </div>
        <NButton v-if="isEdit && eventId" variant="secondary" @click="duplicateOpen = true">Дублировать</NButton>
      </div>
      <p v-if="!isEdit" class="mt-1 text-sm text-muted">
        Заполните карточку и сразу укажите площадку, зал и дату сеанса — концерт создастся одним кликом, сеанс появится автоматически.
      </p>
    </div>

    <div v-if="error" class="surface-card mb-4 border-rose-500/30 px-4 py-3 text-sm text-rose-400">{{ error }}</div>
    <div v-if="loading" class="surface-card px-4 py-6 text-center text-sm text-muted">Загрузка…</div>

    <!-- Мастер создания мероприятия: пять шагов. Шаги 3–5 выполняются после
         сохранения карточки (цены на сеансе, билет, публикация и продажи). -->
    <div class="mb-6 flex flex-wrap items-center gap-2 text-xs">
      <button
        v-for="(s, i) in ['Мероприятие','Площадка и сеанс','Цены','Билет','Публикация']"
        :key="s"
        type="button"
        class="rounded-full border px-3 py-1 disabled:cursor-default"
        :disabled="!eventId"
        :class="(i + 1) === step ? 'border-brand-500 bg-brand-500/10 text-brand-500' : (i + 1) < step ? 'border-mint-500/60 text-mint-400' : 'border-line text-muted'"
        @click="goToStep(i + 1)"
      >{{ i + 1 }}. {{ s }}</button>
      <span class="ml-auto text-xs" :class="saveState === 'error' || autosaveBlocked ? 'text-rose-400' : 'text-subtle'">
        <template v-if="saveState === 'saving'">Сохранение…</template>
        <template v-else-if="autosaveBlocked">Конфликт изменений — обновите страницу</template>
        <template v-else-if="saveState === 'error'">Ошибка сохранения</template>
        <template v-else-if="saveState === 'saved'">Сохранено</template>
        <template v-else>Черновик сохраняется автоматически</template>
      </span>
    </div>

    <DuplicateEventModal
      v-model:open="duplicateOpen"
      :event-id="eventId"
      :event-title="form.title"
    />

    <form v-if="!loading" class="surface-card space-y-6 p-5" @submit.prevent="save()">
      <!-- ── Основное ── -->
      <section v-show="step === 1">
        <h2 class="mb-3 text-xs font-semibold uppercase tracking-wide text-subtle">Основное</h2>
        <div class="space-y-4">
          <NInput v-model="form.title" label="Название *" placeholder="Концерт группы «Секрет»" :error="fieldErrors.title" />
          <div class="grid gap-4 sm:grid-cols-2">
            <div>
              <NInput v-model="form.slug" label="Slug (URL) *" placeholder="koncert-sekret" :error="fieldErrors.slug" hint="По нему строится адрес страницы" @update:model-value="slugTouched = true" />
              <button type="button" class="mt-1 text-xs text-brand-500 hover:underline" @click="regenerateSlug">Сгенерировать из названия</button>
            </div>
            <!--
              Статус показан, но НЕ выбирается. Раньше здесь стоял `<select>`,
              который на обновлении ничего не сохранял (`UpdateEventRequest`
              вырезает `status`): администратор выбирал «Опубликовано», видел
              «Мероприятие обновлено» и оставался с черновиком. Смена состояния
              — отдельный переход с проверками, поэтому кнопками ниже.
            -->
            <div>
              <span class="mb-1.5 block text-sm font-medium text-content">Статус</span>
              <div class="flex h-11 flex-wrap items-center gap-2">
                <NStatusBadge kind="event" :status="form.status" size="md" />
                <span v-if="publishedAtText" class="text-xs text-subtle">с {{ publishedAtText }}</span>
              </div>
              <p class="mt-1.5 text-xs text-subtle">
                <template v-if="isEdit">Меняется кнопками в блоке «Готова к продаже» ниже.</template>
                <template v-else>Новое мероприятие создаётся черновиком — публикация отдельным шагом.</template>
              </p>
            </div>
          </div>
          <div class="grid gap-4 sm:grid-cols-2">
            <NInput v-model="form.age_limit" label="Возрастное ограничение" placeholder="16+" :error="fieldErrors.age_limit" />
            <NInput v-model="form.duration_minutes" label="Продолжительность, мин" type="number" placeholder="90" :error="fieldErrors.duration_minutes" />
          </div>
        </div>
      </section>

      <!-- ── Афиша ── -->
      <section v-show="step === 1">
        <h2 class="mb-3 text-xs font-semibold uppercase tracking-wide text-subtle">Афиша концерта</h2>
        <div class="grid gap-4 sm:grid-cols-[220px_1fr]">
          <div
            class="flex min-h-[280px] cursor-pointer flex-col items-center justify-center overflow-hidden rounded-xl border border-dashed border-line bg-surface-2 text-center transition hover:border-brand-500"
            :class="{ 'border-brand-500 bg-brand-500/5': dragOver }"
            role="button"
            tabindex="0"
            @click="fileInput?.click()"
            @keydown.enter.prevent="fileInput?.click()"
            @dragover.prevent="dragOver = true"
            @dragleave.prevent="dragOver = false"
            @drop.prevent="onDrop"
          >
            <img v-if="posterShown" :src="posterShown" alt="Афиша" class="h-full w-full object-cover" @error="posterError = 'Изображение не загрузилось — проверьте ссылку.'" />
            <div v-else class="px-4 py-6 text-sm text-muted">
              <span class="mb-1 block text-2xl" aria-hidden="true">🖼</span>
              Перетащите файл сюда<br />или нажмите для выбора
              <span class="mt-1 block text-xs text-subtle">jpg / png / webp, до 5 МБ</span>
            </div>
          </div>
          <div class="space-y-3">
            <input ref="fileInput" type="file" accept="image/jpeg,image/png,image/webp" class="hidden" @change="onPosterInputChange" />
            <p v-if="posterFile" class="text-sm text-content">
              Выбран файл: <b>{{ posterFile.name }}</b>
              <span class="text-xs text-subtle">({{ humanSize(posterFile.size) }}, будет загружен при сохранении)</span>
            </p>
            <div class="flex flex-wrap items-center gap-2">
              <NButton variant="secondary" size="sm" @click="mediaOpen = true">Выбрать из медиатеки</NButton>
              <span v-if="!posterFile && form.poster" class="text-xs text-subtle">Афиша выбрана</span>
            </div>
            <p v-if="posterError || fieldErrors.poster" class="text-xs text-rose-400">{{ posterError || fieldErrors.poster }}</p>
            <button v-if="posterShown" type="button" class="block text-xs text-rose-400 hover:underline" @click="clearPoster">Убрать афишу</button>
          </div>
        </div>
      </section>

      <!--
        ── Сеанс: где и когда (только при создании) ──
        Дефолт 1:1: концерт обычно однократен — одна дата, одна площадка, один
        зал. Поэтому сеанс правим прямо здесь, вместе с мероприятием, одним
        кликом «Создать концерт». На правке мероприятие уже существует, и там
        сеансы ведут себя как список (может быть несколько — редкий прогон
        спектакля или тур), поэтому блок скрыт, а добавление — кнопкой выше.
      -->
      <section v-if="eventId && showStep(2)" class="rounded-xl border border-line p-4">
        <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
          <h2 class="text-xs font-semibold uppercase tracking-wide text-subtle">Шаг 2 — Площадка и сеанс</h2>
          <div class="flex flex-wrap gap-2">
            <NButton type="button" variant="secondary" size="sm" @click="router.push('/admin/venues')">Новая площадка</NButton>
            <NButton
              v-if="selectedHallPublicId"
              type="button"
              variant="secondary"
              size="sm"
              @click="router.push(`/admin/halls/${selectedHallPublicId}/editor?return=${encodeURIComponent(route.fullPath)}`)"
            >Схема зала</NButton>
          </div>
        </div>

        <p class="mb-3 text-xs leading-relaxed text-subtle">
          Выберите существующую площадку и зал или создайте новую площадку. Основной сеанс создастся
          автоматически после выбора даты. Мероприятие уже сохранено черновиком — переход в конструктор
          зала не потеряет его.
        </p>

        <div class="space-y-4">
          <NSelect v-model="sessionDraft.venue_id" label="Площадка" :options="venueOptions" @update:model-value="onVenueChangeDraft" />

          <div v-if="venueHasNoHalls" class="rounded-lg border border-sun-500/30 bg-sun-500/10 px-3 py-2 text-xs leading-relaxed text-sun-400">
            У этой площадки нет залов — сеанс создать нельзя. Добавьте зал на странице площадки.
          </div>

          <NSelect v-model="sessionDraft.hall_id" label="Зал" :options="hallOptions" :disabled="!sessionDraft.venue_id || venueHasNoHalls" />

          <div v-if="selectedHallPublicId && hallSchemaStatus === 'missing'" class="rounded-lg border border-sun-500/30 bg-sun-500/10 px-3 py-2 text-xs leading-relaxed text-sun-400">
            У выбранного зала нет опубликованной схемы — без неё сеанс не создастся.
            <button
              type="button"
              class="ml-1 underline font-medium"
              @click="router.push(`/admin/halls/${selectedHallPublicId}/editor?return=${encodeURIComponent(route.fullPath)}`)"
            >
              Создать схему зала
            </button>
            — нарисуйте и опубликуйте её, затем вернитесь сюда: черновик мероприятия уже сохранён.
          </div>

          <NSelect
            v-model="sessionDraft.schema_version_id"
            label="Схема зала"
            :options="[{ value: '', label: 'Авто (последняя опубликованная)' }]"
            hint="Из схемы создаются места. Оставьте «Авто» — система возьмёт последнюю опубликованную схему зала."
          />
          <p v-if="venueHasNoHalls" class="text-xs text-subtle">
            Создайте площадку с залом и схемой — после этого вернитесь сюда, черновик уже сохранён.
          </p>

          <div class="grid gap-4 sm:grid-cols-2">
            <NInput v-model="sessionDraft.starts_at" label="Дата *" type="date" />
            <NInput v-model="sessionDraft.starts_time" label="Время начала *" placeholder="19:00" />
          </div>

          <details class="rounded-lg border border-line p-3 text-sm">
            <summary class="cursor-pointer font-medium text-content">Окно продаж и статус <span class="text-xs font-normal text-subtle">(необязательно)</span></summary>
            <div class="mt-3 grid gap-4 sm:grid-cols-2">
              <NInput v-model="sessionDraft.sales_start_at" label="Старт продаж (дата)" type="date" />
              <NInput v-model="sessionDraft.sales_start_time" label="Старт продаж (время)" placeholder="00:00" />
              <NInput v-model="sessionDraft.sales_end_at" label="Окончание продаж (дата)" type="date" />
              <NInput v-model="sessionDraft.sales_end_time" label="Окончание продаж (время)" placeholder="23:59" />
            </div>
            <p class="mt-3 text-xs text-subtle">Создаётся черновик мероприятия с датой. Продажи открываются после проверки цен и публикации.</p>
          </details>
        </div>

        <p
          v-if="eventCreatedId !== null && sessionFormError"
          class="mt-3 rounded-lg border border-sun-500/30 bg-sun-500/10 px-3 py-2 text-sm leading-relaxed text-sun-400"
        >
          Мероприятие создано (№{{ eventCreatedId }}), но сеанс не вышло: {{ sessionFormError }}.
          <button type="button" class="underline" @click="router.push(`/admin/events/${eventCreatedId}`)">
            Открыть мероприятие и добавить сеанс вручную
          </button>.
        </p>
      </section>

      <!--
        ── Дополнительные фото и видео ──
        Раздела не было вообще: «Дополнительные фото и видео» отсутствовало
        полностью, а таблица `media_links` — та, для этого и предназначенная, —
        стояла пустой, потому что модуль Media не отдавал ни одного маршрута.
        Только в режиме правки: у нового мероприятия ещё нет id, к которому
        можно привязать файл.
      -->
      <EventGallerySection v-if="step === 2 && isEdit && eventId" :event-id="eventId" />

      <!--
        На создании галерея недоступна: файл привязывается к id мероприятия, а
        у нового его ещё нет. Раньше секция просто исчезала, и администратор не
        понимал, куда делись фото и видео. Показываем объяснение и объясняем,
        что раздел появится сразу после первого сохранения (создание уводит на
        карточку этого же мероприятия — см. `save()`).
      -->
      <section v-else class="rounded-xl border border-dashed border-line p-4">
        <h2 class="mb-2 text-xs font-semibold uppercase tracking-wide text-subtle">Дополнительные фото и видео</h2>
        <p class="text-sm text-muted">
          Галерею можно добавить сразу после создания мероприятия: сохраните карточку — и вы
          автоматически вернётесь на её страницу, где появится раздел «Дополнительные фото и видео».
        </p>
      </section>

      <!--
        ── Сеансы: где и когда ──
        Требование звучало как «на этой странице нет выбора площадки, назначения
        даты и времени». Колонок для них в `events` не существует (см. docblock),
        поэтому здесь не поля, а список сеансов и создание нового — то есть тот
        же путь, что и на экране «Сеансы», но не покидая карточку.
      -->
      <section v-if="step === 3 && createdSessionId" class="rounded-xl border border-line p-4">
        <h2 class="mb-3 text-xs font-semibold uppercase tracking-wide text-subtle">Шаг 3 — Цены</h2>
        <AdminSessionPricesPage :session-id="createdSessionId" />
      </section>

      <section v-if="step === 2 && eventId && sessions.length > 0" ref="sessionsSection" class="rounded-xl border border-line p-4">
        <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
          <h2 class="text-xs font-semibold uppercase tracking-wide text-subtle">Сеансы — где и когда</h2>
          <NButton variant="secondary" size="sm" @click="openNewSession">Добавить сеанс</NButton>
        </div>

        <p class="mb-3 text-xs leading-relaxed text-subtle">
          Площадка, зал и дата хранятся в сеансах, а не в карточке: одно мероприятие может
          идти несколько дней в разных залах. Из сеанса покупатель видит дату, зал и цены.
        </p>

        <p
          v-if="sessionsError"
          class="mb-3 rounded-lg border border-sun-500/30 bg-sun-500/10 px-3 py-2 text-xs leading-relaxed text-sun-400"
        >
          Список сеансов не загрузился: {{ sessionsError }}
        </p>

        <p v-else-if="sessionsLoading" class="text-sm text-muted">Загрузка сеансов…</p>

        <p
          v-else-if="sessions.length === 0"
          class="rounded-lg border border-dashed border-line bg-surface-2 px-3 py-4 text-sm leading-relaxed text-muted"
        >
          Сеансов нет — у мероприятия пока нет ни даты, ни зала, и опубликовать его нельзя:
          покупателю нечего показать. Нажмите
          <b class="text-content">«Добавить сеанс»</b> и выберите площадку, зал и дату.
        </p>

        <ul v-else class="divide-y divide-line">
          <li v-for="s in sessions" :key="s.id" class="flex flex-wrap items-center gap-x-3 gap-y-2 py-2.5">
            <button type="button" class="min-w-0 flex-1 text-left" @click="openEditSession(s)">
              <span class="block text-sm font-medium text-content tabular-nums">
                {{ dateFull(s.starts_at, eventTimezone || undefined) }}, {{ time(s.starts_at, eventTimezone || undefined) }}
              </span>
              <span class="block truncate text-xs text-muted">
                {{ venueNameOf(s) }}<template v-if="s.hall?.name"> · {{ s.hall.name }}</template>
              </span>
            </button>
            <NStatusBadge kind="session" :status="s.status" />
            <NButton variant="ghost" size="sm" @click="router.push(`/admin/sessions/${s.id}/prices`)">Цены</NButton>
          </li>
        </ul>
      </section>

      <!-- ── Шаблон билета ── -->
      <section v-show="step === 4">
        <h2 class="mb-3 text-xs font-semibold uppercase tracking-wide text-subtle">Шаг 4 — Билет</h2>
        <NSelect
          v-model="form.ticket_template_id"
          label="Макет"
          :options="templateOptions"
          :disabled="templatesLoading"
          :hint="templatesLoading ? 'Загружаем список макетов…' : 'Макет попадает в письмо с билетом и на страницу билета. Новое мероприятие получает макет по умолчанию автоматически.'"
        />
        <div v-if="isEdit && !templatesLoading && templates.length > 0" class="mt-2">
          <div class="flex flex-wrap items-center gap-2">
            <NButton variant="ghost" size="sm" :loading="duplicatingTemplate" @click="duplicateTemplateForEvent">
              Создать макет для этого мероприятия
            </NButton>
            <NButton
              v-if="form.ticket_template_id"
              variant="secondary"
              size="sm"
              @click="router.push(`/admin/ticket-templates?template=${form.ticket_template_id}&return=${encodeURIComponent(route.fullPath)}`)"
            >
              Открыть выбранный макет
            </NButton>
            <NButton variant="secondary" size="sm" :loading="downloadingPdf" :disabled="!form.ticket_template_id" @click="downloadTrialPdf">
              Скачать пробный PDF
            </NButton>
          </div>
          <p class="mt-1 text-xs text-subtle">
            Копия текущего макета с привязкой к событию — дальше настройте типографику и фон в конструкторе.
          </p>
          <p v-if="duplicateError" class="mt-1 text-xs text-rose-400">{{ duplicateError }}</p>
        </div>
        <!--
          Ошибка загрузки справочника НЕ блокирует сохранение: шаблон
          необязателен (NULL = стандартный вид). Поэтому это отдельная строка,
          а не общий `error` в шапке формы.
        -->
        <p v-if="templatesError" class="mt-2 text-xs text-sun-400">
          Список макетов не загрузился: {{ templatesError }}. Карточку это сохранить не мешает — макет можно выбрать позже.
        </p>
        <p v-else-if="!templatesLoading && templates.length === 0" class="mt-2 text-xs text-subtle">
          Своих макетов пока нет —
          <button type="button" class="text-brand-500 hover:underline" @click="router.push('/admin/ticket-templates')">собрать макет билета</button>.
        </p>
      </section>

      <!-- ── Описание ── -->
      <section v-show="step === 1">
        <h2 class="mb-3 text-xs font-semibold uppercase tracking-wide text-subtle">Описание</h2>
        <div class="space-y-4">
          <div class="w-full">
            <label class="mb-1.5 block text-sm font-medium text-content">Краткое описание <span class="text-xs text-subtle">для карточки, до 500 символов · {{ len(form.short_description) }}/500</span></label>
            <textarea
              v-model="form.short_description"
              rows="2"
              maxlength="500"
              placeholder="Хиты 80-х в симфонической аранжировке"
              class="w-full resize-y rounded-xl border bg-surface-2 px-3.5 py-2.5 text-[15px] text-content placeholder:text-subtle focus:outline-none"
              :class="fieldErrors.short_description ? 'border-rose-500/60' : 'border-transparent focus:border-brand-500'"
            ></textarea>
            <p v-if="fieldErrors.short_description" class="mt-1 text-xs text-rose-400">{{ fieldErrors.short_description }}</p>
          </div>
          <div class="w-full">
            <label class="mb-1.5 block text-sm font-medium text-content">Полное описание</label>
            <textarea
              v-model="form.description"
              rows="6"
              placeholder="Подробное описание программы, состава, особенностей вечера…"
              class="w-full resize-y rounded-xl border bg-surface-2 px-3.5 py-2.5 text-[15px] text-content placeholder:text-subtle focus:outline-none"
              :class="fieldErrors.description ? 'border-rose-500/60' : 'border-transparent focus:border-brand-500'"
            ></textarea>
            <p v-if="fieldErrors.description" class="mt-1 text-xs text-rose-400">{{ fieldErrors.description }}</p>
          </div>
        </div>
      </section>

      <!-- ── SEO ── -->
      <details class="rounded-lg border border-line p-3 text-sm">
        <summary class="cursor-pointer font-medium text-content">SEO <span class="text-xs font-normal text-subtle">(необязательно)</span></summary>
        <div class="mt-3 space-y-3">
          <NInput v-model="form.seo_title" label="SEO-title" placeholder="Концерт «Секрет» — билеты в Москве" maxlength="255" :hint="`${len(form.seo_title)}/255`" />
          <div class="w-full">
            <label class="mb-1.5 block text-sm font-medium text-content">SEO-description <span class="text-xs text-subtle">{{ len(form.seo_description) }}/500</span></label>
            <textarea
              v-model="form.seo_description"
              rows="2"
              maxlength="500"
              placeholder="Описание для поисковых систем"
              class="w-full resize-y rounded-xl border border-transparent bg-surface-2 px-3.5 py-2.5 text-[15px] text-content placeholder:text-subtle focus:border-brand-500 focus:outline-none"
            ></textarea>
          </div>
        </div>
      </details>

      <!--
        ── Готова к продаже ──
        Требование звучало как «кнопки нет, есть только поле в теле запроса».
        Поле убрано (см. `fillFields()`), кнопка появилась здесь, а вместе с ней
        — три факта, по которым администратор понимает, ПОЧЕМУ публикация
        пройдёт или не пройдёт. Без них отказ политики («нет сеансов»)
        выглядел бы как поломка, а не как ответ на состояние события.
      -->
      <section v-if="step === 5" class="rounded-xl border border-line p-4">
        <h2 class="mb-3 text-xs font-semibold uppercase tracking-wide text-subtle">Шаг 5 — Публикация</h2>

        <dl class="mb-4 space-y-2 text-sm">
          <div class="flex flex-wrap gap-x-2">
            <dt class="w-44 shrink-0 text-muted">Сеансы</dt>
            <dd class="text-content">
              <span v-if="sessionCount === null" class="text-subtle">—</span>
              <span v-else-if="sessionCount === 0" class="text-sun-400">нет — публиковать нечего</span>
              <span v-else>
                {{ sessionCount }} ·
                <button type="button" class="text-brand-500 hover:underline" @click="scrollToSessions">настроить</button>
              </span>
            </dd>
          </div>
          <div class="flex flex-wrap gap-x-2">
            <dt class="w-44 shrink-0 text-muted">Опубликовано</dt>
            <dd class="text-content">
              <span v-if="publishedAtText">{{ publishedAtText }}</span>
              <span v-else class="text-subtle">ещё не публиковалось</span>
            </dd>
          </div>
          <div class="flex flex-wrap gap-x-2">
            <dt class="w-44 shrink-0 text-muted">Шаблон билета</dt>
            <dd class="text-content">
              <span v-if="selectedTemplateName">{{ selectedTemplateName }}</span>
              <span v-else class="text-subtle">стандартный вид</span>
            </dd>
          </div>
        </dl>

        <p v-if="actionNotice" class="mb-3 rounded-lg px-3 py-2 text-sm leading-relaxed" :class="NOTICE_CLASS[actionNotice.tone]">
          {{ actionNotice.text }}
        </p>

        <div class="flex flex-wrap items-center gap-2">
          <NButton v-if="canPublish" variant="primary" :loading="publishing" :disabled="saving" @click="publishFlow">
            Опубликовать анонс
          </NButton>
          <NButton v-if="canCancel" variant="ghost" :loading="cancelling" :disabled="saving" @click="cancelFlow">
            Отменить мероприятие
          </NButton>
          <p v-if="!canPublish && !canCancel" class="text-sm text-muted">
            Мероприятие отменено — продажа закрыта, покупатели кассу не видят.
          </p>
        </div>

        <p class="mt-3 text-xs leading-relaxed text-subtle">
          Публикация запускает проверки: без сеанса (дата, зал, цены) страница вышла бы без даты и без кнопки «Купить».
          Публикация делает анонс видимым; запуск продаж — отдельный шаг ниже.
        </p>
      </section>

      <section v-if="step === 5" class="surface-card space-y-4 p-5">
        <header class="flex items-center justify-between gap-3">
          <h2 class="text-base font-semibold text-content">Продажи</h2>
          <NButton variant="secondary" size="sm" :loading="salesLoading" @click="loadSalesReadiness">Проверить готовность</NButton>
        </header>
        <template v-if="salesReadiness">
          <ul class="space-y-2 text-sm">
            <li v-for="(ok, key) in salesReadiness.checks" :key="key" :class="ok ? 'text-mint-400' : 'text-rose-400'">
              <span>{{ ok ? '✓' : '✗' }} {{ salesReadiness.labels?.[key] ?? key }}</span>
              <button
                v-if="!ok"
                type="button"
                class="ml-2 text-xs text-brand-500 hover:underline"
                @click="fixReadiness(key)"
              >{{ readinessActionLabel(key) }}</button>
              <span v-if="!ok && salesReadiness.messages?.[key]" class="mt-0.5 block text-xs text-muted">
                {{ salesReadiness.messages?.[key] }}
              </span>
            </li>
          </ul>
          <p v-if="salesReadiness.unpriced_items > 0" class="text-xs text-sun-400">
            Неоценённых мест: {{ salesReadiness.unpriced_items }} — продажа заблокирована.
          </p>
        </template>
        <div class="flex flex-wrap items-end gap-2">
          <NInput v-model="scheduledAt" label="Запланированный старт (необязательно)" type="datetime-local" class="w-64" />
          <NButton variant="accent" :loading="launching" :disabled="!salesReadiness?.ready" @click="launchSales">Запустить продажи</NButton>
          <NButton variant="secondary" :loading="stopping" @click="stopSales">Остановить</NButton>
          <NButton variant="secondary" :loading="resuming" @click="resumeSales">Возобновить</NButton>
        </div>
      </section>

      <aside v-else class="rounded-xl border border-line bg-surface-2 px-4 py-3 text-xs leading-relaxed text-muted">
        Чтобы продавать билеты: создайте <b class="text-content">сеанс</b> (дата, время, зал, схема),
        установите <b class="text-content">цены на ряды</b> и нажмите
        <b class="text-content">«Опубликовать анонс»</b>, а затем <b class="text-content">«Запустить продажи»</b> на странице мероприятия. Без опубликованного сеанса покупатели не увидят кассу.
      </aside>

      <div class="flex flex-wrap items-center justify-end gap-2 border-t border-line pt-4">
        <NButton variant="secondary" @click="router.push('/admin/events')">Отмена</NButton>
        <NButton v-if="step > 1" variant="secondary" type="button" @click="goToStep(step - 1)">Назад</NButton>
        <NButton v-if="isEdit" variant="ghost" :disabled="!eventId" @click="router.push(`/admin/sessions?event=${eventId}`)">К сеансам →</NButton>
        <NButton v-if="step === 1" type="button" variant="accent" :loading="saving" :disabled="saving" @click="nextStep">Далее</NButton>
        <NButton v-if="step === 2 && eventId" type="button" variant="accent" :loading="saving" :disabled="saving" @click="createPrimarySession">
          {{ createdSessionId ? 'Далее к ценам' : 'Создать сеанс и перейти к ценам' }}
        </NButton>
        <NButton v-if="(step === 1 && eventId) || step === 4" type="submit" variant="accent" :loading="saving" :disabled="saving">Сохранить</NButton>
        <NButton v-if="createdSessionId && step === 3" type="button" variant="accent" @click="goToStep(4)">Далее к билету</NButton>
        <NButton v-if="step === 4" type="button" variant="accent" @click="goToStep(5)">Далее к публикации</NButton>
      </div>
    </form>

    <!--
      Форма сеанса та же, что на экране «Сеансы»: держать вторую копию нельзя —
      они разъедутся ровно так же, как разъехались выбор зала и вывод площадки
      на сервере. `lock-event-id` фиксирует мероприятие: мы уже в его карточке.
    -->
    <SessionFormModal
      v-model:open="sessionModalOpen"
      :session="editingSession"
      :lock-event-id="eventId"
      :lock-event-title="form.title"
      @saved="onSessionSaved"
    />

    <!-- Медиатека: выбор афиши из уже загруженных файлов либо загрузка нового. -->
    <MediaPicker v-model:open="mediaOpen" title="Афиша" @select="onSelectPoster" />
  </div>
</template>
