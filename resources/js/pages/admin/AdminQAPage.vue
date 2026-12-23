<script setup lang="ts">
/**
 * QA / Центр тестирования.
 *
 * Системный администратор запускает заранее определённые сценарии
 * (diagnostics — read-only, sandbox — только в изолированном окружении),
 * следит за прогрессом, просматривает историю и результат, отменяет и
 * очищает завершённые запуски.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import NButton from '@/components/ui/NButton.vue'
import NBadge from '@/components/ui/NBadge.vue'
import NPageHeader from '@/components/ui/NPageHeader.vue'
import NSelect from '@/components/ui/NSelect.vue'
import { get, send } from '@/lib/api'
import { useUiStore } from '@/stores/ui'

interface QaEnvironment {
  enabled: boolean
  connection: string | null
  separate_database: boolean
  note: string
}

interface ScenarioInfo {
  title: string
  description: string
  mode: 'diagnostics' | 'sandbox'
  mutates: boolean
  steps: string[]
}

interface RunInfo {
  id: string
  scenario: string
  mode: string
  state: 'queued' | 'running' | 'done' | 'failed' | 'cancelled'
  created_at?: string | null
  finished_at?: string | null
  error?: string | null
  production_changed?: boolean
  steps?: Array<{ label: string; state: string; detail: string }>
}

const ui = useUiStore()
const env = ref<QaEnvironment | null>(null)
const scenarios = ref<Record<string, ScenarioInfo>>({})
const runs = ref<RunInfo[]>([])
const selected = ref<string>('diagnostics.storage_writable')
const starting = ref(false)
const error = ref<string | null>(null)
const expanded = ref<string | null>(null)

const scenarioOptions = computed(() =>
  Object.entries(scenarios.value).map(([value, s]) => ({
    value,
    label: `${s.title} [${s.mode === 'sandbox' ? 'sandbox' : 'диагностика'}]`,
  })),
)

function stateTone(state: string): 'mint' | 'sun' | 'rose' | 'neutral' {
  if (state === 'done') return 'mint'
  if (state === 'running' || state === 'queued') return 'sun'
  if (state === 'failed') return 'rose'
  return 'neutral'
}

function stateLabel(state: string): string {
  return state === 'queued' ? 'В очереди' : state === 'running' ? 'Выполняется' : state === 'done' ? 'Завершено' : state === 'failed' ? 'Ошибка' : 'Отменён'
}

async function load(): Promise<void> {
  try {
    const [e, s, r] = await Promise.all([
      get<QaEnvironment>('/admin/qa/environment'),
      get<Record<string, ScenarioInfo>>('/admin/qa/scenarios'),
      get<RunInfo[]>('/admin/qa/runs?limit=20'),
    ])
    env.value = e.data
    scenarios.value = s.data
    runs.value = r.data
    if (!scenarios.value[selected.value]) {
      selected.value = Object.keys(scenarios.value)[0] ?? ''
    }
    error.value = null
  } catch (err) {
    error.value = err instanceof Error ? err.message : 'Не удалось загрузить центр тестирования'
  }
}

async function runScenario(): Promise<void> {
  if (!selected.value || starting.value) return
  const info = scenarios.value[selected.value]
  if (!info) return
  starting.value = true
  try {
    await send<{ id: string }>('/admin/qa/runs', 'POST', {
      scenario: selected.value,
      ...(info.mutates ? { confirm: 'TEST' } : {}),
    })
    ui.notify('mint', 'Запуск поставлен в очередь', info.title)
    await load()
    pollWhileRunning()
  } catch (err) {
    ui.notify('rose', 'Не удалось запустить', err instanceof Error ? err.message : String(err))
  } finally {
    starting.value = false
  }
}

async function runDiagnosticsSuite(): Promise<void> {
  if (starting.value) return
  const ids = Object.entries(scenarios.value)
    .filter(([, s]) => s.mode === 'diagnostics')
    .map(([id]) => id)
  if (ids.length === 0) return
  starting.value = true
  try {
    await send<{ id: string }>('/admin/qa/runs/suite', 'POST', { scenarios: ids })
    ui.notify('mint', 'Диагностика запущена', `${ids.length} сценариев`)
    await load()
    pollWhileRunning()
  } catch (err) {
    ui.notify('rose', 'Не удалось запустить набор', err instanceof Error ? err.message : String(err))
  } finally {
    starting.value = false
  }
}

async function cancelRun(run: RunInfo): Promise<void> {
  try {
    await send(`/admin/qa/runs/${run.id}/cancel`, 'POST', {})
    ui.notify('sun', 'Запуск отменён', run.scenario)
    await load()
  } catch (err) {
    ui.notify('rose', 'Не удалось отменить', err instanceof Error ? err.message : String(err))
  }
}

async function cleanupRun(run: RunInfo): Promise<void> {
  if (!window.confirm(`Удалить данные запуска «${run.scenario}»?`)) return
  try {
    await send('/admin/qa/cleanup', 'POST', { run_id: run.id })
    ui.notify('mint', 'Запуск удалён', run.id)
    await load()
  } catch (err) {
    ui.notify('rose', 'Не удалось удалить', err instanceof Error ? err.message : String(err))
  }
}

async function exportReport(): Promise<void> {
  try {
    const report = await get<Record<string, unknown>>('/admin/qa/report')
    const blob = new Blob([JSON.stringify(report, null, 2)], { type: 'application/json' })
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = url
    a.download = `nabilet-qa-report-${new Date().toISOString().slice(0, 19).replace(/[:T]/g, '-')}.json`
    document.body.appendChild(a)
    a.click()
    a.remove()
    URL.revokeObjectURL(url)
    ui.notify('mint', 'Отчёт экспортирован', 'JSON-файл загружен')
  } catch (err) {
    ui.notify('rose', 'Не удалось получить отчёт', err instanceof Error ? err.message : String(err))
  }
}

function toggleDetails(run: RunInfo): void {
  expanded.value = expanded.value === run.id ? null : run.id
}

let timer: ReturnType<typeof setInterval> | null = null

function pollWhileRunning(): void {
  if (timer) clearInterval(timer)
  timer = setInterval(() => {
    void load().then(() => {
      if (!runs.value.some((r) => r.state === 'running' || r.state === 'queued')) {
        if (timer) clearInterval(timer)
        timer = null
      }
    })
  }, 2500)
}

onMounted(() => {
  void load().then(() => {
    if (runs.value.some((r) => r.state === 'running' || r.state === 'queued')) {
      pollWhileRunning()
    }
  })
})

onBeforeUnmount(() => {
  if (timer) clearInterval(timer)
})
</script>

<template>
  <div class="mx-auto max-w-[1100px]">
    <NPageHeader title="Центр тестирования" subtitle="Сценарии диагностики и sandbox-тесты для системного администратора.">
      <template #actions>
        <NButton variant="secondary" @click="exportReport">Экспорт JSON-отчёта</NButton>
      </template>
    </NPageHeader>

    <p v-if="error" role="alert" class="surface-card mt-5 border-rose-500/30 px-4 py-3 text-sm text-rose-400">{{ error }}</p>

    <!-- Состояние sandbox -->
    <section class="surface-card mt-5 p-5">
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h2 class="text-base font-semibold text-content">Окружение</h2>
          <p class="mt-1 text-sm text-muted">{{ env?.note ?? 'Загрузка…' }}</p>
        </div>
        <NBadge :tone="env?.enabled ? 'mint' : 'rose'">
          {{ env?.enabled ? 'Sandbox включён' : 'Sandbox выключен' }}
        </NBadge>
      </div>
      <p v-if="env && !env.enabled" class="mt-3 rounded-xl border border-sun-500/30 bg-sun-500/5 px-4 py-3 text-xs text-sun-400">
        Сценарии с изменением данных недоступны (SANDBOX_NOT_CONFIGURED). Диагностика работает всегда.
      </p>
    </section>

    <!-- Запуск -->
    <section class="surface-card mt-5 p-5">
      <h2 class="text-base font-semibold text-content">Запуск сценария</h2>
      <div class="mt-3 flex flex-wrap items-start gap-3">
        <div class="min-w-0 flex-1 max-w-xl">
          <NSelect v-model="selected" label="Сценарий" :options="scenarioOptions" />
          <p v-if="scenarios[selected]" class="mt-2 text-xs text-subtle">
            {{ scenarios[selected].description }}
            <span class="ml-2 rounded bg-surface-2 px-2 py-0.5">
              {{ scenarios[selected].mutates ? 'изменяет данные' : 'только чтение' }}
            </span>
          </p>
        </div>
        <div class="flex flex-col gap-2 pt-1">
          <NButton variant="primary" :disabled="starting || !selected" :loading="starting" @click="runScenario">
            Запустить сценарий
          </NButton>
          <NButton variant="secondary" :disabled="starting" @click="runDiagnosticsSuite">
            Запустить всю диагностику
          </NButton>
        </div>
      </div>
    </section>

    <!-- История -->
    <section class="surface-card mt-5">
      <header class="border-b border-line px-5 py-3">
        <h2 class="text-sm font-semibold text-content">История запусков</h2>
      </header>
      <p v-if="runs.length === 0" class="px-5 py-8 text-center text-sm text-subtle">Запусков пока нет.</p>
      <ul v-else class="divide-y divide-line">
        <li v-for="run in runs" :key="run.id" class="px-5 py-3">
          <div class="flex flex-wrap items-center gap-3">
            <span class="min-w-0 flex-1 truncate font-mono text-xs text-content">{{ run.scenario }}</span>
            <NBadge :tone="stateTone(run.state)">{{ stateLabel(run.state) }}</NBadge>
            <span class="text-xs text-subtle">{{ run.created_at?.slice(0, 19).replace('T', ' ') }}</span>
            <NButton variant="ghost" size="sm" @click="toggleDetails(run)">
              {{ expanded === run.id ? 'Скрыть' : 'Детали' }}
            </NButton>
            <NButton v-if="run.state === 'running' || run.state === 'queued'" variant="secondary" size="sm" @click="cancelRun(run)">
              Отменить
            </NButton>
            <NButton v-if="run.state === 'done' || run.state === 'failed' || run.state === 'cancelled'" variant="ghost" size="sm" @click="cleanupRun(run)">
              Удалить
            </NButton>
          </div>
          <p v-if="run.error" class="mt-2 text-xs text-rose-400">{{ run.error }}</p>
          <p v-if="run.production_changed" class="mt-2 text-xs text-sun-400">
            Внимание: отпечаток production изменился после запуска.
          </p>
          <ul v-if="expanded === run.id && run.steps" class="mt-3 space-y-1 rounded-xl border border-line px-4 py-3">
            <li v-for="(step, i) in run.steps" :key="i" class="flex items-start gap-2 text-xs">
              <span :class="step.state === 'done' ? 'text-mint-400' : step.state === 'failed' ? 'text-rose-400' : 'text-subtle'">
                {{ step.state === 'done' ? '✓' : step.state === 'failed' ? '✕' : '·' }}
              </span>
              <span class="text-content">{{ step.label }}</span>
              <span class="min-w-0 flex-1 truncate text-subtle">{{ step.detail }}</span>
            </li>
          </ul>
        </li>
      </ul>
    </section>
  </div>
</template>
