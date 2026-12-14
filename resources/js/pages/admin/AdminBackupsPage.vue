<script setup lang="ts">
/**
 * Бэкапы: подключение Яндекс.Диска, запуск и скачивание копий.
 *
 * Тяжёлая работа (mysqldump, zip, загрузка) уходит в очередь — кнопка только
 * ставит задачу, а результат виден в статусе последнего запуска. Так страница
 * не умирает по таймауту шаред-хостинга.
 *
 * Токен OAuth приходит с Яндекса во фрагменте URL и обрабатывается отдельной
 * страницей /admin/backups/oauth; здесь токен НИКОГДА не отображается.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import NButton from '@/components/ui/NButton.vue'
import NInput from '@/components/ui/NInput.vue'
import NBadge from '@/components/ui/NBadge.vue'
import NCheckbox from '@/components/ui/NCheckbox.vue'
import NPageHeader from '@/components/ui/NPageHeader.vue'
import NSelect from '@/components/ui/NSelect.vue'
import { get, send, upload } from '@/lib/api'
import { useUiStore } from '@/stores/ui'
import { humanSize } from '@/lib/format'

interface BackupFile {
  name: string
  size: number
  modified_at: number
}

interface BackupCheck {
  status: 'ok' | 'warning' | 'error'
  message?: string
  last_backup?: string
  age_hours?: number
  file?: string
}

interface BackupSettings {
  client_id: string
  callback_url: string
  backups_path: string
  connected: boolean
  connected_from_db: boolean
  connected_at: string | null
  last_run: {
    status: string | null
    mode: string | null
    at: string | null
    message: string | null
  }
}

interface BackupSchedule {
  enabled: boolean
  frequency: 'hourly' | 'every_6_hours' | 'daily' | 'weekly'
  time: string
  weekday: number
  mode: 'db' | 'files' | 'full'
  location: 'local' | 'yandex'
  keep: number
  encrypt: boolean
  verify: boolean
  notify_email: string
  updated_at: string | null
  frequency_labels: Record<string, string>
  token_configured: boolean
}

interface RestoreDetails {
  file: string
  type: string
  source: string
  created_at: string | null
  size: number
  ok: boolean
  targets: string[]
  checks: Array<{ name: string; ok: boolean; detail: string }>
  manifest: Record<string, unknown> | null
  warnings: string[]
}

interface RestoreStatus {
  state: 'running' | 'done' | 'failed'
  file: string | null
  target: string | null
  started_at?: string | null
  finished_at?: string | null
  result?: {
    restored_database?: boolean
    restored_files?: boolean
    config_included?: boolean
  } | null
  error?: string | null
  next_action?: string | null
  rollback?: string | null
  verification?: string | null
  progress?: {
    percent: number
    stage: string | null
    stage_label: string | null
    stages: Array<[string, string, 'pending' | 'running' | 'done' | 'failed', string]>
  } | null
}

const MODES = [
  { value: 'db', label: 'Только база данных', hint: 'Ежедневно. Самое ценное: заказы, билеты, оплаты. Быстро и надёжно.' },
  { value: 'files', label: 'Только файлы', hint: 'Афиши, галереи, загруженные документы и конфигурация (.env — только при шифровании).' },
  { value: 'full', label: 'База + файлы', hint: 'Один архив со всем. Дольше, но восстанавливается одной копией.' },
] as const

type Mode = typeof MODES[number]['value']

const ui = useUiStore()

const files = ref<BackupFile[]>([])
const remote = ref<Array<{ name: string; path: string }>>([])
const check = ref<BackupCheck | null>(null)
const settings = ref<BackupSettings | null>(null)
const schedule = ref<BackupSchedule | null>(null)
const savingSchedule = ref(false)
const loading = ref(true)
const error = ref<string | null>(null)

const selectedMode = ref<Mode>('db')
const storageLocation = ref<'auto' | 'local'>('auto')
const starting = ref(false)
const testing = ref(false)
const downloading = ref<string | null>(null)
const diskDownloading = ref<string | null>(null)
const clientIdDraft = ref('')

const restoreModal = ref<{ details: RestoreDetails; targets: string[]; fromImport?: boolean } | null>(null)
const restoreTarget = ref<string>('full')
const restoreAccepted = ref(false)
const restoring = ref(false)
const restoreStatus = ref<RestoreStatus | null>(null)
const importFile = ref<File | null>(null)
const importing = ref(false)
const emergencyStatus = ref<{ enabled: boolean; url: string; expires_at?: number | null } | null>(null)
const emergencyLink = ref<string | null>(null)
const emergencyToggling = ref(false)

const connected = computed(() => settings.value?.connected ?? false)
const lastRun = computed(() => settings.value?.last_run ?? null)

const frequencyOptions = computed(() =>
  Object.entries(schedule.value?.frequency_labels ?? {}).map(([value, label]) => ({ value, label })),
)
const modeOptions = [
  { value: 'db', label: 'Только база данных' },
  { value: 'files', label: 'Только файлы' },
  { value: 'full', label: 'База + файлы' },
]
const locationOptions = [
  { value: 'local', label: 'Локально на сервере' },
  { value: 'yandex', label: 'Яндекс.Диск' },
]
const weekdayOptions = [
  { value: '1', label: 'Понедельник' },
  { value: '2', label: 'Вторник' },
  { value: '3', label: 'Среда' },
  { value: '4', label: 'Четверг' },
  { value: '5', label: 'Пятница' },
  { value: '6', label: 'Суббота' },
  { value: '7', label: 'Воскресенье' },
]

async function load(): Promise<void> {
  loading.value = true
  error.value = null
  try {
    const [list, status, cfg, sched] = await Promise.all([
      get<BackupFile[]>('/admin/backups'),
      get<unknown>('/admin/system/status'),
      get<BackupSettings>('/admin/backups/settings'),
      get<BackupSchedule>('/admin/backups/schedule'),
    ])
    files.value = list.data
    check.value = (status as { checks?: { last_backup?: BackupCheck } }).checks?.last_backup ?? null
    settings.value = cfg.data
    schedule.value = sched.data
    clientIdDraft.value = cfg.data.client_id
    if (connected.value) {
      void loadRemote()
    }
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Не удалось загрузить данные бэкапов'
  } finally {
    loading.value = false
  }
}

async function saveSchedule(): Promise<void> {
  if (!schedule.value) return
  savingSchedule.value = true
  try {
    const res = await send<BackupSchedule>('/admin/backups/schedule', 'PUT', {
      enabled: schedule.value.enabled,
      frequency: schedule.value.frequency,
      time: schedule.value.time,
      weekday: schedule.value.weekday,
      mode: schedule.value.mode,
      location: schedule.value.location,
      keep: schedule.value.keep,
      encrypt: schedule.value.encrypt,
      verify: schedule.value.verify,
      notify_email: schedule.value.notify_email,
    })
    schedule.value = res.data
    ui.notify('mint', 'Расписание сохранено', 'Планировщик применит его при следующем запуске cron.')
  } catch (e) {
    ui.notify('rose', 'Не удалось сохранить расписание', e instanceof Error ? e.message : String(e))
  } finally {
    savingSchedule.value = false
  }
}

async function loadRemote(): Promise<void> {
  try {
    const res = await get<Array<{ name: string; path: string }>>('/admin/backups/remote')
    remote.value = res.data
  } catch {
    remote.value = [] // удалённый список — не блокер страницы
  }
}

async function saveClientId(): Promise<void> {
  try {
    const res = await send<BackupSettings>('/admin/backups/yandex/client', 'POST', {
      client_id: clientIdDraft.value.trim(),
    })
    settings.value = res.data
    ui.notify('mint', 'ClientID сохранён', 'Теперь откройте ссылку подключения ниже.')
  } catch (e) {
    ui.notify('rose', 'Не удалось сохранить', e instanceof Error ? e.message : String(e))
  }
}

/** Implicit flow Яндекс OAuth: токен придёт во фрагменте на /admin/backups/oauth. */
async function connect(): Promise<void> {
  if (!clientIdDraft.value.trim()) {
    ui.notify('sun', 'Нужен ClientID', 'Сначала сохраните ClientID приложения Яндекс OAuth.')
    return
  }
  await saveClientId()
  const state = Array.from(crypto.getRandomValues(new Uint8Array(16)))
    .map((b) => b.toString(16).padStart(2, '0')).join('')
  sessionStorage.setItem('nabilet_yandex_oauth_state', state)
  const redirect = settings.value?.callback_url ?? `${window.location.origin}/admin/backups/oauth`
  const url = new URL('https://oauth.yandex.ru/authorize')
  url.searchParams.set('response_type', 'token')
  url.searchParams.set('client_id', clientIdDraft.value.trim())
  url.searchParams.set('redirect_uri', redirect)
  url.searchParams.set('state', state)
  window.location.assign(url.toString())
}

async function testConnection(): Promise<void> {
  testing.value = true
  try {
    const res = await get<{ ok: boolean; error: string | null }>('/admin/backups/yandex/test')
    if (res.data.ok) ui.notify('mint', 'Соединение работает', 'Токен принят Яндекс.Диском.')
    else ui.notify('rose', 'Проверка не прошла', res.data.error ?? 'Неизвестная ошибка')
  } catch (e) {
    ui.notify('rose', 'Проверка не прошла', e instanceof Error ? e.message : String(e))
  } finally {
    testing.value = false
  }
}

async function disconnect(): Promise<void> {
  if (!window.confirm('Отключить Яндекс.Диск? Запланированные бэкапы остановятся.')) return
  try {
    const res = await send<BackupSettings>('/admin/backups/yandex/disconnect', 'POST', {})
    settings.value = res.data
    remote.value = []
    ui.notify('sun', 'Диск отключён', 'Токен удалён из базы.')
  } catch (e) {
    ui.notify('rose', 'Не удалось отключить', e instanceof Error ? e.message : String(e))
  }
}

async function startBackup(): Promise<void> {
  starting.value = true
  try {
    const res = await send<{ message: string }>('/admin/backups/run', 'POST', {
      mode: selectedMode.value,
      location: storageLocation.value,
    })
    ui.notify('mint', 'Бэкап в очереди', res.data.message)
    await load()
  } catch (e) {
    ui.notify('rose', 'Не удалось поставить задачу', e instanceof Error ? e.message : String(e))
  } finally {
    starting.value = false
  }
}

async function downloadFromDisk(item: { path: string; name: string }): Promise<void> {
  diskDownloading.value = item.name
  try {
    await send<{ name: string; size: number }>('/admin/backups/yandex/download', 'POST', { path: item.path })
    ui.notify('mint', 'Скачано с Диска', 'Копия сохранена в локальных. Проверить и восстановить можно из списка ниже.')
    await load()
    await loadRemote()
  } catch (e) {
    ui.notify('rose', 'Не удалось скачать с Диска', e instanceof Error ? e.message : String(e))
  } finally {
    diskDownloading.value = null
  }
}

async function copy(text: string, label: string): Promise<void> {
  try {
    await navigator.clipboard.writeText(text)
    ui.notify('mint', 'Скопировано', label)
  } catch {
    ui.notify('sun', 'Скопируйте вручную', text)
  }
}

function modified(ts: number): string {
  return new Date(ts * 1000).toLocaleString('ru-RU')
}

function tone(s?: string): 'mint' | 'sun' | 'rose' | 'neutral' {
  if (s === 'ok' || s === 'success') return 'mint'
  if (s === 'warning' || s === 'queued') return 'sun'
  if (s === 'error' || s === 'failed') return 'rose'
  return 'neutral'
}

async function download(name: string): Promise<void> {
  downloading.value = name
  try {
    const token = localStorage.getItem('nabilet_admin_token')
    const res = await fetch(`/api/v1/admin/backups/${encodeURIComponent(name)}`, {
      headers: token ? { Authorization: `Bearer ${token}` } : {},
    })
    if (!res.ok) throw new Error(`HTTP ${res.status}`)
    const blob = await res.blob()
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = url
    a.download = name
    document.body.appendChild(a)
    a.click()
    a.remove()
    URL.revokeObjectURL(url)
  } catch (e) {
    ui.notify('rose', 'Не удалось скачать', e instanceof Error ? e.message : String(e))
  } finally {
    downloading.value = null
  }
}

function typeLabel(type: string): string {
  return type === 'database' ? 'Только база данных' : type === 'files' ? 'Только файлы' : type === 'full' ? 'База + файлы' : type
}

/** Шаг «Проверить»: сервер читает состав копии до показа модалки. */
async function openRestore(f: BackupFile): Promise<void> {
  try {
    const res = await get<RestoreDetails>(`/admin/backups/${encodeURIComponent(f.name)}/details`)
    showRestoreDetails(res.data)
  } catch (e) {
    ui.notify('rose', 'Не удалось проверить копию', e instanceof Error ? e.message : String(e))
  }
}

function showRestoreDetails(d: RestoreDetails): void {
  const targets = d.targets ?? []
  if (targets.length === 0) {
    ui.notify('sun', 'Неизвестный тип копии', 'Этот файл не похож на бэкап Nabilet.')
    return
  }
  restoreTarget.value = targets.includes('full') ? 'full' : targets[0]
  restoreAccepted.value = false
  restoreModal.value = { details: d, targets }
}

async function confirmRestore(): Promise<void> {
  if (!restoreModal.value || !restoreModal.value.details.ok || !restoreAccepted.value || restoring.value) return
  restoring.value = true
  try {
    await send(`/admin/backups/${encodeURIComponent(restoreModal.value.details.file)}/restore`, 'POST', {
      target: restoreTarget.value,
      confirm: 'RESTORE',
    })
    ui.notify('sun', 'Восстановление запущено', 'Сайт временно на паузе. Результат появится в статусе.')
    restoreModal.value = null
    await loadRestoreStatus()
    if (restoreStatus.value?.state === 'running') {
      startRestorePolling()
    }
  } catch (e) {
    ui.notify('rose', 'Не удалось запустить восстановление', e instanceof Error ? e.message : String(e))
  } finally {
    restoring.value = false
  }
}

async function loadRestoreStatus(): Promise<void> {
  try {
    const res = await get<RestoreStatus>('/admin/backups/restore-status')
    restoreStatus.value = res.data
  } catch {
    restoreStatus.value = null
  }
}

// Пока восстановление идёт, опрашиваем статус (этапы и проценты лежат на
// диске, поэтому опрос переживает перезагрузку страницы).
let restorePollTimer: ReturnType<typeof setInterval> | null = null

function startRestorePolling(): void {
  stopRestorePolling()
  restorePollTimer = setInterval(() => {
    void loadRestoreStatus().then(() => {
      if (restoreStatus.value?.state !== 'running') {
        stopRestorePolling()
      }
    })
  }, 2500)
}

function stopRestorePolling(): void {
  if (restorePollTimer) {
    clearInterval(restorePollTimer)
    restorePollTimer = null
  }
}

async function loadEmergencyStatus(): Promise<void> {
  try {
    const res = await get<{ enabled: boolean; url: string; expires_at?: number | null }>('/admin/backups/emergency')
    emergencyStatus.value = res.data
  } catch {
    emergencyStatus.value = null
  }
}

async function toggleEmergency(): Promise<void> {
  if (emergencyToggling.value || !emergencyStatus.value) return
  const next = !emergencyStatus.value.enabled
  if (next && !window.confirm('Включить аварийный интерфейс восстановления /emergency-restore.php? Доступ будет по одноразовому ключу с ограниченным сроком, после восстановления режим отключится сам.')) return
  emergencyToggling.value = true
  try {
    const res = await send<{ enabled: boolean; url: string; expires_at: number | null; notice: string }>(
      '/admin/backups/emergency',
      'POST',
      { enabled: next },
    )
    emergencyStatus.value = { enabled: res.data.enabled, url: '/emergency-restore.php', expires_at: res.data.expires_at }
    emergencyLink.value = res.data.enabled ? res.data.url : null
    ui.notify('mint', res.data.enabled ? 'Аварийный режим включён' : 'Аварийный режим отключён', res.data.notice)
  } catch (e) {
    ui.notify('rose', 'Не удалось переключить режим', e instanceof Error ? e.message : String(e))
  } finally {
    emergencyToggling.value = false
  }
}

function onImportFileChange(event: Event): void {
  const input = event.target as HTMLInputElement
  importFile.value = input.files?.[0] ?? null
}

async function importArchive(): Promise<void> {
  if (!importFile.value || importing.value) return
  importing.value = true
  try {
    const form = new FormData()
    form.append('file', importFile.value)
    const res = await upload<{ file: string; type: string; targets: string[]; ok: boolean }>('/admin/backups/import', form)
    if (!res.data.ok || !res.data.targets?.length) {
      ui.notify('rose', 'Архив не пригоден', 'Файл не прошёл проверку или не является резервной копией Nabilet.')
      return
    }
    const checked = await get<RestoreDetails>(`/admin/backups/${encodeURIComponent(res.data.file)}/details`)
    showRestoreDetails(checked.data)
    if (restoreModal.value) restoreModal.value.fromImport = true
    ui.notify('mint', 'Архив загружен', 'Проверьте содержимое и подтвердите восстановление.')
  } catch (e) {
    ui.notify('rose', 'Не удалось загрузить архив', e instanceof Error ? e.message : String(e))
  } finally {
    importing.value = false
  }
}

onMounted(() => {
  void load()
  void loadRestoreStatus().then(() => {
    if (restoreStatus.value?.state === 'running') {
      startRestorePolling()
    }
  })
  void loadEmergencyStatus()
})

onBeforeUnmount(() => {
  stopRestorePolling()
})
</script>

<template>
  <div class="mx-auto max-w-[1100px]">
    <NPageHeader
      title="Бэкапы"
      subtitle="Резервные копии в внешнем хранилище: подключение Яндекс.Диска, запуск, статус и скачивание."
    />

    <p v-if="error" role="alert" class="surface-card mt-5 border-rose-500/30 px-4 py-3 text-sm text-rose-400">{{ error }}</p>

    <!-- Подключение Яндекс.Диска -->
    <section class="surface-card mt-5 p-5">
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h2 class="text-base font-semibold text-content">Яндекс.Диск</h2>
          <p class="mt-1 text-sm text-muted">
            Внешнее хранилище — копия на том же сервере не защищает от его отказа.
          </p>
        </div>
        <NBadge :tone="connected ? 'mint' : 'rose'">
          {{ connected ? 'Подключён' : 'Не подключён' }}
        </NBadge>
      </div>

      <div class="mt-4 grid gap-4 sm:grid-cols-2">
        <NInput v-model="clientIdDraft" label="ClientID приложения Яндекс OAuth" placeholder="1234567890" />
        <div>
          <p class="mb-1.5 text-sm font-medium text-content">Redirect URI (вставьте в настройках приложения)</p>
          <div class="flex items-center gap-2">
            <code class="min-w-0 flex-1 truncate rounded-lg bg-surface-2 px-3 py-2.5 text-xs text-content">
              {{ settings?.callback_url ?? '—' }}
            </code>
            <NButton variant="ghost" size="sm" @click="copy(settings?.callback_url ?? '', 'Redirect URI')">Копировать</NButton>
          </div>
        </div>
      </div>

      <div class="mt-4 flex flex-wrap gap-2">
        <NButton variant="primary" :disabled="starting" @click="connect">
          {{ connected ? 'Переподключить' : 'Подключить Диск' }}
        </NButton>
        <NButton variant="secondary" :disabled="testing || !connected" @click="testConnection">
          {{ testing ? 'Проверяем…' : 'Проверить соединение' }}
        </NButton>
        <NButton v-if="connected" variant="ghost" @click="disconnect">Отключить</NButton>
      </div>

      <details class="group mt-5 rounded-xl border border-line">
        <summary class="cursor-pointer list-none px-4 py-3 text-sm font-medium text-content">
          Пошаговая инструкция: как получить ClientID и токен
          <span class="float-right text-subtle transition group-open:rotate-180">▾</span>
        </summary>
        <ol class="space-y-2 border-t border-line px-4 py-4 text-sm leading-relaxed text-muted">
          <li>1. Откройте <a class="text-brand-300 underline" href="https://oauth.yandex.ru/client/new" target="_blank" rel="noopener">Яндекс OAuth → Создать приложение</a> и войдите в аккаунт Яндекса, под которым будет Диск.</li>
          <li>2. Назовите приложение (например, «NABILET бэкапы»), выберите «Веб-сервисы» и в поле <b>Callback URI</b> вставьте Redirect URI выше — точно, без slash на конце.</li>
          <li>3. В правах приложения включите доступ к <b>Яндекс.Диску</b> (чтение и запись файлов). Сохраните приложение.</li>
          <li>4. Скопируйте <b>ClientID</b> из карточки приложения в поле выше.</li>
          <li>5. Нажмите «Подключить Диск» — откроется страница Яндекса. Разрешите доступ; браузер вернётся сюда с токеном, который сохранится в зашифрованном виде.</li>
          <li>6. Проверьте соединение кнопкой «Проверить соединение».</li>
          <li>7. При желании задайте папку на Диске (настройка <code>YANDEX_DISK_BACKUPS_PATH</code> в .env, по умолчанию <code>/backups</code>).</li>
          <li>8. Официальная документация: <a class="text-brand-300 underline" href="https://yandex.ru/dev/disk/api/" target="_blank" rel="noopener">Yandex Disk API</a>, <a class="text-brand-300 underline" href="https://yandex.ru/dev/oauth/doc/dg/concepts/about.html" target="_blank" rel="noopener">Yandex OAuth</a>.</li>
        </ol>
      </details>
    </section>

    <!-- Создание бэкапа -->
    <section class="surface-card mt-5 p-5">
      <h2 class="text-base font-semibold text-content">Создать бэкап</h2>
      <p class="mt-1 text-sm text-muted">Задача уходит в очередь: страница не ждёт окончания mysqldump.</p>

      <div class="mt-4 space-y-2">
        <label v-for="m in MODES" :key="m.value"
               class="flex cursor-pointer items-start gap-3 rounded-xl border p-3 transition"
               :class="selectedMode === m.value ? 'border-brand-500 bg-brand-500/10' : 'border-line hover:bg-surface-2'">
          <input v-model="selectedMode" type="radio" name="backup-mode" :value="m.value" class="mt-1 accent-brand-500" />
          <span>
            <span class="block text-sm font-medium text-content">{{ m.label }}</span>
            <span class="block text-xs text-subtle">{{ m.hint }}</span>
          </span>
        </label>
      </div>

      <div class="mt-4 rounded-xl border border-line p-3">
        <p class="text-sm font-medium text-content">Место хранения</p>
        <div class="mt-2 flex flex-wrap gap-2">
          <label class="flex cursor-pointer items-center gap-2 rounded-lg border px-3 py-2 text-sm"
                 :class="storageLocation === 'auto' ? 'border-brand-500 bg-brand-500/10' : 'border-line'">
            <input type="radio" v-model="storageLocation" value="auto" class="accent-brand-500" />
            На Яндекс.Диск (если подключён)
          </label>
          <label class="flex cursor-pointer items-center gap-2 rounded-lg border px-3 py-2 text-sm"
                 :class="storageLocation === 'local' ? 'border-brand-500 bg-brand-500/10' : 'border-line'">
            <input type="radio" v-model="storageLocation" value="local" class="accent-brand-500" />
            Только локально
          </label>
        </div>
        <p class="mt-2 text-xs text-subtle">
          Локальная копия не требует Яндекс.Диска, но остаётся на том же сервере.
        </p>
      </div>

      <div class="mt-4 flex flex-wrap items-center gap-3">
        <NButton variant="primary" :disabled="starting" @click="startBackup">
          {{ starting ? 'Отправляем…' : 'Создать бэкап' }}
        </NButton>
        <span v-if="storageLocation === 'auto' && !connected" class="text-xs text-sun-400">Диск не подключён — выберите «Только локально»</span>
      </div>

      <div v-if="lastRun?.status" class="mt-4 rounded-xl border border-line bg-surface-2 px-4 py-3">
        <div class="flex flex-wrap items-center gap-2">
          <span class="text-sm text-content">Последний запуск</span>
          <NBadge :tone="tone(lastRun.status)">{{ lastRun.status }}</NBadge>
          <span v-if="lastRun.mode" class="text-xs text-subtle">режим: {{ lastRun.mode }}</span>
          <span v-if="lastRun.at" class="text-xs text-subtle">{{ lastRun.at }}</span>
        </div>
        <p v-if="lastRun.message" class="mt-2 max-h-32 overflow-auto whitespace-pre-wrap text-xs text-muted">
          {{ lastRun.message }}
        </p>
      </div>

      <div class="mt-5 rounded-xl border border-line px-4 py-3 text-xs leading-relaxed text-subtle">
        <b class="text-content">Практика бэкапов (3-2-1):</b> три копии, на двух разных носителях, одна — вне сервера.
        Дамп БД — ежедневно (RPO ≈ сутки), полный архив — раз в неделю, ротация 7–30 копий.
        Шифрование задаётся ключом <code>NABILET_BACKUP_ENCRYPTION_KEY</code>; без него файл <code>.env</code> НЕ попадает в архив.
        Главное — регулярно проверять восстановление: бэкап, который ни разу не восстанавливали, считается отсутствующим.
      </div>
    </section>

    <!-- Расписание -->
    <section v-if="schedule" class="surface-card mt-5 p-5">
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h2 class="text-base font-semibold text-content">Расписание</h2>
          <p class="mt-1 text-sm text-muted">Планировщик читает эти настройки при каждом запуске cron — деплой не нужен.</p>
        </div>
        <NBadge :tone="schedule.enabled ? 'mint' : 'sun'">{{ schedule.enabled ? 'Включено' : 'Выключено' }}</NBadge>
      </div>

      <NCheckbox v-model="schedule.enabled" class="mt-4" label="Автоматические резервные копии"
                 description="Выключение останавливает только плановые копии; ручной запуск продолжает работать." />

      <div class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
        <NSelect v-model="schedule.frequency" label="Частота" :options="frequencyOptions" />
        <NInput v-model="schedule.time" label="Время (HH:MM)" placeholder="03:00" />
        <NSelect v-if="schedule.frequency === 'weekly'" :model-value="String(schedule.weekday)"
                 label="День недели" :options="weekdayOptions"
                 @update:model-value="(v: string) => { if (schedule) schedule.weekday = Number(v) }" />
        <NSelect v-model="schedule.mode" label="Что копировать" :options="modeOptions" />
        <NSelect v-model="schedule.location" label="Место хранения" :options="locationOptions" />
        <NInput v-model.number="schedule.keep" type="number" label="Сколько копий хранить" hint="0 — только самая свежая" />
      </div>

      <div class="mt-4 grid gap-4 sm:grid-cols-2">
        <NCheckbox v-model="schedule.encrypt" label="Шифровать копии"
                   description="Требует NABILET_BACKUP_ENCRYPTION_KEY; без ключа копия создаётся открытой с предупреждением." />
        <NCheckbox v-model="schedule.verify" label="Проверять копию после создания"
                   description="Скачивает выгруженный файл и прогоняет проверки восстановления. Дольше, но ловит повреждение при передаче." />
      </div>

      <div class="mt-4 max-w-md">
        <NInput v-model="schedule.notify_email" type="email" label="E-mail для уведомлений"
                placeholder="admin@example.com" hint="Письмо об успехе/ошибке; пусто — без уведомлений" />
      </div>

      <p v-if="schedule.location === 'yandex' && !schedule.token_configured" class="mt-3 text-xs text-sun-400">
        Яндекс.Диск не подключён — сохранение с этим местом будет отклонено.
      </p>

      <div class="mt-4 flex flex-wrap items-center gap-3">
        <NButton variant="primary" :disabled="savingSchedule" @click="saveSchedule">
          {{ savingSchedule ? 'Сохраняем…' : 'Сохранить расписание' }}
        </NButton>
        <span v-if="schedule.updated_at" class="text-xs text-subtle">Обновлено: {{ schedule.updated_at }}</span>
      </div>
    </section>

    <!-- Статус и локальные копии -->
    <section class="surface-card mt-5 p-5">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h2 class="text-sm font-semibold text-content">Последняя резервная копия</h2>
          <p v-if="check?.last_backup" class="mt-1 text-xs text-subtle">
            {{ check.last_backup }} · {{ check.age_hours }} ч назад · {{ check.file }}
          </p>
          <p v-else class="mt-1 text-xs text-subtle">{{ check?.message ?? 'Сведения загружаются…' }}</p>
        </div>
        <NBadge :tone="tone(check?.status)">
          {{ check?.status === 'ok' ? 'Свежая' : check?.status === 'warning' ? 'Устарела' : 'Нет данных' }}
        </NBadge>
      </div>
      <div class="mt-4"><NButton variant="ghost" size="sm" @click="load">Обновить</NButton></div>
    </section>

    <section class="surface-card mt-5">
      <header class="border-b border-line px-5 py-3">
        <h2 class="text-sm font-semibold text-content">Локальные копии ({{ files.length }})</h2>
      </header>
      <p v-if="loading" class="px-5 py-6 text-sm text-subtle">Загрузка…</p>
      <div v-else-if="files.length === 0" class="px-5 py-8 text-center text-sm text-subtle">
        Локальных копий пока нет.
      </div>
      <ul v-else class="divide-y divide-line">
        <li v-for="f in files" :key="f.name" class="flex flex-wrap items-center gap-3 px-5 py-3">
          <span class="min-w-0 flex-1 truncate font-mono text-xs text-content">{{ f.name }}</span>
          <span class="text-xs text-subtle">{{ humanSize(f.size) }}</span>
          <span class="text-xs text-subtle">{{ modified(f.modified_at) }}</span>
          <NButton variant="secondary" size="sm" :disabled="downloading === f.name" @click="download(f.name)">
            {{ downloading === f.name ? 'Скачивание…' : 'Скачать' }}
          </NButton>
          <NButton variant="danger" size="sm" @click="openRestore(f)">Восстановить</NButton>
        </li>
      </ul>
    </section>

    <section v-if="remote.length" class="surface-card mt-5">
      <header class="border-b border-line px-5 py-3">
        <h2 class="text-sm font-semibold text-content">На Яндекс.Диске ({{ remote.length }})</h2>
      </header>
      <ul class="divide-y divide-line">
        <li v-for="r in remote" :key="r.path" class="flex flex-wrap items-center gap-3 px-5 py-2">
          <span class="min-w-0 flex-1 font-mono text-xs text-muted">{{ r.name }}</span>
          <NButton variant="secondary" size="sm" :disabled="diskDownloading === r.name" @click="downloadFromDisk(r)">
            {{ diskDownloading === r.name ? 'Скачивание…' : 'Скачать на сервер' }}
          </NButton>
        </li>
      </ul>
    </section>

    <!-- Импорт загруженного архива -->
    <section class="surface-card mt-5 p-5">
      <h2 class="text-sm font-semibold text-content">Импорт архива</h2>
      <p class="mt-1 text-xs text-muted">
        Загрузите резервную копию (.zip, .enc или .sql) с компьютера. Файл будет проверен, после чего
        станет доступен мастер восстановления.
      </p>
      <div class="mt-3 flex flex-wrap items-center gap-3">
        <input
          id="backup-import-file"
          type="file"
          accept=".zip,application/zip,.enc,.sql,application/sql"
          class="block w-full max-w-md rounded-lg border border-line bg-surface text-sm text-content file:mr-3 file:h-10 file:border-0 file:bg-surface-3 file:px-3 file:text-sm file:text-content"
          @change="onImportFileChange"
        />
        <NButton variant="secondary" size="sm" :disabled="!importFile || importing" :loading="importing" @click="importArchive">
          Загрузить и проверить
        </NButton>
        <p v-if="importFile" class="text-xs text-subtle">{{ importFile.name }}</p>
      </div>
    </section>

    <!-- Аварийный интерфейс восстановления -->
    <section class="surface-card mt-5 p-5">
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h2 class="text-sm font-semibold text-content">Аварийное восстановление</h2>
          <p class="mt-1 text-xs text-muted">
            Независимый интерфейс <code class="rounded bg-surface-2 px-1">/emergency-restore.php</code> —
            работает даже без Laravel/vendor. Доступ выдаётся одноразовым ключом с ограниченным сроком;
            после успешного восстановления режим отключается автоматически.
          </p>
        </div>
        <NBadge :tone="emergencyStatus?.enabled ? 'sun' : 'neutral'">
          {{ emergencyStatus?.enabled ? 'Включён' : 'Выключен' }}
        </NBadge>
      </div>
      <div class="mt-3 flex flex-wrap items-center gap-3">
        <NButton variant="secondary" size="sm" :loading="emergencyToggling" @click="toggleEmergency">
          {{ emergencyStatus?.enabled ? 'Отключить' : 'Включить' }}
        </NButton>
        <a v-if="emergencyLink" :href="emergencyLink" target="_blank" rel="noopener"
           class="text-sm text-brand-300 underline">Открыть интерфейс с ключом</a>
      </div>
      <p v-if="emergencyLink" class="mt-2 rounded-lg bg-surface-2 px-3 py-2 font-mono text-xs text-content break-all">
        {{ emergencyLink }}
      </p>
      <p v-if="emergencyStatus?.enabled && emergencyStatus.expires_at" class="mt-2 text-xs text-subtle">
        Ключ действует до {{ new Date(emergencyStatus.expires_at * 1000).toLocaleString('ru-RU') }}.
        Ключ показывается только при включении: чтобы выпустить новый, выключите и включите режим снова.
      </p>
    </section>

    <!-- Статус восстановления -->
    <section v-if="restoreStatus" class="surface-card mt-5 border px-5 py-4"
             :class="restoreStatus.state === 'done' ? 'border-mint-500/40' : restoreStatus.state === 'failed' ? 'border-rose-500/40' : 'border-sun-500/40'">
      <div class="flex flex-wrap items-center gap-2 text-sm">
        <span class="font-semibold text-content">Восстановление</span>
        <NBadge :tone="restoreStatus.state === 'done' ? 'mint' : restoreStatus.state === 'failed' ? 'rose' : 'sun'">
          {{ restoreStatus.state === 'done' ? 'Завершено' : restoreStatus.state === 'failed' ? 'Ошибка' : 'Выполняется' }}
        </NBadge>
        <span v-if="restoreStatus.file" class="font-mono text-xs text-subtle">{{ restoreStatus.file }}</span>
        <span v-if="restoreStatus.target" class="text-xs text-subtle">· {{ restoreStatus.target }}</span>
      </div>
      <p v-if="restoreStatus.error" class="mt-2 text-sm text-rose-400">{{ restoreStatus.error }}</p>
      <p v-if="restoreStatus.next_action" class="mt-2 text-sm text-sun-400">Действие: {{ restoreStatus.next_action }}</p>
      <p v-if="restoreStatus.rollback && restoreStatus.rollback !== 'not_needed'" class="mt-2 text-xs text-muted">
        Откат базы: {{ restoreStatus.rollback === 'ok' ? 'выполнен' : 'не удался' }}
      </p>
      <p v-else-if="restoreStatus.result" class="mt-2 text-xs text-muted">
        База данных: {{ restoreStatus.result.restored_database ? 'восстановлена' : '—' }} ·
        Файлы: {{ restoreStatus.result.restored_files ? 'восстановлены' : '—' }} ·
        Конфиг в архиве: {{ restoreStatus.result.config_included ? 'есть (не применён)' : 'нет' }}
        <span v-if="restoreStatus.verification">· {{ restoreStatus.verification === 'restore_completed_and_verified' ? 'итог проверен после восстановления' : restoreStatus.verification }}</span>
      </p>

      <!-- Блок прогресса: этапы и процент реальной работы (не время). -->
      <div v-else-if="restoreStatus.state === 'running' && restoreStatus.progress" class="mt-3">
        <div class="flex items-center justify-between text-xs">
          <span class="font-medium text-content">{{ restoreStatus.progress.stage_label ?? 'Идёт восстановление…' }}</span>
          <span class="text-subtle">{{ restoreStatus.progress.percent }}%</span>
        </div>
        <div class="mt-1.5 h-2 overflow-hidden rounded-full bg-surface-2">
          <div class="h-full rounded-full bg-brand-500 transition-all duration-500"
               :style="{ width: restoreStatus.progress.percent + '%' }"></div>
        </div>
        <ul class="mt-3 space-y-1.5">
          <li v-for="[key, label, st, detail] in restoreStatus.progress.stages" :key="key"
              class="flex items-center gap-2 text-xs">
            <span class="inline-block h-2 w-2 rounded-full"
                  :class="st === 'done' ? 'bg-mint-500' : st === 'running' ? 'animate-pulse bg-sun-500' : st === 'failed' ? 'bg-rose-500' : 'bg-line'"></span>
            <span class="text-content">{{ label }}</span>
            <span v-if="detail" class="truncate text-subtle">{{ detail }}</span>
          </li>
        </ul>
      </div>
      <p v-else-if="restoreStatus.state === 'running'" class="mt-2 text-xs text-sun-400">Идёт замена данных… обновите страницу позже.</p>
    </section>

    <!-- Модалка подтверждения восстановления -->
    <div v-if="restoreModal" class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" @click.self="restoreModal = null">
      <div class="w-full max-w-lg rounded-2xl border border-line bg-surface p-6 shadow-2xl">
        <h3 class="text-base font-semibold text-content">Восстановить из копии</h3>
        <p class="mt-1 font-mono text-xs text-subtle">{{ restoreModal.details.file }}</p>

        <dl class="mt-3 grid grid-cols-2 gap-x-4 gap-y-1 rounded-xl border border-line px-4 py-3 text-xs">
          <dt class="text-subtle">Дата копии</dt>
          <dd class="text-content">{{ restoreModal.details.created_at ? new Date(restoreModal.details.created_at).toLocaleString('ru-RU') : '—' }}</dd>
          <dt class="text-subtle">Тип</dt>
          <dd class="text-content">{{ typeLabel(restoreModal.details.type) }}</dd>
          <dt class="text-subtle">Источник</dt>
          <dd class="text-content">{{ restoreModal.details.source }}</dd>
          <dt class="text-subtle">Проверка</dt>
          <dd :class="restoreModal.details.ok ? 'text-mint-400' : 'text-rose-400'">
            {{ restoreModal.details.ok ? 'пройдена' : 'НЕ пройдена — восстановление недоступно' }}
          </dd>
        </dl>

        <ul class="mt-2 space-y-1 rounded-xl border border-line px-4 py-3 text-xs">
          <li v-for="c in restoreModal.details.checks" :key="c.name" class="flex items-start gap-2">
            <span :class="c.ok ? 'text-mint-400' : 'text-rose-400'">{{ c.ok ? '✓' : '✕' }}</span>
            <span class="text-content">{{ c.name }}</span>
            <span class="min-w-0 flex-1 truncate text-subtle">{{ c.detail }}</span>
          </li>
        </ul>

        <div class="mt-4 rounded-xl border border-rose-500/30 bg-rose-500/5 px-4 py-3 text-sm leading-relaxed text-rose-300">
          <p v-for="(w, i) in restoreModal.details.warnings" :key="i">• {{ w }}</p>
          <p class="mt-1">
            Внимание! Текущие данные будут <b>заменены</b> данными из копии. Если после создания копии были новые
            заказы, продажи или платежи — они будут потеряны. Сначала убедитесь, что это именно та точка,
            которую нужно вернуть.
          </p>
        </div>

        <div class="mt-4 space-y-2">
          <label v-for="t in restoreModal.targets" :key="t" class="flex cursor-pointer items-center gap-3 rounded-xl border p-3"
                 :class="restoreTarget === t ? 'border-brand-500 bg-brand-500/10' : 'border-line hover:bg-surface-2'">
            <input type="radio" v-model="restoreTarget" :value="t" class="accent-brand-500" />
            <span class="text-sm font-medium text-content">
              {{ t === 'database' ? 'Только база данных' : t === 'files' ? 'Только файлы' : 'База + файлы' }}
            </span>
          </label>
        </div>

        <label class="mt-4 flex cursor-pointer items-start gap-3 rounded-xl border border-line p-3 hover:bg-surface-2">
          <input type="checkbox" v-model="restoreAccepted" class="mt-1 accent-brand-500" />
          <span class="text-sm text-muted">Я понимаю, что текущие данные будут заменены данными из копии.</span>
        </label>

        <div class="mt-5 flex flex-wrap gap-2">
          <NButton variant="danger" :disabled="!restoreAccepted || restoring" :loading="restoring" @click="confirmRestore">
            Восстановить
          </NButton>
          <NButton variant="ghost" :disabled="restoring" @click="restoreModal = null">Отмена</NButton>
        </div>
      </div>
    </div>
  </div>
</template>
