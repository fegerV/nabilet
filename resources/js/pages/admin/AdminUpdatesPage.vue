<script setup lang="ts">
/**
 * Обновление системы одним ZIP.
 *
 * Администратор выбирает или перетаскивает ОДИН архив. Сервер сам открывает
 * пакет, проверяет подпись и хэши файлов, читает версию, требования и
 * changelog из подписанного manifest.json. Ручной SHA-256, версия, URL ленты и
 * фраза подтверждения в интерфейсе не вводятся.
 *
 * Тяжёлая работа идёт шагами: cron и ограниченный web-runner (/advance)
 * двигают обновление, а экран только опрашивает /status. После перезагрузки,
 * повторного входа или потери сети прогресс восстанавливается по серверным
 * данным; закрытый браузер не оставляет сайт в смешанном состоянии.
 */
import { computed, onMounted, onUnmounted, ref } from 'vue'
import NButton from '@/components/ui/NButton.vue'
import NModal from '@/components/ui/NModal.vue'
import NBadge from '@/components/ui/NBadge.vue'
import NPageHeader from '@/components/ui/NPageHeader.vue'
import { ApiError, get, send, upload } from '@/lib/api'
import { formatDateTimeLong, humanSize } from '@/lib/format'
import type { Tone } from '@/lib/types'
import { useUiStore } from '@/stores/ui'

interface AvailableUpdate {
  version: string
  released_at: string
  channel: string
  changelog: string
  from_versions: string[]
  size_bytes: number
  commit_sha?: string
}

interface CheckResponse {
  current_version: string
  available: AvailableUpdate | null
  reason?: string
  feed_configured: boolean
  check_status?: string
  checked_at?: string
  executor_ready?: boolean
  executor_message?: string
  current_commit?: string
}

interface PackageInfo {
  file: string
  checksum: string
  size: number
  version: string
  released_at: string
  channel: string
  changes: string
  from_versions: string[]
  commit_sha?: string | null
  signed: boolean
  files_verified: boolean
  package_type: 'update'
}

interface StartResponse {
  update_id: number
  status: string
  target_version: string
  message: string
}

interface Stage {
  key: string
  label: string
  state: 'done' | 'active' | 'pending' | 'failed' | 'skipped' | 'rolled_back'
  detail: string | null
}

interface UpdateStatus {
  update_id: number | null
  status: string
  status_label?: string
  step: string | null
  current_version: string | null
  target_version: string | null
  source: string | null
  error: string | null
  started_at: string | null
  finished_at: string | null
  duration_seconds?: number | null
  backup_status?: string | null
  can_rollback: boolean
  maintenance?: boolean
  steps?: Stage[]
  installed_commit?: string | null
  timings?: { down_seconds?: number | null; total_seconds?: number | null } | null
}

interface HistoryItem {
  id: number
  from_version: string
  to_version: string
  status: string
  source: string
  started_at: string | null
  finished_at: string | null
  error: string | null
}

/** Некоторые системные эндпоинты отвечают и плоским объектом, и { data }. */
type Wrapped<T> = T | { data: T }
function unwrap<T>(value: Wrapped<T>): T {
  if (value !== null && typeof value === 'object' && 'data' in value) {
    return (value as { data: T }).data
  }
  return value as T
}

function historyRows(payload: unknown): HistoryItem[] {
  if (Array.isArray(payload)) return payload as HistoryItem[]
  const first = (payload as { data?: unknown } | null)?.data
  if (Array.isArray(first)) return first as HistoryItem[]
  const second = (first as { data?: unknown } | null)?.data
  return Array.isArray(second) ? second as HistoryItem[] : []
}

const TERMINAL = new Set([
  'done', 'failed', 'failed_after_swap', 'recovery_required', 'rolled_back', 'cancelled', 'idle',
])
const ACTIVE = new Set(['checking', 'preparing', 'ready', 'applying', 'migrating', 'verifying', 'rolling_back'])
const CANCELLABLE = new Set(['preparing', 'ready'])
const WEB_RUNNER_STATUSES = new Set(['ready', 'migrating', 'verifying'])
const RECOVERY_STATUSES = new Set(['failed_after_swap', 'recovery_required'])

const STATUS_LABELS: Record<string, string> = {
  checking: 'Проверка ленты обновлений',
  preparing: 'Подготовка обновления',
  ready: 'Готово к установке',
  applying: 'Установка файлов',
  migrating: 'Применение миграций',
  verifying: 'Проверка после обновления',
  done: 'Обновление завершено',
  failed: 'Ошибка до подмены файлов — сайт не изменён',
  failed_after_swap: 'Ошибка после подмены файлов — сайт в режиме обслуживания',
  recovery_required: 'Откат неполный: требуется ручное восстановление',
  rolling_back: 'Откат к предыдущей версии',
  rolled_back: 'Откат завершён',
  cancelled: 'Обновление отменено',
  idle: 'Обновление не запускалось',
}

const ui = useUiStore()

const check = ref<CheckResponse | null>(null)
const status = ref<UpdateStatus | null>(null)
const history = ref<HistoryItem[]>([])
const loading = ref(true)
const checking = ref(false)
const starting = ref(false)
const uploading = ref(false)
const cancelling = ref(false)
const rollingBack = ref(false)
const error = ref<string | null>(null)
const dragging = ref(false)

const updateModalOpen = ref(false)
const rollbackModalOpen = ref(false)
const pendingSource = ref<'feed' | 'upload'>('upload')

const uploadFile = ref<File | null>(null)
const uploaded = ref<PackageInfo | null>(null)

const active = computed(() => status.value !== null && !TERMINAL.has(status.value.status))
const canCancel = computed(() => status.value !== null && CANCELLABLE.has(status.value.status))
const canRollback = computed(() => status.value?.can_rollback === true && !active.value && !rollingBack.value)
const canStartFeed = computed(() =>
  check.value?.available != null
  && check.value.executor_ready !== false
  && !active.value
  && !starting.value,
)
const canStartUpload = computed(() => uploaded.value !== null && !active.value && !starting.value)
const recoveryRequired = computed(() => status.value !== null && RECOVERY_STATUSES.has(status.value.status))
const prettyStatus = computed(() => status.value ? JSON.stringify(status.value, null, 2) : '')

function statusLabel(s: UpdateStatus): string {
  if (s.status_label) return s.status_label
  return STATUS_LABELS[s.status] ?? `Неизвестное состояние: ${s.status}`
}

function statusTone(s: string): Tone {
  if (s === 'done' || s === 'rolled_back') return 'mint'
  if (s === 'failed' || s === 'failed_after_swap' || s === 'recovery_required' || s === 'cancelled') return 'rose'
  if (ACTIVE.has(s)) return 'sun'
  return 'neutral'
}

function sourceLabel(s: string | null): string {
  return s === 'upload' ? 'ZIP-пакет' : 'лента обновлений'
}

/** Длительность операции в человекочитаемом виде (по серверным меткам). */
function durationLabel(seconds: number | null | undefined): string {
  if (seconds === null || seconds === undefined || seconds < 0) return '—'
  if (seconds < 60) return `${seconds} с`
  const minutes = Math.floor(seconds / 60)
  const rest = seconds % 60
  return rest === 0 ? `${minutes} мин` : `${minutes} мин ${rest} с`
}

/** Что известно о страховочной копии этой операции. */
function backupLabel(s: string | null | undefined): string {
  switch (s) {
    case 'success_local':
      return 'Локальная проверенная копия'
    case 'success':
      return 'Полная копия создана'
    case 'skipped':
      return 'Резервное копирование отключено настройками'
    case 'failed':
      return 'Резервная копия не создана'
    default:
      return 'Сведения о копии недоступны'
  }
}

function message(e: unknown, fallback: string): string {
  return e instanceof Error ? e.message : fallback
}

/* ── Загрузка данных ─────────────────────────────────────────────────────── */

async function loadCheck(fresh = false): Promise<void> {
  checking.value = true
  // Не показываем прошлую доступную версию, если свежая проверка не удалась:
  // устаревшее «есть обновление» — это ложное обещание, а не удобство.
  check.value = null
  error.value = null
  try {
    const res = await get<Wrapped<CheckResponse>>(`/admin/system/update/check${fresh ? '?fresh=1' : ''}`)
    check.value = unwrap(res.data)
  } catch (e) {
    error.value = message(e, 'Не удалось проверить обновления')
  } finally {
    checking.value = false
  }
}

async function loadHistory(): Promise<void> {
  try {
    const res = await get<unknown>('/admin/system/update/history')
    history.value = historyRows(res.data)
  } catch {
    history.value = []
  }
}

async function refreshStatus(): Promise<void> {
  try {
    const res = await get<Wrapped<UpdateStatus>>('/admin/system/update/status')
    status.value = unwrap(res.data) ?? null
    if (status.value && TERMINAL.has(status.value.status)) {
      stopPolling()
      if (status.value.status === 'done') void loadCheck()
      void loadHistory()
    }
  } catch (e) {
    if (e instanceof ApiError && e.status === 404) {
      status.value = null
      stopPolling()
      return
    }
    // Во время подмены кода API может ответить 503: это не повод терять
    // экран. Следующий тик опроса восстановит состояние.
  }
}

async function load(): Promise<void> {
  loading.value = true
  error.value = null
  await Promise.all([loadCheck(), refreshStatus(), loadHistory()])
  loading.value = false
  if (active.value) startPolling()
}

/* ── Polling и ограниченный web-runner ───────────────────────────────────── */

let pollTimer: ReturnType<typeof setInterval> | null = null
let pollInFlight = false

function startPolling(): void {
  if (!active.value || pollTimer !== null) return
  pollTimer = setInterval(() => { void pollOnce() }, 2000)
}

function stopPolling(): void {
  if (pollTimer !== null) {
    clearInterval(pollTimer)
    pollTimer = null
  }
}

async function pollOnce(): Promise<void> {
  if (!active.value || pollInFlight) return
  pollInFlight = true
  try {
    // Один короткий шаг за запрос ускоряет установку/миграции/проверку.
    // Скачивание, распаковка и откат по-прежнему делает только cron.
    if (status.value && WEB_RUNNER_STATUSES.has(status.value.status)) {
      try {
        const res = await send<Wrapped<UpdateStatus>>('/admin/system/update/advance', 'POST', {}, 90_000)
        status.value = unwrap(res.data) ?? status.value
      } catch {
        // 409/503/таймаут — не ошибка экрана: следующий тик повторит.
      }
    }
    await refreshStatus()
  } finally {
    pollInFlight = false
  }
}

/* ── Действия ────────────────────────────────────────────────────────────── */

function openUpdate(source: 'feed' | 'upload'): void {
  pendingSource.value = source
  updateModalOpen.value = true
}

function openRollback(): void {
  rollbackModalOpen.value = true
}

async function confirmUpdate(): Promise<void> {
  if (starting.value || active.value) return

  const body: { source: 'feed' | 'upload'; version?: string; file?: string } = {
    source: pendingSource.value,
  }
  if (pendingSource.value === 'feed') {
    const version = check.value?.available?.version
    if (!version) {
      ui.notify('sun', 'Нет доступной версии', 'Сначала проверьте ленту обновлений.')
      return
    }
    body.version = version
  } else {
    if (!uploaded.value) {
      ui.notify('sun', 'Пакет не выбран', 'Загрузите ZIP-архив обновления.')
      return
    }
    body.file = uploaded.value.file
  }

  starting.value = true
  try {
    const res = await send<Wrapped<StartResponse>>('/admin/system/update/start', 'POST', body, 180_000)
    const started = unwrap(res.data)
    updateModalOpen.value = false
    ui.notify('mint', 'Обновление запущено', started.message)
    await refreshStatus()
    startPolling()
    void loadHistory()
  } catch (e) {
    ui.notify('rose', 'Не удалось запустить обновление', message(e, 'Ошибка запроса'))
  } finally {
    starting.value = false
  }
}

async function confirmRollback(): Promise<void> {
  if (rollingBack.value || active.value) return
  rollingBack.value = true
  try {
    const res = await send<Wrapped<{ update_id: number; status: string }>>('/admin/system/update/rollback', 'POST', {
      confirm_phrase: 'ROLLBACK',
    })
    unwrap(res.data)
    rollbackModalOpen.value = false
    ui.notify('sun', 'Откат запущен', 'Старый код возвращается. Сайт остаётся в режиме обслуживания до окончания проверки.')
    await refreshStatus()
    startPolling()
    void loadHistory()
  } catch (e) {
    const err = e instanceof ApiError ? e : null
    if (err?.code === 'UPDATE_ROLLBACK_REQUIRES_DB_RESTORE') {
      ui.notify('rose', 'Нужно восстановить БД', 'Откат кода требует восстановления БД из страховочной копии. Перейдите в «Бэкапы → Восстановление».')
    } else {
      ui.notify('rose', 'Не удалось откатить', message(e, 'Ошибка запроса'))
    }
  } finally {
    rollingBack.value = false
  }
}

async function cancelUpdate(): Promise<void> {
  cancelling.value = true
  try {
    await send('/admin/system/update/cancel', 'POST', {})
    ui.notify('neutral', 'Обновление отменено', 'Подготовка остановлена, сайт не изменён.')
    await refreshStatus()
    await loadHistory()
  } catch (e) {
    ui.notify('rose', 'Не удалось отменить', message(e, 'Ошибка запроса'))
  } finally {
    cancelling.value = false
  }
}

/* ── ZIP: выбор, drag&drop и серверная проверка ──────────────────────────── */

function isZip(file: File): boolean {
  return file.name.toLowerCase().endsWith('.zip')
}

async function inspectFile(file: File | null): Promise<void> {
  uploaded.value = null
  uploadFile.value = null
  if (!file) return
  if (!isZip(file)) {
    ui.notify('sun', 'Нужен ZIP-архив', 'Выберите пакет обновления Nabilet с расширением .zip.')
    return
  }

  uploadFile.value = file
  const form = new FormData()
  form.append('file', file)

  uploading.value = true
  error.value = null
  try {
    const res = await upload<Wrapped<PackageInfo>>('/admin/system/update/upload', form)
    uploaded.value = unwrap(res.data)
    ui.notify(
      'mint',
      'Пакет проверен',
      `Версия ${uploaded.value.version}: подпись и хэши файлов ${uploaded.value.files_verified ? 'подтверждены' : 'проверены частично'}.`,
    )
  } catch (e) {
    ui.notify('rose', 'Пакет отклонён', message(e, 'Архив не прошёл проверку'))
  } finally {
    uploading.value = false
  }
}

function onFileChange(event: Event): void {
  const input = event.target as HTMLInputElement
  void inspectFile(input.files?.[0] ?? null)
  input.value = ''
}

function onDrop(event: DragEvent): void {
  dragging.value = false
  const files = event.dataTransfer?.files
  void inspectFile(files && files.length > 0 ? files[0] : null)
}

onMounted(() => {
  void load()
  startPolling()
})

onUnmounted(stopPolling)
</script>

<template>
  <div class="mx-auto max-w-[1100px] space-y-5">
    <NPageHeader
      title="Обновления системы"
      subtitle="Один ZIP-пакет: сервер сам проверит подпись, версию, совместимость и файлы. Прогресс переживает перезагрузку страницы."
      icon="↻"
    >
      <template #actions>
        <NButton variant="secondary" size="sm" :loading="checking" @click="loadCheck(true)">Проверить ленту</NButton>
      </template>
    </NPageHeader>

    <p v-if="error" role="alert" class="surface-card border-rose-500/30 px-4 py-3 text-sm text-rose-400">{{ error }}</p>

    <!-- Лента — необязательный источник. Её сбой не мешает ручному ZIP, но
         причина должна быть видна: иначе «нет обновлений» неотличимо от
         «проверка не удалась». -->
    <p
      v-if="check?.check_status === 'error'"
      role="alert"
      class="surface-card border-rose-500/30 px-4 py-3 text-sm text-rose-400"
    >
      Проверка ленты обновлений не удалась{{ check.reason ? ': ' + check.reason : '.' }}
    </p>

    <!-- Пакет обновления -->
    <section class="surface-card p-5">
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h2 class="text-base font-semibold text-content">Пакет обновления</h2>
          <p class="mt-1 max-w-3xl text-sm text-muted">
            Перетащите или выберите <code class="rounded bg-surface-2 px-1">nabilet-update-X.Y.Z.zip</code>.
            Версия, дата сборки, changelog и совместимость берутся из подписанного манифеста внутри архива.
            Composer, npm, Node и Git на сервере не нужны.
          </p>
        </div>
        <NBadge v-if="uploaded" tone="mint">Пакет проверен</NBadge>
      </div>

      <label
        class="mt-4 flex cursor-pointer flex-col items-center justify-center gap-2 rounded-2xl border-2 border-dashed px-6 py-8 text-center transition"
        :class="dragging ? 'border-brand-500/60 bg-brand-500/5' : 'border-line hover:border-brand-500/40 hover:bg-surface-2'"
        @dragover.prevent="dragging = true"
        @dragleave.prevent="dragging = false"
        @drop.prevent="onDrop"
      >
        <input type="file" accept=".zip,application/zip" class="sr-only" @change="onFileChange" />
        <span class="text-3xl" aria-hidden="true">⇪</span>
        <span class="text-sm font-medium text-content">
          {{ uploading ? 'Проверяем архив…' : uploadFile ? uploadFile.name : 'Перетащите ZIP сюда или нажмите, чтобы выбрать' }}
        </span>
        <span class="text-xs text-subtle">
          {{ uploadFile ? humanSize(uploadFile.size) : 'Файл не покидает ваш сервер: проверка и распаковка идут локально' }}
        </span>
      </label>

      <div v-if="uploaded" class="mt-4 space-y-4">
        <dl class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <div class="rounded-xl border border-line bg-surface-2 px-4 py-3">
            <dt class="text-xs text-subtle">Версия</dt>
            <dd class="mt-1 font-mono text-base font-semibold text-content">{{ uploaded.version }}</dd>
            <dd class="mt-1 text-xs text-subtle">{{ uploaded.released_at ? formatDateTimeLong(uploaded.released_at) : 'дата не указана' }}</dd>
          </div>
          <div class="rounded-xl border border-line bg-surface-2 px-4 py-3">
            <dt class="text-xs text-subtle">Размер архива</dt>
            <dd class="mt-1 text-sm font-medium text-content">{{ humanSize(uploaded.size) }}</dd>
            <dd class="mt-1 font-mono text-xs text-subtle" :title="uploaded.checksum">{{ uploaded.checksum.slice(0, 16) }}…</dd>
          </div>
          <div class="rounded-xl border border-line bg-surface-2 px-4 py-3">
            <dt class="text-xs text-subtle">Канал и сборка</dt>
            <dd class="mt-1 text-sm text-content">{{ uploaded.channel }}</dd>
            <dd class="mt-1 font-mono text-xs text-subtle" :title="uploaded.commit_sha || ''">
              {{ uploaded.commit_sha ? uploaded.commit_sha.slice(0, 12) : 'commit не указан' }}
            </dd>
          </div>
          <div class="rounded-xl border border-line bg-surface-2 px-4 py-3">
            <dt class="text-xs text-subtle">Проверки</dt>
            <dd class="mt-2 flex flex-wrap gap-1.5">
              <NBadge :tone="uploaded.signed ? 'mint' : 'sun'">{{ uploaded.signed ? 'Подпись' : 'Без подписи' }}</NBadge>
              <NBadge :tone="uploaded.files_verified ? 'mint' : 'sun'">{{ uploaded.files_verified ? 'Хэши файлов' : 'Хэши не проверены' }}</NBadge>
            </dd>
          </div>
        </dl>

        <p class="text-xs text-subtle">
          Совместимо с: {{ (uploaded.from_versions ?? []).join(', ') || 'любая более старая версия' }}
        </p>

        <div v-if="uploaded.changes">
          <p class="mb-1.5 text-sm font-medium text-content">Что изменилось</p>
          <pre class="max-h-64 overflow-auto whitespace-pre-wrap rounded-xl border border-line bg-surface-2 p-4 text-sm leading-relaxed text-muted">{{ uploaded.changes }}</pre>
        </div>

        <div class="flex flex-wrap items-center gap-2">
          <NButton variant="primary" size="sm" :disabled="!canStartUpload" @click="openUpdate('upload')">
            Установить {{ uploaded.version }}
          </NButton>
          <span class="text-xs text-subtle">Перед заменой файлов будет создана проверяемая резервная копия.</span>
        </div>
      </div>
    </section>

    <!-- Ход обновления -->
    <section v-if="status" class="surface-card p-5">
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h2 class="text-base font-semibold text-content">Ход обновления</h2>
          <p class="mt-1 text-sm text-muted">
            {{ statusLabel(status) }}
            <span v-if="status.target_version" class="text-subtle"> · цель: {{ status.target_version }}</span>
            <span v-if="status.source" class="text-subtle"> · источник: {{ sourceLabel(status.source) }}</span>
            <span v-if="status.step && active" class="text-subtle"> · {{ status.step }}</span>
          </p>
        </div>
        <NBadge :tone="statusTone(status.status)" :dot="active">{{ statusLabel(status) }}</NBadge>
      </div>

      <div v-if="status.status === 'done'" class="mt-4 rounded-xl border border-mint-500/40 bg-mint-500/10 px-4 py-4">
        <p class="text-base font-semibold text-content">
          Система успешно обновлена до версии {{ status.target_version }}
        </p>
        <dl class="mt-3 grid gap-3 text-xs text-muted sm:grid-cols-2 lg:grid-cols-4">
          <div>
            <dt class="text-subtle">Длительность</dt>
            <dd class="mt-0.5 text-sm text-content">{{ durationLabel(status.duration_seconds) }}</dd>
          </div>
          <div>
            <dt class="text-subtle">Сайт был недоступен</dt>
            <dd class="mt-0.5 text-sm text-content">{{ durationLabel(status.timings?.down_seconds) }}</dd>
          </div>
          <div>
            <dt class="text-subtle">Commit</dt>
            <dd class="mt-0.5 font-mono text-xs text-content" :title="status.installed_commit || ''">
              {{ status.installed_commit ? status.installed_commit.slice(0, 12) : 'не определён' }}
            </dd>
          </div>
          <div>
            <dt class="text-subtle">Резервная копия</dt>
            <dd class="mt-0.5 text-sm text-content">{{ backupLabel(status.backup_status) }}</dd>
          </div>
          <div>
            <dt class="text-subtle">Завершено</dt>
            <dd class="mt-0.5 text-sm text-content">{{ status.finished_at ? formatDateTimeLong(status.finished_at) : '—' }}</dd>
          </div>
        </dl>
        <a
          href="#/admin"
          class="mt-4 inline-flex h-9 items-center rounded-md bg-surface-3 px-3 text-sm font-medium text-content transition hover:bg-surface-2"
        >
          Перейти в панель управления
        </a>
      </div>

      <ol v-if="status.steps?.length" class="mt-4 grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
        <li
          v-for="(stage, index) in status.steps"
          :key="stage.key"
          class="flex items-start gap-2 rounded-lg border px-3 py-2 text-xs"
          :class="stage.state === 'done'
            ? 'border-mint-500/40 bg-mint-500/10 text-content'
            : stage.state === 'active'
              ? 'border-sun-500/40 bg-sun-500/10 text-content'
              : stage.state === 'failed' || stage.state === 'rolled_back'
                ? 'border-rose-500/40 bg-rose-500/10 text-content'
                : 'border-line text-subtle'"
        >
          <span class="grid h-5 w-5 flex-none place-items-center rounded-full border border-current text-2xs">
            {{ stage.state === 'done' ? '✓' : stage.state === 'failed' ? '!' : index + 1 }}
          </span>
          <span class="min-w-0">
            <span class="block truncate">{{ stage.label }}</span>
            <span v-if="stage.detail" class="block truncate font-mono text-2xs opacity-70">{{ stage.detail }}</span>
          </span>
        </li>
      </ol>

      <div v-if="status.error" role="alert" class="mt-4 rounded-xl border border-rose-500/30 bg-rose-500/10 px-4 py-3 text-sm text-rose-300">
        {{ status.error }}
      </div>

      <div v-if="recoveryRequired" role="alert" class="mt-3 rounded-xl border border-rose-500/30 bg-rose-500/10 px-4 py-3 text-sm leading-relaxed text-rose-200">
        <p class="font-semibold">Сайт остаётся в режиме обслуживания.</p>
        <p class="mt-1">
          Посмотрите <code class="rounded bg-rose-500/10 px-1">docs/EMERGENCY-RESTORE.md</code> и
          <code class="rounded bg-rose-500/10 px-1">/maintenance.php</code>: там статус и точные шаги.
          Не возвращайте продажи, пока база и файлы не сверены с резервной копией.
        </p>
      </div>

      <div v-if="status.started_at || status.finished_at" class="mt-4 flex flex-wrap gap-x-5 gap-y-1 text-xs text-subtle">
        <span v-if="status.started_at">Начато: {{ formatDateTimeLong(status.started_at) }}</span>
        <span v-if="status.finished_at">Завершено: {{ formatDateTimeLong(status.finished_at) }}</span>
        <span v-if="status.maintenance">Режим обслуживания включён</span>
      </div>

      <div class="mt-4 flex flex-wrap gap-2">
        <NButton v-if="canCancel" variant="secondary" size="sm" :loading="cancelling" @click="cancelUpdate">Отмена</NButton>
        <NButton v-if="canRollback" variant="danger" size="sm" @click="openRollback">Откатить</NButton>
        <NButton v-if="!active" variant="secondary" size="sm" @click="refreshStatus">Обновить статус</NButton>
      </div>

      <p v-if="status.status === 'failed_after_swap'" class="mt-3 text-xs leading-relaxed text-sun-400">
        База данных может быть частично изменена: откат возвращает только код. Перед возвратом продаж
        проверьте миграции и страховочную копию.
      </p>

      <details class="mt-4 rounded-xl border border-line bg-surface-2 px-4 py-3">
        <summary class="cursor-pointer text-xs font-medium text-muted">Технический журнал</summary>
        <pre class="mt-2 max-h-64 overflow-auto whitespace-pre-wrap font-mono text-2xs text-subtle">{{ prettyStatus }}</pre>
      </details>
    </section>

    <!-- Лента: необязательный альтернативный источник -->
    <section v-if="check?.available" class="surface-card p-5">
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h2 class="text-base font-semibold text-content">Доступно в ленте</h2>
          <p class="mt-1 text-sm text-muted">Версия {{ check.available.version }} · {{ humanSize(check.available.size_bytes) }}</p>
        </div>
        <NButton variant="secondary" size="sm" :disabled="!canStartFeed" @click="openUpdate('feed')">
          Обновить из ленты
        </NButton>
      </div>
      <p v-if="check.executor_message" class="mt-3 text-sm" :class="check.executor_ready ? 'text-muted' : 'text-rose-400'">
        {{ check.executor_message }}
      </p>
      <pre v-if="check.available.changelog" class="mt-3 max-h-64 overflow-auto whitespace-pre-wrap rounded-xl border border-line bg-surface-2 p-4 text-sm leading-relaxed text-muted">{{ check.available.changelog }}</pre>
    </section>

    <!-- История -->
    <section class="surface-card">
      <header class="border-b border-line px-5 py-3">
        <h2 class="text-sm font-semibold text-content">История обновлений ({{ history.length }})</h2>
      </header>
      <p v-if="loading" class="px-5 py-6 text-sm text-subtle">Загрузка…</p>
      <p v-else-if="history.length === 0" class="px-5 py-8 text-center text-sm text-subtle">Обновлений пока не было.</p>
      <div v-else class="overflow-x-auto">
        <table class="w-full text-sm">
          <thead class="bg-surface-2 text-left text-xs uppercase tracking-wide text-subtle">
            <tr>
              <th class="p-3">Версии</th>
              <th class="p-3">Статус</th>
              <th class="p-3">Источник</th>
              <th class="p-3">Начало</th>
              <th class="p-3">Конец</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="item in history" :key="item.id" class="border-t border-line align-top">
              <td class="p-3 font-mono text-xs text-content">{{ item.from_version }} → {{ item.to_version }}</td>
              <td class="p-3">
                <NBadge :tone="statusTone(item.status)">{{ STATUS_LABELS[item.status] ?? item.status }}</NBadge>
                <p v-if="item.error" class="mt-1 max-w-md text-xs text-rose-400">{{ item.error }}</p>
              </td>
              <td class="p-3 text-xs text-subtle">{{ sourceLabel(item.source) }}</td>
              <td class="p-3 text-xs text-subtle">{{ item.started_at ? formatDateTimeLong(item.started_at) : '—' }}</td>
              <td class="p-3 text-xs text-subtle">{{ item.finished_at ? formatDateTimeLong(item.finished_at) : '—' }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>

    <NModal v-model:open="updateModalOpen" title="Подтвердить обновление" :destructive="true">
      <div class="space-y-4">
        <p class="text-sm text-content">
          <template v-if="pendingSource === 'upload'">
            Будет установлена версия <code class="rounded bg-surface-2 px-1">{{ uploaded?.version }}</code>
            из проверенного ZIP-пакета.
          </template>
          <template v-else>
            Будет установлена версия <code class="rounded bg-surface-2 px-1">{{ check?.available?.version }}</code>
            из ленты обновлений.
          </template>
          Перед заменой файлов создаётся проверяемая резервная копия; после неё — миграции и проверка сайта.
        </p>
        <p class="rounded-xl border border-sun-500/30 bg-sun-500/10 px-4 py-3 text-sm text-sun-400">
          Страницу можно закрыть: обновление продолжает сервер. После возвращения статус загрузится сам.
        </p>
        <div class="flex justify-end gap-2">
          <NButton variant="ghost" size="sm" @click="updateModalOpen = false">Отмена</NButton>
          <NButton variant="danger" size="sm" :disabled="starting" :loading="starting" @click="confirmUpdate">
            Установить
          </NButton>
        </div>
      </div>
    </NModal>

    <NModal v-model:open="rollbackModalOpen" title="Откатить обновление" :destructive="true">
      <div class="space-y-4">
        <p class="text-sm text-content">
          Будет восстановлен код предыдущей версии из журнала обновления и проверен по контрольным суммам.
          База данных автоматически не откатывается: если миграции уже применялись, сначала нужно восстановить БД.
        </p>
        <div class="flex justify-end gap-2">
          <NButton variant="ghost" size="sm" @click="rollbackModalOpen = false">Отмена</NButton>
          <NButton variant="danger" size="sm" :disabled="rollingBack" :loading="rollingBack" @click="confirmRollback">
            Откатить
          </NButton>
        </div>
      </div>
    </NModal>
  </div>
</template>
