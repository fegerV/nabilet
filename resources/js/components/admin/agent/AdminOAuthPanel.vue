<script setup lang="ts">
/**
 * Раздел «ИИ-агент» → OAuth 2.1. Все адреса приходят с сервера (из APP_URL),
 * поэтому панель не зависит от домена установки. Секреты и токены в ответах
 * отсутствуют: client_id показывается один раз при создании, токены — никогда.
 */
import { onMounted, ref } from 'vue'
import NBadge from '@/components/ui/NBadge.vue'
import NButton from '@/components/ui/NButton.vue'
import NInput from '@/components/ui/NInput.vue'
import NModal from '@/components/ui/NModal.vue'
import NSegmented from '@/components/ui/NSegmented.vue'
import { get, send } from '@/lib/api'
import { useUiStore } from '@/stores/ui'

interface Settings {
  enabled: boolean
  endpoints: Record<string, string>
  ttl: Record<string, number>
  scopes: Record<string, string>
  checks: Record<string, boolean>
  features: Record<string, boolean>
  session: { driver: string; domain: string; secure: boolean; same_site: string }
}
interface Client {
  id: number
  name: string
  type: string
  client_id: string
  redirect_uris: string[]
  token_endpoint_auth_method: string
  last_used_at: string | null
  created_at: string | null
}
interface Grant {
  id: number
  user_email: string | null
  client_name: string | null
  scopes: string[]
  audience: string
  expires_at: string
  last_used_at: string | null
  status: string
}
interface Consent {
  id: number
  user_email: string | null
  client_id: string
  scopes: string[]
  resource: string
  expires_at: string
}
interface AuditRow {
  id: number
  event: string
  user_id: number | null
  details: Record<string, unknown>
  ip: string | null
  created_at: string | null
}
interface Diagnostics {
  endpoints: Record<string, string>
  checks: Record<string, boolean>
  stats: Record<string, number>
}
interface Instructions {
  endpoints: Record<string, string>
  client_config: Record<string, unknown>
  modes: Record<string, { title: string; mcp_url: string; instructions: string; [key: string]: unknown }>
  chatgpt: string
  codex: string
  bearer: string
}

const props = withDefaults(defineProps<{ initialTab?: string; compact?: boolean }>(), { initialTab: 'overview', compact: false })
const ui = useUiStore()
const tab = ref<string>(props.initialTab)
const tabs = [
  { value: 'overview', label: 'Обзор' },
  { value: 'clients', label: 'Клиенты' },
  { value: 'grants', label: 'Авторизации' },
  { value: 'consents', label: 'Разрешения' },
  { value: 'audit', label: 'Журнал' },
  { value: 'diagnostics', label: 'Диагностика' },
  { value: 'instructions', label: 'Инструкции' },
]

const settings = ref<Settings | null>(null)
const features = ref({ cimd_enabled: true, dcr_enabled: true })
const probeUrl = ref('https://chatgpt.com/oauth/client.json')
const probeResult = ref<Record<string, unknown> | null>(null)
const savingFeatures = ref(false)
const clients = ref<Client[]>([])
const grants = ref<Grant[]>([])
const consents = ref<Consent[]>([])
const audit = ref<AuditRow[]>([])
const diagnostics = ref<Diagnostics | null>(null)
const instructions = ref<Instructions | null>(null)
const loading = ref(false)
const error = ref<string | null>(null)

const createOpen = ref(false)
const newName = ref('ChatGPT')
const newRedirects = ref('https://chatgpt.com/connector_platform_oauth_redirect')
const createdClientId = ref<string | null>(null)

async function load(): Promise<void> {
  loading.value = true
  error.value = null
  try {
    const path = tab.value
    if (path === 'overview') {
      settings.value = (await get<Settings>('/admin/oauth/settings')).data
      features.value = { ...features.value, ...settings.value.features }
    } else if (path === 'clients') {
      clients.value = (await get<Client[]>('/admin/oauth/clients')).data
    } else if (path === 'grants') {
      grants.value = (await get<Grant[]>('/admin/oauth/authorizations')).data
    } else if (path === 'consents') {
      consents.value = (await get<Consent[]>('/admin/oauth/consents')).data
    } else if (path === 'audit') {
      audit.value = (await get<AuditRow[]>('/admin/oauth/audit?per_page=50')).data
    } else if (path === 'diagnostics') {
      diagnostics.value = (await get<Diagnostics>('/admin/oauth/diagnostics')).data
    } else {
      instructions.value = (await get<Instructions>('/admin/oauth/instructions')).data
    }
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Не удалось загрузить данные OAuth'
  } finally {
    loading.value = false
  }
}

function switchTab(value: string): void {
  tab.value = value
  void load()
}

async function createClient(): Promise<void> {
  try {
    const redirect_uris = newRedirects.value
      .split(/[\n,]+/)
      .map((s) => s.trim())
      .filter(Boolean)
    const res = await send<{ client_id: string }>('/admin/oauth/clients', 'POST', {
      name: newName.value,
      redirect_uris,
    })
    createdClientId.value = res.data.client_id
    ui.notify('mint', 'Клиент создан', 'client_id показан один раз — скопируйте его.')
    await load()
  } catch (e) {
    ui.notify('rose', 'Ошибка', e instanceof Error ? e.message : 'Не удалось создать клиента')
  }
}

async function removeClient(id: number): Promise<void> {
  if (!window.confirm('Удалить клиента и отозвать все его токены?')) return
  try {
    await send(`/admin/oauth/clients/${id}`, 'DELETE')
    ui.notify('mint', 'Клиент удалён')
    await load()
  } catch (e) {
    ui.notify('rose', 'Ошибка', e instanceof Error ? e.message : 'Не удалось удалить клиента')
  }
}

async function revokeGrant(id: number): Promise<void> {
  if (!window.confirm('Отозвать эту авторизацию?')) return
  try {
    await send(`/admin/oauth/authorizations/${id}`, 'DELETE')
    ui.notify('mint', 'Авторизация отозвана')
    await load()
  } catch (e) {
    ui.notify('rose', 'Ошибка', e instanceof Error ? e.message : 'Не удалось отозвать')
  }
}

async function revokeConsent(id: number): Promise<void> {
  if (!window.confirm('Отозвать согласие и все связанные токены?')) return
  try {
    await send(`/admin/oauth/consents/${id}`, 'DELETE')
    ui.notify('mint', 'Согласие отозвано')
    await load()
  } catch (e) {
    ui.notify('rose', 'Ошибка', e instanceof Error ? e.message : 'Не удалось отозвать')
  }
}

async function copy(text: string, title = 'Скопировано'): Promise<void> {
  try {
    await navigator.clipboard.writeText(text)
    ui.notify('mint', title)
  } catch {
    ui.notify('sun', 'Не удалось скопировать', 'Выделите текст вручную.')
  }
}

async function saveFeatures(): Promise<void> {
  savingFeatures.value = true
  try {
    const res = await send<{ data: Record<string, boolean> }>('/admin/oauth/settings', 'PATCH', {
      cimd_enabled: features.value.cimd_enabled,
      dcr_enabled: features.value.dcr_enabled,
    })
    features.value = { ...features.value, ...res.data }
    ui.notify('mint', 'Настройки сохранены')
    await load()
  } catch (e) {
    ui.notify('rose', 'Ошибка', e instanceof Error ? e.message : 'Не удалось сохранить настройки')
  } finally {
    savingFeatures.value = false
  }
}

async function probeCimd(): Promise<void> {
  try {
    const res = await send<{ data: Record<string, unknown> }>('/admin/oauth/cimd/probe', 'POST', {
      url: probeUrl.value.trim(),
    })
    probeResult.value = res.data
  } catch (e) {
    ui.notify('rose', 'Ошибка', e instanceof Error ? e.message : 'Не удалось проверить CIMD')
  }
}

onMounted(load)
</script>

<template>
  <div class="space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <div>
        <h2 class="text-base font-semibold text-content">OAuth 2.1 для MCP</h2>
        <p class="mt-1 text-sm text-subtle">Authorization Code + PKCE S256, CIMD и DCR. Адреса формируются из APP_URL.</p>
      </div>
      <NButton variant="ghost" size="sm" @click="load">Обновить</NButton>
    </div>

    <p v-if="error" role="alert" class="rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-sm text-rose-300">{{ error }}</p>
    <NSegmented v-if="!compact" :model-value="tab" :segments="tabs" aria-label="Разделы OAuth" @update:model-value="switchTab" />

    <div v-if="loading" class="text-sm text-subtle">Загрузка…</div>

    <template v-else-if="tab === 'overview' && settings">
      <section class="rounded-xl border border-line bg-surface p-4">
        <div class="flex items-center justify-between">
          <h3 class="font-semibold text-content">Состояние сервера авторизации</h3>
          <NBadge :tone="settings.enabled ? 'mint' : 'rose'">{{ settings.enabled ? 'Включён' : 'Отключён' }}</NBadge>
        </div>
        <dl class="mt-4 grid gap-3 text-sm sm:grid-cols-2">
          <div v-for="(url, name) in settings.endpoints" :key="name">
            <dt class="text-xs uppercase tracking-wide text-subtle">{{ name }}</dt>
            <dd class="mt-1 break-all font-mono text-xs text-content">{{ url }}</dd>
          </div>
        </dl>
        <h4 class="mt-5 text-sm font-semibold text-content">Проверки маршрутов</h4>
        <div class="mt-2 flex flex-wrap gap-2">
          <NBadge v-for="(ok, name) in settings.checks" :key="name" :tone="ok ? 'mint' : 'rose'">
            {{ name }}: {{ ok ? 'OK' : 'нет' }}
          </NBadge>
        </div>
        <h4 class="mt-5 text-sm font-semibold text-content">Сессии consent</h4>
        <p class="mt-1 text-xs text-subtle">
          driver: <code>{{ settings.session.driver }}</code> ·
          domain: <code>{{ settings.session.domain || '(текущий хост)' }}</code> ·
          secure: <code>{{ settings.session.secure ? 'on' : 'off' }}</code> ·
          SameSite: <code>{{ settings.session.same_site }}</code>
        </p>
        <p v-if="settings.session.driver === 'file'" class="mt-1 text-xs text-sun-300">
          На шаред-хостинге надёжнее <code>database</code>: файловые сессии не работают
          при нескольких PHP-воркерах.
        </p>

        <h4 class="mt-5 text-sm font-semibold text-content">Механизмы регистрации клиентов</h4>
        <div class="mt-2 space-y-2 text-sm">
          <label class="flex items-center gap-3 rounded-lg bg-surface-2 p-3">
            <input v-model="features.cimd_enabled" type="checkbox" class="h-4 w-4 accent-brand-500">
            <span class="text-content">CIMD — client_id как HTTPS URL с JSON-документом</span>
          </label>
          <label class="flex items-center gap-3 rounded-lg bg-surface-2 p-3">
            <input v-model="features.dcr_enabled" type="checkbox" class="h-4 w-4 accent-brand-500">
            <span class="text-content">DCR — динамическая регистрация через /oauth/register</span>
          </label>
          <p class="text-xs text-subtle">
            Если CIMD работает ненадёжно — выключите его: сервер перестанет заявлять
            <code>client_id_metadata_document_supported</code>, и клиенты перейдут на DCR.
            Redirect URI, PKCE, resource и scopes проверяются в обоих режимах.
          </p>
          <NButton variant="primary" size="sm" :loading="savingFeatures" @click="saveFeatures">Сохранить</NButton>
        </div>

        <h4 class="mt-5 text-sm font-semibold text-content">Проверка CIMD-документа</h4>
        <div class="mt-2 flex flex-wrap gap-2">
          <input v-model="probeUrl" class="min-w-[280px] flex-1 rounded-lg border border-line bg-surface-2 px-3 py-2 font-mono text-xs text-content" placeholder="https://chatgpt.com/oauth/client.json">
          <NButton variant="ghost" size="sm" @click="probeCimd">Проверить</NButton>
        </div>
        <pre v-if="probeResult" class="mt-2 overflow-x-auto rounded-lg bg-surface-2 p-3 text-xs text-content">{{ JSON.stringify(probeResult, null, 2) }}</pre>

        <h4 class="mt-5 text-sm font-semibold text-content">Scopes</h4>
        <ul class="mt-2 space-y-1 text-sm text-content">
          <li v-for="(label, scope) in settings.scopes" :key="scope">
            <code class="text-xs text-brand-300">{{ scope }}</code> — {{ label }}
          </li>
        </ul>
        <p class="mt-4 text-xs text-subtle">
          Access token: {{ settings.ttl.access_token_seconds }} с · refresh: {{ settings.ttl.refresh_token_seconds }} с ·
          authorization code: {{ settings.ttl.authorization_code_seconds }} с.
        </p>
      </section>
    </template>

    <template v-else-if="tab === 'clients'">
      <div class="flex justify-end">
        <NButton variant="primary" size="sm" @click="createOpen = true">Добавить клиента</NButton>
      </div>
      <div class="overflow-x-auto rounded-xl border border-line bg-surface">
        <table class="w-full text-sm">
          <thead class="text-xs uppercase tracking-wide text-subtle">
            <tr><th class="p-3 text-left">Клиент</th><th class="p-3 text-left">Тип</th><th class="p-3 text-left">Redirect URI</th><th class="p-3 text-left">Действие</th></tr>
          </thead>
          <tbody>
            <tr v-for="client in clients" :key="client.id" class="border-t border-line">
              <td class="p-3"><span class="font-medium text-content">{{ client.name }}</span><br><code class="text-xs text-subtle">{{ client.client_id }}</code></td>
              <td class="p-3"><NBadge :tone="client.type === 'registered' ? 'brand' : 'sky'">{{ client.type }}</NBadge></td>
              <td class="p-3 text-xs text-subtle"><span v-for="uri in client.redirect_uris" :key="uri" class="block break-all">{{ uri }}</span></td>
              <td class="p-3"><NButton variant="danger" size="sm" @click="removeClient(client.id)">Удалить</NButton></td>
            </tr>
            <tr v-if="!clients.length"><td colspan="4" class="p-4 text-center text-subtle">Клиентов нет</td></tr>
          </tbody>
        </table>
      </div>
    </template>

    <template v-else-if="tab === 'grants'">
      <div class="overflow-x-auto rounded-xl border border-line bg-surface">
        <table class="w-full text-sm">
          <thead class="text-xs uppercase tracking-wide text-subtle">
            <tr><th class="p-3 text-left">Пользователь</th><th class="p-3 text-left">Клиент</th><th class="p-3 text-left">Scopes</th><th class="p-3 text-left">Статус</th><th class="p-3 text-left">Действие</th></tr>
          </thead>
          <tbody>
            <tr v-for="grant in grants" :key="grant.id" class="border-t border-line">
              <td class="p-3 text-content">{{ grant.user_email }}</td>
              <td class="p-3 text-content">{{ grant.client_name }}</td>
              <td class="p-3 text-xs text-subtle"><NBadge v-for="s in grant.scopes" :key="s" tone="neutral" class="mr-1">{{ s }}</NBadge></td>
              <td class="p-3"><NBadge :tone="grant.status === 'active' ? 'mint' : 'neutral'">{{ grant.status }}</NBadge></td>
              <td class="p-3"><NButton variant="danger" size="sm" @click="revokeGrant(grant.id)">Отозвать</NButton></td>
            </tr>
            <tr v-if="!grants.length"><td colspan="5" class="p-4 text-center text-subtle">Авторизаций нет</td></tr>
          </tbody>
        </table>
      </div>
    </template>

    <template v-else-if="tab === 'consents'">
      <div class="overflow-x-auto rounded-xl border border-line bg-surface">
        <table class="w-full text-sm">
          <thead class="text-xs uppercase tracking-wide text-subtle">
            <tr><th class="p-3 text-left">Пользователь</th><th class="p-3 text-left">Клиент</th><th class="p-3 text-left">Разрешения</th><th class="p-3 text-left">Действие</th></tr>
          </thead>
          <tbody>
            <tr v-for="consent in consents" :key="consent.id" class="border-t border-line">
              <td class="p-3 text-content">{{ consent.user_email }}</td>
              <td class="p-3 text-xs text-subtle">{{ consent.client_id }}</td>
              <td class="p-3 text-xs text-subtle"><NBadge v-for="s in consent.scopes" :key="s" tone="neutral" class="mr-1">{{ s }}</NBadge></td>
              <td class="p-3"><NButton variant="danger" size="sm" @click="revokeConsent(consent.id)">Отозвать</NButton></td>
            </tr>
            <tr v-if="!consents.length"><td colspan="4" class="p-4 text-center text-subtle">Согласий нет</td></tr>
          </tbody>
        </table>
      </div>
    </template>

    <template v-else-if="tab === 'audit'">
      <p class="text-xs text-subtle">
        В журнал попадают только хэш client_id, scopes, коды ошибок и результат.
        Токены, authorization code, state и секреты не записываются.
      </p>
      <div class="overflow-x-auto rounded-xl border border-line bg-surface">
        <table class="w-full text-sm">
          <thead class="text-xs uppercase tracking-wide text-subtle">
            <tr><th class="p-3 text-left">Время</th><th class="p-3 text-left">Событие</th><th class="p-3 text-left">Детали</th><th class="p-3 text-left">IP</th></tr>
          </thead>
          <tbody>
            <tr v-for="row in audit" :key="row.id" class="border-t border-line">
              <td class="p-3 text-xs text-subtle">{{ row.created_at }}</td>
              <td class="p-3 font-mono text-xs text-content">{{ row.event }}</td>
              <td class="p-3 text-xs text-subtle">{{ JSON.stringify(row.details) }}</td>
              <td class="p-3 text-xs text-subtle">{{ row.ip }}</td>
            </tr>
            <tr v-if="!audit.length"><td colspan="4" class="p-4 text-center text-subtle">Записей нет</td></tr>
          </tbody>
        </table>
      </div>
    </template>

    <template v-else-if="tab === 'diagnostics' && diagnostics">
      <section class="rounded-xl border border-line bg-surface p-4">
        <div class="flex flex-wrap gap-2">
          <NBadge v-for="(ok, name) in diagnostics.checks" :key="name" :tone="ok ? 'mint' : 'rose'">
            {{ name }}: {{ ok ? 'OK' : 'нет' }}
          </NBadge>
        </div>
        <h4 class="mt-5 text-sm font-semibold text-content">Статистика</h4>
        <dl class="mt-2 grid gap-3 text-sm sm:grid-cols-2">
          <div v-for="(value, name) in diagnostics.stats" :key="name" class="rounded-lg bg-surface-2 p-3">
            <dt class="text-xs text-subtle">{{ name }}</dt>
            <dd class="mt-1 text-lg font-semibold text-content">{{ value }}</dd>
          </div>
        </dl>
      </section>
    </template>

    <template v-else-if="tab === 'instructions' && instructions">
      <section class="space-y-4 rounded-xl border border-line bg-surface p-4 text-sm">
        <div v-for="(mode, key) in instructions.modes" :key="key" class="rounded-lg bg-surface-2 p-3">
          <div class="flex items-center justify-between gap-3">
            <h4 class="font-semibold text-content">{{ mode.title }}</h4>
            <NButton variant="ghost" size="sm" @click="copy(mode.mcp_url)">Скопировать MCP URL</NButton>
          </div>
          <p class="mt-1 break-all font-mono text-xs text-brand-300">{{ mode.mcp_url }}</p>
          <p class="mt-1 text-subtle">{{ mode.instructions }}</p>
        </div>
        <div v-for="item in [
          { title: 'ChatGPT', text: instructions.chatgpt },
          { title: 'Codex', text: instructions.codex },
          { title: 'Существующий Bearer-токен', text: instructions.bearer },
        ]" :key="item.title">
          <div class="flex items-center justify-between gap-3">
            <h4 class="font-semibold text-content">{{ item.title }}</h4>
            <NButton variant="ghost" size="sm" @click="copy(item.text)">Скопировать</NButton>
          </div>
          <p class="mt-1 text-subtle">{{ item.text }}</p>
        </div>
        <div>
          <div class="flex items-center justify-between gap-3">
            <h4 class="font-semibold text-content">Конфиг MCP-клиента</h4>
            <NButton variant="ghost" size="sm" @click="copy(JSON.stringify(instructions.client_config, null, 2))">Скопировать JSON</NButton>
          </div>
          <pre class="mt-2 overflow-x-auto rounded-lg bg-surface-2 p-3 text-xs text-content">{{ JSON.stringify(instructions.client_config, null, 2) }}</pre>
        </div>
      </section>
    </template>

    <NModal :open="createOpen" title="Новый OAuth-клиент" @update:open="createOpen = $event">
      <div v-if="createdClientId" class="space-y-3">
        <p class="text-sm text-content">client_id показан один раз:</p>
        <code class="block break-all rounded-lg bg-surface-2 p-3 text-xs text-brand-300">{{ createdClientId }}</code>
        <NButton variant="primary" size="sm" @click="copy(createdClientId)">Скопировать</NButton>
      </div>
      <form v-else class="space-y-4" @submit.prevent="createClient">
        <NInput v-model="newName" label="Название" required />
        <NInput v-model="newRedirects" label="Redirect URI (через запятую или новую строку)" required />
        <div class="flex justify-end gap-2">
          <NButton variant="ghost" size="sm" type="button" @click="createOpen = false">Отмена</NButton>
          <NButton variant="primary" size="sm" type="submit">Создать</NButton>
        </div>
      </form>
    </NModal>
  </div>
</template>
