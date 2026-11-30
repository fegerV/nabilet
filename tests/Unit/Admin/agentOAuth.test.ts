/** Панель OAuth в разделе «ИИ-агент»: адреса приходят с сервера, секретов в UI нет. */
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import AdminOAuthPanel from '@/components/admin/agent/AdminOAuthPanel.vue'

const { getMock, sendMock } = vi.hoisted(() => ({ getMock: vi.fn(), sendMock: vi.fn() }))
vi.mock('@/lib/api', () => ({ get: getMock, send: sendMock }))

const settings = {
  enabled: true,
  endpoints: {
    issuer: 'https://example.test',
    resource: 'https://example.test/mcp',
    token_endpoint: 'https://example.test/oauth/token',
  },
  ttl: { access_token_seconds: 900, refresh_token_seconds: 1209600, authorization_code_seconds: 60 },
  scopes: { 'mcp:read': 'Чтение данных' },
  checks: { token: true, authorize: true },
  features: { cimd_enabled: true, dcr_enabled: true },
  session: { driver: 'database', domain: '', secure: true, same_site: 'lax' },
}

const instructions = {
  endpoints: settings.endpoints,
  client_config: { mcp: { nabilet: { url: settings.endpoints.resource } } },
  chatgpt: 'Add connector https://example.test/mcp',
  codex: 'Use https://example.test/mcp',
  bearer: 'Bearer token still works',
}

describe('AdminOAuthPanel', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    getMock.mockReset()
    sendMock.mockReset()
    getMock.mockImplementation(async (path: string) => {
      if (path === '/admin/oauth/settings') return { data: settings }
      if (path === '/admin/oauth/instructions') return { data: instructions }
      if (path === '/admin/oauth/clients') return { data: [] }
      if (path === '/admin/oauth/authorizations') return { data: [] }
      if (path === '/admin/oauth/consents') return { data: [] }
      if (path === '/admin/oauth/audit?per_page=50') return { data: [] }
      if (path === '/admin/oauth/diagnostics') return { data: { checks: {}, stats: {}, endpoints: {} } }
      throw new Error(`unexpected path ${path}`)
    })
  })

  it('loads settings and shows server-provided endpoints without a hardcoded domain', async () => {
    const wrapper = mount(AdminOAuthPanel)
    await flushPromises()

    expect(getMock).toHaveBeenCalledWith('/admin/oauth/settings')
    expect(wrapper.text()).toContain('https://example.test/mcp')
    expect(wrapper.text()).toContain('mcp:read')
    expect(wrapper.text()).not.toContain('daragent.ru')
  })

  it('switches tabs and loads the corresponding endpoint', async () => {
    const wrapper = mount(AdminOAuthPanel)
    await flushPromises()

    const instructionTab = wrapper.findAll('button').find((b) => b.text() === 'Инструкции')
    expect(instructionTab).toBeDefined()
    await instructionTab!.trigger('click')
    await flushPromises()

    expect(getMock).toHaveBeenCalledWith('/admin/oauth/instructions')
    expect(wrapper.text()).toContain('Add connector https://example.test/mcp')
  })
})
