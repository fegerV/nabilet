<script setup lang="ts">
/**
 * Раздел «ИИ-агент»: подключение MCP, статус, токены и одобрение действий.
 *
 * Главная задача страницы — понятный путь подключения ChatGPT через OAuth 2.1
 * без терминала и без персонального Bearer-токена:
 *   статус → шкала этапов → MCP URL с копированием → краткая инструкция →
 *   проверка готовности MCP → подключённые приложения → последняя попытка.
 *
 * Расширенные настройки OAuth (клиенты, согласия, журнал, диагностика) скрыты
 * и открываются по кнопке. Персональные токены остаются для Bearer-клиентов.
 *
 * Write-инструменты агента не меняют данные сразу: они сохраняют снимок в
 * agent_actions. Человек видит резюме здесь и одобряет; возврат требует
 * дополнительной фразы REFUND. Никаких «агент сам решил» — только явное
 * подтверждение ответственного сотрудника.
 */
import { computed, onMounted, ref } from 'vue'
import NButton from '@/components/ui/NButton.vue'
import NInput from '@/components/ui/NInput.vue'
import NModal from '@/components/ui/NModal.vue'
import NBadge from '@/components/ui/NBadge.vue'
import NSegmented from '@/components/ui/NSegmented.vue'
import AdminOAuthPanel from '@/components/admin/agent/AdminOAuthPanel.vue'
import { get, send } from '@/lib/api'
import { useUiStore } from '@/stores/ui'

const ui = useUiStore()

interface AgentToken {
  id: number
  name: string
  abilities: string[]
  created_at: string | null
  last_used_at: string | null
  expires_at: string | null
}

interface AgentAction {
  id: number
  public_id: string
  action: string
  summary: string
  status: string
  capability: string
  created_at: string
  expires_at: string
  result_json: Record<string, unknown> | null
  error: string | null
}

interface ConnectionStep {
  key: string
  label: string
  description: string
  done: boolean
}

interface ReadinessCheck {
  key: string
  label: string
  ok: boolean
  detail: string
}

interface Attempt {
  id: number
  event: string
  client_name: string | null
  details: Record<string, string>
  result?: string
  created_at: string
}

interface ConnectedApp {
  id: number
  client_name: string
  client_type: string | null
  user_email: string | null
  scopes: string[]
  audience: string
  expires_at: string
  last_used_at: string | null
  created_at: string
  status: string
}

interface AgentConnection {
  endpoint: string
  transport: string
  auth_methods: string[]
  auth_header: string
  oauth?: {
    available: boolean
    issuer: string
    resource: string
    protected_resource_metadata: string
    authorization_server_metadata: string
    authorization_endpoint: string
    token_endpoint: string
    client_auth_methods: string[]
    pkce: string
  }
  steps?: ConnectionStep[]
  capabilities: Record<string, string>
  groups: Record<string, Array<{ name: string; description: string; read_only: boolean }>>
  client_config: Record<string, unknown>
  rate_limit: string
  checks: {
    route_registered: boolean
    active_tokens: number
    oauth_available?: boolean
    discovery_routes?: boolean
    metadata_valid?: boolean
    ok: boolean
    message: string
  }
  docs: string
}

interface OAuthOverview {
  connected_apps: ConnectedApp[]
  connected_apps_count: number
  mcp_status?: {
    connected: boolean
    tools_verified: boolean
    last_tool_call_at: string | null
  }
  last_authorization_attempt: Attempt | null
  recent_attempts: Attempt[]
  steps: ConnectionStep[]
}

interface Readiness {
  ok: boolean
  checked_at: string
  checks: ReadinessCheck[]
  steps: ConnectionStep[]
  summary: {
    connected_apps: number
    last_authorization_attempt: Attempt | null
  }
  message: string
}

const CAPABILITIES = [
  { value: 'agent:read', label: 'Чтение бизнес-данных своей организации', hint: 'Заказы, события, продажи; только организации владельца токена.' },
  { value: 'agent:system:read', label: 'Системная диагностика (только системный администратор)', hint: 'Журналы, очередь, бэкапы, путь сервера, глобальные настройки.' },
  { value: 'agent:content:read', label: 'Чтение контента своей организации', hint: 'Страницы, медиа, залы, схемы, SEO.' },
  { value: 'agent:events:write', label: 'Создавать черновики мероприятий', hint: 'Новая карточка сохраняется как черновик, без публикации.' },
  { value: 'agent:schemas:publish', label: 'Публиковать схемы залов', hint: 'Фиксирует геометрию версии после одобрения человеком.' },
  { value: 'agent:refunds:write', label: 'Готовить возвраты', hint: 'Возврат требует отдельного подтверждения REFUND.' },
  { value: 'agent:actions:confirm', label: 'Исполнять подтверждённые действия', hint: 'Без неё агент не сможет выполнить даже одобренное.' },
  { value: 'agent:content:write', label: 'Подготавливать изменения контента и витрины', hint: 'Черновики страниц/событий, тема и SEO. Применение после одобрения человеком.' },
]

const tab = ref<string>('connection')
const tabs = [
  { value: 'connection', label: 'Подключение' },
  { value: 'tokens', label: 'Токены (Bearer)' },
  { value: 'actions', label: 'Ожидают подтверждения' },
]

const connection = ref<AgentConnection | null>(null)
const overview = ref<OAuthOverview | null>(null)
const readiness = ref<Readiness | null>(null)
const tokens = ref<AgentToken[]>([])
const actions = ref<AgentAction[]>([])
const loading = ref(false)
const error = ref<string | null>(null)
const checkingReadiness = ref(false)
const readinessError = ref<string | null>(null)
const exporting = ref(false)
const advancedOpen = ref(false)

const issueOpen = ref(false)
const issueName = ref('Дежурный агент')
const issueEmail = ref('')
const selectedCapabilities = ref<string[]>(['agent:read'])
const oneTimeToken = ref<string | null>(null)

const steps = computed<ConnectionStep[]>(() => {
  const list = overview.value?.steps ?? connection.value?.steps ?? []
  if (list.length > 0) return list
  return [
    {
      key: 'endpoint',
      label: 'MCP-сервер доступен',
      description: connection.value?.checks.route_registered ? 'Маршрут /mcp зарегистрирован.' : 'Маршрут /mcp не зарегистрирован.',
      done: Boolean(connection.value?.checks.route_registered),
    },
    {
      key: 'oauth',
      label: 'OAuth 2.1 опубликован',
      description: connection.value?.checks.oauth_available ? 'Discovery и PKCE S256 доступны.' : 'Проверьте discovery-маршруты и метаданные OAuth.',
      done: Boolean(connection.value?.checks.oauth_available),
    },
  ]
})

const connectedApps = computed<ConnectedApp[]>(() => overview.value?.connected_apps ?? [])
const mcpStatus = computed(() => overview.value?.mcp_status ?? { connected: false, tools_verified: false, last_tool_call_at: null })
const lastAttempt = computed<Attempt | null>(() => overview.value?.last_authorization_attempt ?? null)
const recentAttempts = computed<Attempt[]>(() => overview.value?.recent_attempts ?? [])
const toolCount = computed(() =>
  Object.values(connection.value?.groups ?? {}).reduce((sum, list) => sum + list.length, 0))

const EVENT_LABELS: Record<string, string> = {
  'authorize.started': 'Начата авторизация',
  'authorize.client_resolved': 'MCP-клиент распознан',
  'authorize.login': 'Вход в Nabilet выполнен',
  'authorize.consent_shown': 'Показан экран подтверждения',
  'authorize.approved': 'Доступ подтверждён',
  'authorize.code_issued': 'Выдан код авторизации',
  'authorize.redirect_sent': 'Клиент перенаправлен',
  'authorize.denied': 'Доступ отклонён пользователем',
  'authorize.repeated': 'Повторная отправка формы',
  'authorize.session_lost': 'Сессия авторизации потеряна или истекла',
  'authorize.client_failed': 'Клиент не распознан',
  'authorize.invalid_redirect': 'Недопустимый redirect_uri',
  'authorize.invalid_request': 'Некорректный запрос авторизации',
  'authorize.login_failed': 'Неудачный вход в Nabilet',
  'token.request_received': 'Получен запрос на токен',
  'token.validation_passed': 'Проверка кода и PKCE пройдена',
  'token.issued': 'Токен выдан — приложение подключено',
  'token.refreshed': 'Токен обновлён',
  'token.exchange_failed': 'Ошибка обмена кода на токен',
  'mcp.authenticated': 'MCP-запрос с токеном принят',
  'mcp.initialized': 'MCP-сессия инициализирована',
  'mcp.tools_list': 'Получен список MCP-инструментов',
  'mcp.tools_call': 'Вызван MCP-инструмент',
  'mcp.request_rejected': 'MCP-запрос отклонён',
  'cimd.loaded': 'Документ клиента CIMD загружен',
  'cimd.fetch_failed': 'Не удалось загрузить документ клиента CIMD',
  'cimd.unsafe_host': 'CIMD-документ отклонён: небезопасный хост',
  'cimd.invalid_document': 'CIMD-документ не прошёл проверку',
  'cimd.disabled': 'CIMD отключён в настройках',
  'client.unknown': 'Неизвестный клиент',
}

const ERROR_LABELS: Record<string, string> = {
  invalid_client: 'Приложение не прошло проверку подлинности. Проверьте redirect_uri, ключи JWKS или client_id.',
  unknown_client: 'Сервер не знает этот client_id: документ CIMD недоступен или клиент не зарегистрирован.',
  invalid_redirect_uri: 'redirect_uri не входит в список, заявленный приложением.',
  unsupported_response_type: 'Приложение запросило неподдерживаемый response_type — нужен code.',
  pkce_s256_required: 'Приложение не передало PKCE S256 — подключение по OAuth 2.1 запрещено.',
  invalid_resource: 'Приложение указало resource, не совпадающий с URL этого MCP-сервера.',
  invalid_scope: 'Запрошены только неизвестные или недоступные права.',
  invalid_grant: 'Код авторизации или refresh-токен недействителен, истёк или уже использован.',
  invalid_request: 'Запрос составлен не по спецификации OAuth: не хватает обязательного параметра.',
  request_expired: 'Время ожидания подтверждения в браузере истекло. Начните подключение заново из ChatGPT.',
  pending_request_missing: 'Транзакция авторизации не найдена: возможно, истёк срок или ссылка открыта в другом браузере.',
  client_assertion_missing: 'Клиент объявил private_key_jwt, но не передал client_assertion.',
  unsupported_auth_method: 'Клиент использует метод аутентификации, не поддерживаемый сервером.',
  invalid_client_secret: 'Неверный client_secret.',
  claims_expired: 'client_assertion просрочен.',
  claims_aud_mismatch: 'aud в client_assertion не совпадает с адресом token endpoint.',
  claims_iss_mismatch: 'iss в client_assertion не совпадает с client_id.',
  claims_sub_mismatch: 'sub в client_assertion не совпадает с client_id.',
  invalid_signature: 'Подпись client_assertion не совпала с ключом из JWKS.',
  key_not_found: 'В JWKS нет ключа с указанным kid.',
  replayed_jti: 'client_assertion уже использован (повтор jti).',
  jwks_unavailable: 'Не удалось получить JWKS клиента.',
  jwks_uri_missing: 'Клиент не указал jwks_uri для private_key_jwt.',
  auth_method_incompatible: 'Документ клиента заявляет метод аутентификации, не поддерживаемый сервером.',
  network_error: 'Сервер не смог связаться с документом клиента или JWKS.',
  unsafe_host: 'Адрес документа клиента не прошёл проверку безопасности.',
  schema_mismatch: 'Документ клиента не соответствует CIMD-схеме.',
  unsafe_redirect_uri: 'Документ клиента содержит недопустимый redirect_uri.',
  too_many_redirects: 'Слишком много редиректов при загрузке документа клиента.',
  too_large: 'Документ клиента превышает допустимый размер.',
  code_already_used: 'Код авторизации уже использован — повторный обмен отклонён.',
  code_expired: 'Код авторизации истёк (обычно это несколько минут) — начните подключение заново из ChatGPT.',
  redirect_uri_mismatch: 'redirect_uri при обмене кода не совпал с тем, что был при авторизации.',
  resource_mismatch: 'resource при обмене кода не совпал с адресом этого MCP-сервера.',
  pkce_failed: 'Не пройдена проверка PKCE (code_verifier не подходит к code_challenge).',
  unknown_code: 'Сервер не нашёл такой код авторизации — вероятно, подключение уже завершалось или код недействителен.',
  refresh_invalid_or_expired: 'Refresh-токен недействителен, отозван или истёк.',
  refresh_already_rotated: 'Refresh-токен уже был обновлён другим запросом.',
  missing_params: 'В запросе на токен не хватает обязательного параметра.',
  unsupported_grant_type: 'Запрошен неподдерживаемый тип выдачи токена.',
  no_permitted_scopes: 'У пользователя больше нет прав на запрошенные разрешения.',
  owner_not_staff: 'Пользователь, выдавший доступ, больше не является администратором.',
}

function eventLabel(event: string): string {
  return EVENT_LABELS[event] ?? event
}

function attemptError(attempt: Attempt): string | null {
  const details = attempt.details ?? {}
  // Конкретная причина (например, pkce_failed) понятнее общего invalid_grant.
  const reason = details.reason || ''
  const code = details.error || reason
  if (!code) return null
  const key = reason && ERROR_LABELS[reason] ? reason : code
  const human = ERROR_LABELS[key]
  return human ? `${human} (код: ${key})` : `Код ошибки: ${code}`
}

function attemptTone(attempt: Attempt | null): 'mint' | 'rose' | 'sun' | 'neutral' {
  if (!attempt) return 'neutral'
  // Код ещё не обменян на токен: это не «успешное подключение», а
  // промежуточный шаг — иначе админка показывала бы «Успешно» до token.issued.
  if (attempt.result === 'ok' && attempt.event.startsWith('authorize.')) return 'sun'
  if (attempt.result === 'ok') return 'mint'
  if (attempt.result === 'in_progress') return 'sun'
  if (attempt.result === 'error') return 'rose'
  if (attempt.details?.error) return 'rose'
  return 'mint'
}

function attemptBadgeText(attempt: Attempt | null): string {
  const tone = attemptTone(attempt)
  if (tone === 'rose') return 'Ошибка'
  if (tone === 'sun') return attempt?.event.startsWith('authorize.') && attempt?.result === 'ok' ? 'Ждём обмен кода' : 'В процессе'
  return 'Успешно'
}

async function copyEndpoint(): Promise<void> {
  if (!connection.value) return
  try {
    await navigator.clipboard.writeText(connection.value.endpoint)
    ui.notify('mint', 'Адрес скопирован', 'Добавьте его в настройках MCP-клиента.')
  } catch {
    ui.notify('sun', 'Не удалось скопировать', 'Выделите и скопируйте адрес сервера вручную.')
  }
}

const approving = ref<AgentAction | null>(null)
const confirmPhrase = ref('')

async function load(): Promise<void> {
  loading.value = true
  error.value = null
  try {
    const [c, o, t, a] = await Promise.all([
      get<AgentConnection>('/admin/agent/connection'),
      get<OAuthOverview>('/admin/agent/oauth-overview'),
      get<AgentToken[]>('/admin/agent/tokens'),
      get<AgentAction[]>('/admin/agent/actions?per_page=50'),
    ])
    connection.value = c.data
    overview.value = o.data
    tokens.value = t.data
    actions.value = a.data
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Не удалось загрузить данные агента'
  } finally {
    loading.value = false
  }
}

async function checkReadiness(): Promise<void> {
  checkingReadiness.value = true
  readinessError.value = null
  try {
    const res = await get<Readiness>('/admin/agent/readiness')
    readiness.value = res.data
  } catch (e) {
    readiness.value = null
    readinessError.value = e instanceof Error ? e.message : 'Не удалось проверить готовность MCP'
  } finally {
    checkingReadiness.value = false
  }
}

async function exportReport(): Promise<void> {
  exporting.value = true
  try {
    const res = await get<Record<string, unknown>>('/admin/agent/diagnostic-report')
    const blob = new Blob([JSON.stringify(res.data, null, 2)], { type: 'application/json' })
    const url = URL.createObjectURL(blob)
    const link = document.createElement('a')
    link.href = url
    link.download = `nabilet-agent-report-${new Date().toISOString().slice(0, 10)}.json`
    document.body.appendChild(link)
    link.click()
    link.remove()
    URL.revokeObjectURL(url)
    ui.notify('mint', 'Отчёт скачан', 'Файл обезличен: без токенов, кодов и секретов.')
  } catch (e) {
    ui.notify('rose', 'Ошибка', e instanceof Error ? e.message : 'Не удалось сформировать отчёт')
  } finally {
    exporting.value = false
  }
}

function openIssue(): void {
  issueName.value = 'Дежурный агент'
  issueEmail.value = ''
  selectedCapabilities.value = ['agent:read']
  oneTimeToken.value = null
  issueOpen.value = true
}

async function issue(): Promise<void> {
  try {
    const res = await send<{ token: string }>('/admin/agent/tokens', 'POST', {
      name: issueName.value,
      email: issueEmail.value || null,
      abilities: selectedCapabilities.value,
    })
    oneTimeToken.value = res.data.token
    ui.notify('mint', 'Токен выпущен', 'Скопируйте его сейчас — позже он не показывается.')
    await load()
  } catch (e) {
    ui.notify('rose', 'Ошибка', e instanceof Error ? e.message : 'Не удалось выпустить токен')
  }
}

async function rotate(token: AgentToken): Promise<void> {
  if (!window.confirm(`Отозвать токен «${token.name}» и выпустить новый? Старый перестанет работать.`)) return
  try {
    const res = await send<{ token: string }>(`/admin/agent/tokens/${token.id}/rotate`, 'POST', {})
    oneTimeToken.value = res.data.token
    issueOpen.value = true
    ui.notify('mint', 'Токен обновлён', 'Старый токен отозван; скопируйте новый.')
    await load()
  } catch (e) {
    ui.notify('rose', 'Ошибка', e instanceof Error ? e.message : 'Не удалось обновить токен')
  }
}

async function revoke(token: AgentToken): Promise<void> {
  if (!window.confirm(`Отозвать токен «${token.name}»? Агент потеряет доступ сразу.`)) return
  try {
    await send(`/admin/agent/tokens/${token.id}`, 'DELETE')
    ui.notify('mint', 'Токен отозван', token.name)
    await load()
  } catch (e) {
    ui.notify('rose', 'Ошибка', e instanceof Error ? e.message : 'Не удалось отозвать токен')
  }
}

async function copyToken(): Promise<void> {
  if (!oneTimeToken.value) return
  try {
    await navigator.clipboard.writeText(oneTimeToken.value)
    ui.notify('mint', 'Скопировано', 'Токен в буфере обмена.')
  } catch {
    ui.notify('sun', 'Скопируйте вручную', oneTimeToken.value)
  }
}

function openApprove(action: AgentAction): void {
  approving.value = action
  confirmPhrase.value = ''
}

async function approve(): Promise<void> {
  if (!approving.value) return
  try {
    await send(`/admin/agent/actions/${approving.value.id}/approve`, 'POST', {
      confirm_phrase: confirmPhrase.value,
    })
    ui.notify('mint', 'Действие одобрено', 'Агент сможет исполнить его вызовом confirm_agent_action.')
    approving.value = null
    await load()
  } catch (e) {
    ui.notify('rose', 'Ошибка', e instanceof Error ? e.message : 'Не удалось одобрить')
  }
}

async function reject(action: AgentAction): Promise<void> {
  if (!window.confirm('Отклонить это действие?')) return
  try {
    await send(`/admin/agent/actions/${action.id}/reject`, 'POST', {})
    ui.notify('neutral', 'Действие отклонено', action.summary)
    await load()
  } catch (e) {
    ui.notify('rose', 'Ошибка', e instanceof Error ? e.message : 'Не удалось отклонить')
  }
}

const pending = () => actions.value.filter(a => a.status === 'pending' || a.status === 'approved')
const statusTone = (s: string): 'sun' | 'mint' | 'rose' | 'neutral' => {
  if (s === 'pending') return 'sun'
  if (s === 'approved') return 'mint'
  if (s === 'failed' || s === 'rejected') return 'rose'
  return 'neutral'
}

onMounted(load)
</script>

<template>
  <div class="space-y-6">
    <header class="flex flex-wrap items-start justify-between gap-3">
      <div>
        <h1 class="text-xl font-semibold text-content">ИИ-агент</h1>
        <p class="mt-1 max-w-3xl text-sm text-subtle">
          Подключение ChatGPT и других MCP-клиентов по OAuth 2.1 — персональный Bearer-токен
          для этого не нужен. Токены ниже нужны только клиентам с поддержкой Bearer.
          Изменения агент только подготавливает: вы видите резюме и одобряете его вручную.
        </p>
      </div>
      <div class="flex flex-wrap gap-2">
        <NButton variant="ghost" size="sm" :disabled="loading" @click="load">Обновить</NButton>
        <NButton variant="ghost" size="sm" :disabled="exporting" @click="exportReport">
          {{ exporting ? 'Сборка отчёта…' : 'Экспорт обезличенного отчёта' }}
        </NButton>
        <NButton variant="primary" size="sm" @click="openIssue">Выпустить токен</NButton>
      </div>
    </header>

    <p v-if="error" role="alert" class="rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-sm text-rose-300">
      {{ error }}
    </p>

    <NSegmented v-model="tab" :segments="tabs" class="mb-5" />

    <template v-if="['connection', 'tokens', 'actions'].includes(tab)">
    <section v-if="connection && tab === 'connection'" class="space-y-4">
      <div class="rounded-xl border border-line bg-surface p-4">
        <div class="flex flex-wrap items-start justify-between gap-3">
          <div>
            <h2 class="text-base font-semibold text-content">Подключение MCP</h2>
            <p class="mt-1 text-sm text-subtle">{{ connection.transport }} · {{ connection.rate_limit }}</p>
          </div>
          <NBadge :tone="connection.checks.ok ? 'mint' : 'sun'">
            {{ connection.checks.ok ? 'Готово к подключению' : 'Требуется настройка' }}
          </NBadge>
        </div>
        <p class="mt-3 text-sm" :class="connection.checks.ok ? 'text-mint-300' : 'text-sun-300'">
          {{ connection.checks.message }}
        </p>
        <p class="mt-1 text-xs text-subtle">
          OAuth 2.1: {{ connection.oauth?.available ? 'включён' : 'недоступен' }} ·
          PKCE {{ connection.oauth?.pkce ?? 'S256' }} ·
          аутентификация клиента: {{ (connection.oauth?.client_auth_methods ?? ['none']).join(', ') }}
        </p>
        <p v-if="!connection.checks.ok" class="mt-2 text-xs text-sun-300">
          Администратору: проверьте, что миграции OAuth применены, а discovery-маршруты и
          <code class="rounded bg-surface-2 px-1">config/oauth.php</code> не отключены.
        </p>

        <div class="mt-4 rounded-xl border border-line p-4">
          <h3 class="text-sm font-semibold text-content">Шкала подключения</h3>
          <ol class="mt-3 space-y-2">
            <li v-for="(step, index) in steps" :key="step.key" class="flex items-start gap-3">
              <span
                class="mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center rounded-full text-xs font-semibold"
                :class="step.done ? 'bg-mint-500/20 text-mint-300' : 'bg-surface-2 text-subtle'"
              >{{ step.done ? '✓' : index + 1 }}</span>
              <span>
                <span class="block text-sm" :class="step.done ? 'text-content' : 'text-subtle'">{{ step.label }}</span>
                <span class="block text-xs text-subtle">{{ step.description }}</span>
              </span>
            </li>
          </ol>
        </div>
      </div>

      <div class="rounded-xl border border-line bg-surface p-4">
        <div class="flex flex-wrap items-start justify-between gap-3">
          <div class="min-w-0">
            <h2 class="text-base font-semibold text-content">Адрес MCP-сервера</h2>
            <p class="mt-1 break-all font-mono text-sm text-content">{{ connection.endpoint }}</p>
          </div>
          <NButton variant="primary" size="sm" @click="copyEndpoint">Скопировать адрес MCP</NButton>
        </div>
        <h3 class="mt-4 text-sm font-semibold text-content">Как подключить ChatGPT</h3>
        <ol class="mt-2 list-inside list-decimal space-y-1 text-sm text-content">
          <li>Скопируйте адрес MCP-сервера кнопкой выше.</li>
          <li>В ChatGPT откройте настройки коннекторов (разработчик) и добавьте новый MCP-сервер с этим URL.</li>
          <li>ChatGPT сам пройдёт discovery OAuth, откроет страницу Nabilet — войдите и подтвердите доступ.</li>
          <li>Вернитесь в ChatGPT и попросите выполнить инструмент только для чтения, например «получить версию приложения».</li>
        </ol>
        <p class="mt-3 text-xs text-subtle">
          Redirect URI приложения: <code class="rounded bg-surface-2 px-1">https://chatgpt.com/connector_platform_oauth_redirect</code>.
          Персональный Bearer-токен для OAuth-подключения не требуется.
        </p>
        <div class="mt-4 flex flex-wrap items-center gap-2">
          <NButton variant="ghost" size="sm" :disabled="checkingReadiness" @click="checkReadiness">
            {{ checkingReadiness ? 'Проверка…' : 'Проверить готовность MCP' }}
          </NButton>
          <span class="text-xs text-subtle">Проверка выполняется на сервере и не обращается к внешним сервисам.</span>
        </div>
        <p v-if="readinessError" role="alert" class="mt-3 rounded-lg border border-rose-500/30 bg-rose-500/10 p-3 text-sm text-rose-300">
          {{ readinessError }}
        </p>
        <div v-if="readiness" class="mt-3 rounded-lg border p-3 text-sm"
             :class="readiness.ok ? 'border-mint-500/30 bg-mint-500/10' : 'border-sun-500/30 bg-sun-500/10'">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <span class="font-medium" :class="readiness.ok ? 'text-mint-300' : 'text-sun-300'">{{ readiness.message }}</span>
            <NBadge :tone="readiness.ok ? 'mint' : 'sun'">{{ readiness.ok ? 'Готово' : 'Есть замечания' }}</NBadge>
          </div>
          <ul class="mt-2 space-y-1">
            <li v-for="check in readiness.checks" :key="check.key" class="flex items-start gap-2">
              <span :class="check.ok ? 'text-mint-300' : 'text-rose-300'">{{ check.ok ? '✓' : '✕' }}</span>
              <span>
                <span class="block text-content">{{ check.label }}</span>
                <span class="block text-xs text-subtle">{{ check.detail }}</span>
              </span>
            </li>
          </ul>
          <p class="mt-2 text-xs text-subtle">Проверено: {{ readiness.checked_at }}</p>
        </div>
      </div>

      <div class="grid gap-4 lg:grid-cols-2">
        <div class="rounded-xl border border-line bg-surface p-4">
          <div class="flex items-center justify-between gap-2">
            <h2 class="text-base font-semibold text-content">Последняя попытка авторизации</h2>
            <NBadge v-if="lastAttempt" :tone="attemptTone(lastAttempt)">
              {{ attemptBadgeText(lastAttempt) }}
            </NBadge>
          </div>
          <div v-if="!lastAttempt" class="mt-2 text-sm text-subtle">
            Попыток авторизации ещё не было. Она появится здесь после первого подключения из ChatGPT.
          </div>
          <div v-else class="mt-2 space-y-1 text-sm">
            <p class="text-content">
              <span class="font-medium">{{ eventLabel(lastAttempt.event) }}</span>
              <code class="ml-2 text-xs text-subtle">{{ lastAttempt.event }}</code>
            </p>
            <p class="text-xs text-subtle">
              {{ lastAttempt.created_at }}
              <template v-if="lastAttempt.client_name"> · {{ lastAttempt.client_name }}</template>
            </p>
            <p v-if="attemptError(lastAttempt)" role="alert" class="rounded-lg border border-rose-500/30 bg-rose-500/10 p-2 text-xs text-rose-300">
              {{ attemptError(lastAttempt) }}
            </p>
            <p v-if="recentAttempts.length > 1" class="pt-1 text-xs text-subtle">
              Последние события: <span v-for="(item, idx) in recentAttempts.slice(0, 4)" :key="item.id">
                <span v-if="idx > 0"> · </span>{{ eventLabel(item.event) }}
              </span>
            </p>
          </div>
        </div>

        <div class="rounded-xl border border-line bg-surface p-4">
          <div class="flex items-center justify-between gap-2">
            <h2 class="text-base font-semibold text-content">Подключённые приложения</h2>
            <NBadge :tone="connectedApps.length > 0 ? 'mint' : 'neutral'">{{ connectedApps.length }}</NBadge>
          </div>
          <div v-if="connectedApps.length === 0" class="mt-2 text-sm text-subtle">
            Пока ни одно OAuth-приложение не подключено. Приложение появится здесь только после того,
            как браузер вернётся в ChatGPT и тот обменяет код на токен.
          </div>
          <ul v-else class="mt-2 space-y-2">
            <li v-for="app in connectedApps" :key="app.id" class="rounded-lg border border-line p-3 text-sm">
              <div class="flex flex-wrap items-center justify-between gap-2">
                <span class="font-medium text-content">{{ app.client_name }}</span>
                <NBadge tone="mint">подключено</NBadge>
              </div>
              <p class="mt-1 text-xs text-subtle">
                <template v-if="app.user_email">{{ app.user_email }} · </template>
                <template v-if="app.last_used_at">использовано {{ app.last_used_at }} · </template>
                действует до {{ app.expires_at }}
              </p>
              <p class="mt-1 text-xs text-subtle">Права: {{ app.scopes.join(', ') || '—' }}</p>
            </li>
          </ul>
          <div class="mt-3 rounded-lg border border-line p-3 text-xs">
            <div class="flex flex-wrap items-center justify-between gap-2">
              <span class="font-medium text-content">Работоспособность MCP-инструментов</span>
              <NBadge :tone="mcpStatus.tools_verified ? 'mint' : (mcpStatus.connected ? 'sun' : 'neutral')">
                {{ mcpStatus.tools_verified ? 'Проверено' : (mcpStatus.connected ? 'Ожидает первого вызова' : 'Нет подключений') }}
              </NBadge>
            </div>
            <p class="mt-1 text-subtle">
              <template v-if="mcpStatus.tools_verified">
                Есть успешный вызов инструмента<template v-if="mcpStatus.last_tool_call_at"> ({{ mcpStatus.last_tool_call_at }})</template>.
              </template>
              <template v-else-if="mcpStatus.connected">
                Токен выдан, но вызова инструмента ещё не было. Попросите ChatGPT выполнить инструмент только для чтения.
              </template>
              <template v-else>
                Статус появится после подключения приложения и первого вызова инструмента.
              </template>
            </p>
          </div>
        </div>
      </div>

      <details class="rounded-xl border border-line bg-surface p-4 text-sm">
        <summary class="cursor-pointer text-subtle">Конфигурация клиента (OpenCode / Codex)</summary>
        <pre class="mt-2 overflow-x-auto rounded-lg bg-surface-2 p-3 text-xs text-content">{{ JSON.stringify(connection.client_config, null, 2) }}</pre>
      </details>

      <details class="rounded-xl border border-line bg-surface p-4 text-sm">
        <summary class="cursor-pointer text-subtle">Инструменты MCP ({{ toolCount }})</summary>
        <div class="mt-4 grid gap-4 text-sm md:grid-cols-2">
          <div v-for="(tools, group) in connection.groups" :key="group">
            <h3 class="text-xs uppercase tracking-wide text-subtle">
              {{ group === 'diagnostics' ? 'Диагностика (read-only)' : (group === 'content' ? 'Контент и проверки (read-only)' : 'Данные и подготовка действий') }}
            </h3>
            <ul class="mt-2 space-y-1">
              <li v-for="tool in tools" :key="tool.name" class="text-content">
                <code class="text-xs">{{ tool.name }}</code>
                <span v-if="tool.read_only" class="ml-1 text-xs text-subtle">· только чтение</span>
              </li>
            </ul>
          </div>
        </div>
      </details>

      <div class="rounded-xl border border-line bg-surface p-4">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <div>
            <h2 class="text-base font-semibold text-content">Расширенные настройки OAuth</h2>
            <p class="mt-1 text-xs text-subtle">
              Клиенты, согласия, журнал аудита и диагностика — для администраторов и разбора инцидентов.
            </p>
          </div>
          <NButton variant="ghost" size="sm" @click="advancedOpen = !advancedOpen">
            {{ advancedOpen ? 'Скрыть' : 'Показать расширенные настройки' }}
          </NButton>
        </div>
        <div v-if="advancedOpen" class="mt-4">
          <AdminOAuthPanel initial-tab="overview" />
        </div>
      </div>

      <p class="text-xs text-subtle">
        Инструкция: <code>{{ connection.docs }}</code>. Назначение полномочий — во вкладке «Токены (Bearer)».
      </p>
    </section>

    <section v-if="tab === 'actions'">
      <h2 class="mb-3 text-base font-semibold text-content">Ожидают подтверждения</h2>
      <div v-if="loading" class="text-sm text-subtle">Загрузка…</div>
      <div v-else-if="pending().length === 0" class="rounded-xl border border-line p-6 text-center text-sm text-subtle">
        Нет действий, ожидающих одобрения.
      </div>
      <ul v-else class="space-y-2">
        <li v-for="action in pending()" :key="action.id"
            class="rounded-xl border border-line bg-surface p-4">
          <div class="flex flex-wrap items-start justify-between gap-3">
            <div class="min-w-0">
              <div class="flex items-center gap-2">
                <code class="text-xs text-subtle">{{ action.action }}</code>
                <NBadge :tone="statusTone(action.status)">{{ action.status }}</NBadge>
              </div>
              <p class="mt-1 text-sm text-content">{{ action.summary }}</p>
              <p class="mt-1 text-xs text-subtle">
                Создано {{ action.created_at }} · действует до {{ action.expires_at }}
              </p>
              <p v-if="action.error" class="mt-1 text-xs text-rose-400">Ошибка: {{ action.error }}</p>
            </div>
            <div v-if="action.status === 'pending'" class="flex shrink-0 gap-2">
              <NButton variant="ghost" size="sm" @click="reject(action)">Отклонить</NButton>
              <NButton variant="primary" size="sm" @click="openApprove(action)">Одобрить</NButton>
            </div>
          </div>
        </li>
      </ul>
    </section>

    <section v-if="tab === 'tokens'">
      <h2 class="mb-1 text-base font-semibold text-content">Персональные токены (Bearer)</h2>
      <p class="mb-3 text-xs text-subtle">
        Нужны только клиентам, которые умеют подключаться по статическому
        <code class="rounded bg-surface-2 px-1">Authorization: Bearer</code>. Для ChatGPT используйте OAuth 2.1 во вкладке «Подключение».
      </p>
      <div v-if="tokens.length === 0" class="rounded-xl border border-line p-6 text-center text-sm text-subtle">
        Токенов пока нет. Для OAuth-подключения они не требуются.
      </div>
      <div v-else class="overflow-x-auto rounded-xl border border-line">
        <table class="w-full text-sm">
          <thead class="bg-surface-2 text-left text-xs uppercase tracking-wide text-subtle">
            <tr><th class="p-3">Название</th><th class="p-3">Полномочия</th><th class="p-3">Создан</th><th class="p-3">Использован</th><th class="p-3"></th></tr>
          </thead>
          <tbody>
            <tr v-for="token in tokens" :key="token.id" class="border-t border-line">
              <td class="p-3 font-medium text-content">{{ token.name }}</td>
              <td class="p-3">
                <div class="flex flex-wrap gap-1">
                  <NBadge v-for="a in token.abilities" :key="a" tone="neutral">{{ a }}</NBadge>
                </div>
              </td>
              <td class="p-3 text-xs text-subtle">{{ token.created_at }}</td>
              <td class="p-3 text-xs text-subtle">{{ token.last_used_at ?? 'никогда' }}</td>
              <td class="p-3">
                <div class="flex gap-2">
                  <NButton variant="ghost" size="sm" @click="rotate(token)">Обновить</NButton>
                  <NButton variant="ghost" size="sm" @click="revoke(token)">Отозвать</NButton>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>

    <NModal :open="issueOpen" title="Выпустить токен ИИ-агента" @close="issueOpen = false">
      <div v-if="oneTimeToken" class="space-y-3">
        <p class="text-sm text-content">Скопируйте токен сейчас — он больше не покажется.</p>
        <code class="block break-all rounded-lg bg-surface-2 p-3 text-xs text-brand-300">{{ oneTimeToken }}</code>
        <NButton variant="primary" size="sm" @click="copyToken">Скопировать</NButton>
      </div>
      <form v-else class="space-y-4" @submit.prevent="issue">
        <NInput v-model="issueName" label="Название токена" required />
        <NInput v-model="issueEmail" label="E-mail сотрудника (необязательно)" placeholder="Оставьте пустым — токен будет от вашего имени" />
        <div>
          <p class="mb-2 text-sm font-medium text-content">Полномочия</p>
          <label v-for="cap in CAPABILITIES" :key="cap.value"
                 class="mb-2 flex cursor-pointer items-start gap-3 rounded-xl border border-line p-3">
            <input v-model="selectedCapabilities" type="checkbox" :value="cap.value"
                   class="mt-0.5 h-4 w-4 rounded border-line text-brand-500 accent-brand-500" />
            <span>
              <span class="block text-sm text-content">{{ cap.label }}</span>
              <span class="block text-xs text-subtle">{{ cap.hint }}</span>
            </span>
          </label>
          <p class="text-xs text-subtle">Полномочия назначаются явно — выберите только необходимые.</p>
        </div>
        <div class="flex justify-end gap-2">
          <NButton variant="ghost" size="sm" type="button" @click="issueOpen = false">Отмена</NButton>
          <NButton variant="primary" size="sm" type="submit">Выпустить</NButton>
        </div>
      </form>
    </NModal>

    <NModal :open="approving !== null" :title="`Одобрить: ${approving?.action ?? ''}`" @close="approving = null">
      <div class="space-y-4">
        <p class="text-sm text-content">{{ approving?.summary }}</p>
        <NInput v-if="approving?.action === 'refund'" v-model="confirmPhrase"
                label="Для возврата введите REFUND" placeholder="REFUND" />
        <div class="flex justify-end gap-2">
          <NButton variant="ghost" size="sm" @click="approving = null">Отмена</NButton>
          <NButton variant="primary" size="sm" @click="approve">Одобрить</NButton>
        </div>
      </div>
    </NModal>
    </template>
  </div>
</template>
