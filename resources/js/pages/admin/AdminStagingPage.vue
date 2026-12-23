<script setup lang="ts">
/**
 * HTTPS Pull Deploy: состояние тестового стенда.
 *
 * Экран только наблюдает. Он НЕ запускает обновление и НЕ выполняет команды:
 * подтяжку выполняет `nabilet:update:pull` по крону, шаги — `nabilet:update:tick`.
 * Единственное действие здесь — пауза/возобновление автоматической подтяжки,
 * и оно сводится к файлу-маркеру на сервере.
 *
 * QA-результаты читаются из `/admin/qa/runs` — владелец результатов один
 * (модуль QA), а не копия здесь.
 */
import { computed, onMounted, ref } from 'vue'
import NButton from '@/components/ui/NButton.vue'
import NBadge from '@/components/ui/NBadge.vue'
import NInput from '@/components/ui/NInput.vue'
import NPageHeader from '@/components/ui/NPageHeader.vue'
import { get, send } from '@/lib/api'
import { formatDateTimeLong, humanSize } from '@/lib/format'
import type { Tone } from '@/lib/types'
import { useUiStore } from '@/stores/ui'

interface InstalledBuild {
  version: string
  build_number: number
  channel: string
  commit_sha: string
  build_date: string
}

interface PullState {
  enabled: boolean
  feed_configured: boolean
  max_run_seconds: number
  schedule: string
  paused: boolean
  reason: string
  paused_at: string
}

interface AvailableUpdate {
  version: string
  released_at: string
  channel: string
  size_bytes: number
  commit_sha?: string
  build_number?: number
}

interface UpdateState {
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
  can_rollback: boolean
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

interface UpdateError {
  update_id: number
  status: string
  finished_at: string | null
  message: string
}

interface HealthCheck {
  state: string
  critical: boolean
}

interface Readiness {
  ok: boolean
  problems: string[]
  warnings: string[]
  php_version: string
  free_bytes: number | null
  required_bytes: number | null
}

interface StagingStatus {
  installed: InstalledBuild
  configured_channel: string
  pull: PullState
  available: AvailableUpdate | null
  check_status: string
  check_reason: string
  checked_at: string | null
  executor_ready: boolean
  executor_message: string
  update: UpdateState | null
  history: HistoryItem[]
  errors: UpdateError[]
  health: { status: string; checks: Record<string, HealthCheck> }
  readiness?: Readiness
}

interface QaRun {
  id: string
  scenario: string
  mode: string
  state: string
  created_at?: string | null
  finished_at?: string | null
  error?: string | null
}

type Wrapped<T> = T | { data: T }

function unwrap<T>(value: Wrapped<T>): T {
  if (value !== null && typeof value === 'object' && 'data' in value) {
    return (value as { data: T }).data
  }
  return value as T
}

const ui = useUiStore()

const status = ref<StagingStatus | null>(null)
const qaRuns = ref<QaRun[]>([])
const loading = ref(true)
const refreshing = ref(false)
const checkingReadiness = ref(false)
const toggling = ref(false)
const error = ref<string | null>(null)
const pauseReason = ref('')

const TERMINAL = new Set(['done', 'failed', 'failed_after_swap', 'rolled_back', 'cancelled'])
const ACTIVE = new Set(['checking', 'preparing', 'ready', 'applying', 'migrating', 'verifying', 'rolling_back'])

const active = computed(() => status.value?.update != null && !TERMINAL.has(status.value.update.status))

const buildLabel = computed(() => {
  const installed = status.value?.installed
  if (!installed) return '—'
  const build = installed.build_number > 0 ? ` · сборка #${installed.build_number}` : ''
  return `${installed.version}${build}`
})

const shortCommit = computed(() => {
  const commit = status.value?.installed.commit_sha ?? ''
  return commit ? commit.slice(0, 12) : 'commit не указан'
})

function statusTone(s: string): Tone {
  if (s === 'done' || s === 'rolled_back') return 'mint'
  if (s === 'failed' || s === 'failed_after_swap' || s === 'cancelled') return 'rose'
  if (ACTIVE.has(s)) return 'sun'
  return 'neutral'
}

function healthTone(s: string): Tone {
  if (s === 'ok') return 'mint'
  if (s === 'degraded') return 'sun'
  return 'rose'
}

function qaTone(state: string): Tone {
  if (state === 'done') return 'mint'
  if (state === 'failed') return 'rose'
  if (state === 'running' || state === 'queued') return 'sun'
  return 'neutral'
}

function message(e: unknown, fallback: string): string {
  return e instanceof Error ? e.message : fallback
}

async function load(withReadiness = false): Promise<void> {
  loading.value = true
  error.value = null
  try {
    const query = withReadiness ? '?readiness=1' : ''
    const res = await get<Wrapped<StagingStatus>>(`/admin/system/update/staging${query}`)
    status.value = unwrap(res.data)
  } catch (e) {
    error.value = message(e, 'Не удалось получить состояние стенда')
  } finally {
    loading.value = false
  }
}

async function loadQa(): Promise<void> {
  try {
    const res = await get<Wrapped<QaRun[]>>('/admin/qa/runs?limit=10')
    qaRuns.value = unwrap(res.data) ?? []
  } catch {
    // Центр тестирования может быть недоступен (не платформенный админ) —
    // это не повод показывать экран стенда сломанным.
    qaRuns.value = []
  }
}

async function checkReadiness(): Promise<void> {
  checkingReadiness.value = true
  try {
    await load(true)
    ui.notify('neutral', 'Готовность проверена', 'Проверки хостинга выполнены без изменений данных.')
  } catch (e) {
    ui.notify('rose', 'Не удалось проверить готовность', message(e, 'Ошибка запроса'))
  } finally {
    checkingReadiness.value = false
  }
}

async function refreshFeed(): Promise<void> {
  refreshing.value = true
  try {
    await send('/admin/system/update/staging/refresh', 'POST', { confirm: true })
    await load()
    ui.notify('mint', 'Данные обновлены', 'Лента обновлений опрошена заново.')
  } catch (e) {
    ui.notify('rose', 'Не удалось обновить данные', message(e, 'Ошибка запроса'))
  } finally {
    refreshing.value = false
  }
}

async function pause(): Promise<void> {
  toggling.value = true
  try {
    const res = await send<Wrapped<PullState>>('/admin/system/update/staging/pause', 'POST', {
      reason: pauseReason.value.trim(),
    })
    if (status.value) status.value.pull = unwrap(res.data)
    pauseReason.value = ''
    ui.notify('sun', 'Подтяжка приостановлена', 'Крон продолжит проверять канал, но обновления ставить не будет.')
  } catch (e) {
    ui.notify('rose', 'Не удалось приостановить', message(e, 'Ошибка запроса'))
  } finally {
    toggling.value = false
  }
}

async function resume(): Promise<void> {
  toggling.value = true
  try {
    const res = await send<Wrapped<PullState>>('/admin/system/update/staging/resume', 'POST', {})
    if (status.value) status.value.pull = unwrap(res.data)
    ui.notify('mint', 'Подтяжка возобновлена', 'Следующий запуск крона может поставить обновление в очередь.')
  } catch (e) {
    ui.notify('rose', 'Не удалось возобновить', message(e, 'Ошибка запроса'))
  } finally {
    toggling.value = false
  }
}

onMounted(() => {
  void load()
  void loadQa()
})
</script>

<template>
  <div class="mx-auto max-w-[1100px] space-y-5">
    <NPageHeader
      title="Тестовый стенд"
      subtitle="HTTPS Pull Deploy: установленная сборка, доступное обновление, история, ошибки и пауза автоматической подтяжки."
      icon="⇪"
    >
      <template #actions>
        <NButton variant="secondary" size="sm" :loading="checkingReadiness" @click="checkReadiness">Проверить готовность</NButton>
        <NButton variant="secondary" size="sm" :loading="refreshing" @click="refreshFeed">Обновить данные</NButton>
      </template>
    </NPageHeader>

    <p v-if="error" role="alert" class="surface-card border-rose-500/30 px-4 py-3 text-sm text-rose-400">{{ error }}</p>

    <div v-if="loading" class="surface-card px-5 py-6 text-sm text-subtle">Загрузка…</div>

    <template v-else-if="status">
      <!-- Установленная сборка -->
      <section class="surface-card p-5">
        <div class="flex flex-wrap items-start justify-between gap-3">
          <div>
            <h2 class="text-base font-semibold text-content">Установленная сборка</h2>
            <p class="mt-1 text-sm text-muted">Данные читаются из release.json установленного кода, а не из конфигурации.</p>
          </div>
          <NBadge :tone="status.health.status === 'ok' ? 'mint' : healthTone(status.health.status)">
            Состояние: {{ status.health.status }}
          </NBadge>
        </div>

        <dl class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
          <div class="rounded-xl border border-line bg-surface-2 px-4 py-3">
            <dt class="text-xs text-subtle">Версия и сборка</dt>
            <dd class="mt-1 font-mono text-base font-semibold text-content">{{ buildLabel }}</dd>
            <dd class="mt-1 font-mono text-xs text-subtle" :title="status.installed.commit_sha">{{ shortCommit }}</dd>
          </div>
          <div class="rounded-xl border border-line bg-surface-2 px-4 py-3">
            <dt class="text-xs text-subtle">Канал</dt>
            <dd class="mt-1 text-sm text-content">{{ status.installed.channel || '—' }}</dd>
            <dd class="mt-1 text-xs text-subtle">в конфиге: {{ status.configured_channel }}</dd>
          </div>
          <div class="rounded-xl border border-line bg-surface-2 px-4 py-3">
            <dt class="text-xs text-subtle">Дата сборки</dt>
            <dd class="mt-1 text-sm text-content">
              {{ status.installed.build_date ? formatDateTimeLong(status.installed.build_date) : '—' }}
            </dd>
          </div>
          <div class="rounded-xl border border-line bg-surface-2 px-4 py-3">
            <dt class="text-xs text-subtle">Планировщик</dt>
            <dd class="mt-1 text-sm" :class="status.executor_ready ? 'text-content' : 'text-rose-400'">
              {{ status.executor_ready ? 'работает' : 'не запускался' }}
            </dd>
          </div>
        </dl>

        <p v-if="status.executor_message" class="mt-3 text-sm" :class="status.executor_ready ? 'text-muted' : 'text-rose-400'">
          {{ status.executor_message }}
        </p>
        <p class="mt-1 text-xs text-subtle">
          Последняя проверка ленты: {{ status.checked_at ? formatDateTimeLong(status.checked_at) : '—' }}
        </p>
      </section>

      <!-- Доступное обновление -->
      <section class="surface-card p-5">
        <div class="flex flex-wrap items-start justify-between gap-3">
          <div>
            <h2 class="text-base font-semibold text-content">Доступное обновление</h2>
            <p class="mt-1 text-sm text-muted">Подтяжку выполняет крон; экран только показывает, что найдено в канале.</p>
          </div>
          <NBadge :tone="status.available ? 'mint' : 'neutral'">
            {{ status.available ? 'Есть сборка' : 'Нет доступных сборок' }}
          </NBadge>
        </div>

        <div v-if="status.available" class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
          <div class="rounded-xl border border-line bg-surface-2 px-4 py-3">
            <p class="text-xs text-subtle">Версия</p>
            <p class="mt-1 font-mono text-sm font-semibold text-content">{{ status.available.version }}</p>
          </div>
          <div class="rounded-xl border border-line bg-surface-2 px-4 py-3">
            <p class="text-xs text-subtle">Номер сборки</p>
            <p class="mt-1 font-mono text-sm text-content">{{ status.available.build_number ?? '—' }}</p>
          </div>
          <div class="rounded-xl border border-line bg-surface-2 px-4 py-3">
            <p class="text-xs text-subtle">Commit</p>
            <p class="mt-1 font-mono text-sm text-content" :title="status.available.commit_sha ?? ''">
              {{ status.available.commit_sha ? status.available.commit_sha.slice(0, 12) : '—' }}
            </p>
          </div>
          <div class="rounded-xl border border-line bg-surface-2 px-4 py-3">
            <p class="text-xs text-subtle">Размер архива</p>
            <p class="mt-1 text-sm text-content">{{ humanSize(status.available.size_bytes) }}</p>
          </div>
        </div>
        <p v-else-if="status.check_reason" class="mt-4 rounded-xl border border-line bg-surface-2 px-4 py-3 text-sm text-muted">
          {{ status.check_reason }}
        </p>
        <p v-else class="mt-4 text-sm text-subtle">Обновлений нет.</p>
      </section>

      <!-- Автоматическая подтяжка -->
      <section class="surface-card p-5">
        <div class="flex flex-wrap items-start justify-between gap-3">
          <div>
            <h2 class="text-base font-semibold text-content">Автоматическая подтяжка</h2>
            <p class="mt-1 text-sm text-muted">
              Расписание: {{ status.pull.schedule }} · бюджет запуска {{ status.pull.max_run_seconds }} с
            </p>
          </div>
          <NBadge :tone="status.pull.paused ? 'sun' : status.pull.enabled ? 'mint' : 'neutral'" :dot="status.pull.enabled && !status.pull.paused">
            {{ status.pull.paused ? 'На паузе' : status.pull.enabled ? 'Включена' : 'Выключена' }}
          </NBadge>
        </div>

        <p v-if="!status.pull.enabled" class="mt-3 text-sm text-subtle">
          Подтяжка выключена в конфигурации (NABILET_UPDATE_PULL_ENABLED). Включается осознанно на тестовом стенде.
        </p>
        <p v-if="!status.pull.feed_configured" class="mt-2 text-sm text-rose-400">
          Лента обновлений не настроена: подтягивать нечего.
        </p>

        <div v-if="status.pull.paused" class="mt-4 rounded-xl border border-sun-500/30 bg-sun-500/10 px-4 py-3 text-sm text-sun-400">
          <p>Приостановлено: {{ status.pull.paused_at ? formatDateTimeLong(status.pull.paused_at) : '—' }}</p>
          <p v-if="status.pull.reason" class="mt-1">Причина: {{ status.pull.reason }}</p>
        </div>

        <div class="mt-4 flex flex-wrap items-end gap-3">
          <NInput
            v-if="!status.pull.paused"
            v-model="pauseReason"
            label="Причина паузы"
            placeholder="Необязательно"
            class="min-w-[16rem] flex-1"
          />
          <NButton
            v-if="status.pull.paused"
            variant="primary"
            size="sm"
            :loading="toggling"
            @click="resume"
          >Возобновить</NButton>
          <NButton
            v-else
            variant="secondary"
            size="sm"
            :loading="toggling"
            @click="pause"
          >Приостановить</NButton>
        </div>
      </section>

      <!-- Готовность хостинга -->
      <section v-if="status.readiness" class="surface-card p-5">
        <div class="flex flex-wrap items-start justify-between gap-3">
          <div>
            <h2 class="text-base font-semibold text-content">Готовность хостинга</h2>
            <p class="mt-1 text-sm text-muted">Проверки только читают состояние: место, права, бэкап, БД, планировщик.</p>
          </div>
          <NBadge :tone="status.readiness.ok ? 'mint' : 'rose'">{{ status.readiness.ok ? 'Готов' : 'Есть проблемы' }}</NBadge>
        </div>

        <ul v-if="status.readiness.problems.length" class="mt-4 space-y-1.5 text-sm text-rose-400">
          <li v-for="(problem, index) in status.readiness.problems" :key="`p-${index}`">• {{ problem }}</li>
        </ul>
        <ul v-if="status.readiness.warnings.length" class="mt-3 space-y-1.5 text-sm text-sun-400">
          <li v-for="(warning, index) in status.readiness.warnings" :key="`w-${index}`">• {{ warning }}</li>
        </ul>
        <p v-if="status.readiness.free_bytes !== null" class="mt-3 text-xs text-subtle">
          PHP {{ status.readiness.php_version }} · свободно {{ humanSize(status.readiness.free_bytes) }}
          <template v-if="status.readiness.required_bytes"> · требуется {{ humanSize(status.readiness.required_bytes) }}</template>
        </p>
      </section>

      <!-- Текущее обновление -->
      <section class="surface-card p-5">
        <div class="flex flex-wrap items-start justify-between gap-3">
          <div>
            <h2 class="text-base font-semibold text-content">Текущее обновление</h2>
            <p class="mt-1 text-sm text-muted">
              <template v-if="status.update">
                {{ status.update.status_label ?? status.update.status }}
                <span v-if="status.update.target_version" class="text-subtle"> · цель: {{ status.update.target_version }}</span>
              </template>
              <template v-else>Обновлений ещё не было.</template>
            </p>
          </div>
          <NBadge v-if="status.update" :tone="statusTone(status.update.status)" :dot="active">
            {{ status.update.status }}
          </NBadge>
        </div>

        <div v-if="status.update?.error" role="alert" class="mt-4 rounded-xl border border-rose-500/30 bg-rose-500/10 px-4 py-3 text-sm text-rose-300">
          {{ status.update.error }}
        </div>
        <div v-if="status.update?.started_at || status.update?.finished_at" class="mt-3 flex flex-wrap gap-x-5 gap-y-1 text-xs text-subtle">
          <span v-if="status.update.started_at">Начато: {{ formatDateTimeLong(status.update.started_at) }}</span>
          <span v-if="status.update.finished_at">Завершено: {{ formatDateTimeLong(status.update.finished_at) }}</span>
        </div>
      </section>

      <!-- Ошибки -->
      <section v-if="status.errors.length" class="surface-card p-5">
        <h2 class="text-base font-semibold text-content">Ошибки обновлений ({{ status.errors.length }})</h2>
        <ul class="mt-4 space-y-3">
          <li
            v-for="item in status.errors"
            :key="item.update_id"
            class="rounded-xl border border-rose-500/20 bg-rose-500/5 px-4 py-3"
          >
            <div class="flex flex-wrap items-center gap-2">
              <NBadge :tone="statusTone(item.status)">{{ item.status }}</NBadge>
              <span class="text-xs text-subtle">обновление #{{ item.update_id }}</span>
              <span v-if="item.finished_at" class="text-xs text-subtle">{{ formatDateTimeLong(item.finished_at) }}</span>
            </div>
            <p class="mt-2 text-sm text-rose-300">{{ item.message }}</p>
          </li>
        </ul>
      </section>

      <!-- История -->
      <section class="surface-card">
        <header class="border-b border-line px-5 py-3">
          <h2 class="text-sm font-semibold text-content">История обновлений ({{ status.history.length }})</h2>
        </header>
        <p v-if="status.history.length === 0" class="px-5 py-8 text-center text-sm text-subtle">Обновлений пока не было.</p>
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
              <tr v-for="item in status.history" :key="item.id" class="border-t border-line align-top">
                <td class="p-3 font-mono text-xs text-content">{{ item.from_version }} → {{ item.to_version }}</td>
                <td class="p-3"><NBadge :tone="statusTone(item.status)">{{ item.status }}</NBadge></td>
                <td class="p-3 text-xs text-subtle">{{ item.source }}</td>
                <td class="p-3 text-xs text-subtle">{{ item.started_at ? formatDateTimeLong(item.started_at) : '—' }}</td>
                <td class="p-3 text-xs text-subtle">{{ item.finished_at ? formatDateTimeLong(item.finished_at) : '—' }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>

      <!-- QA -->
      <section class="surface-card p-5">
        <h2 class="text-base font-semibold text-content">Результаты QA ({{ qaRuns.length }})</h2>
        <p class="mt-1 text-sm text-muted">Запуски Центра тестирования на этом стенде.</p>
        <p v-if="qaRuns.length === 0" class="mt-4 text-sm text-subtle">Запусков нет или раздел недоступен.</p>
        <ul v-else class="mt-4 space-y-2">
          <li
            v-for="run in qaRuns"
            :key="run.id"
            class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-line bg-surface-2 px-4 py-3"
          >
            <div class="min-w-0">
              <p class="truncate text-sm text-content">{{ run.scenario }}</p>
              <p class="text-xs text-subtle">
                {{ run.mode || '—' }}
                <template v-if="run.finished_at"> · {{ formatDateTimeLong(run.finished_at) }}</template>
              </p>
              <p v-if="run.error" class="mt-1 text-xs text-rose-400">{{ run.error }}</p>
            </div>
            <NBadge :tone="qaTone(run.state)">{{ run.state }}</NBadge>
          </li>
        </ul>
      </section>
    </template>
  </div>
</template>
