/**
 * Ручное обновление: сервер проверяет единственный ZIP, а клиент передаёт
 * только имя сохранённого пакета — версию, SHA-256 и совместимость берёт из
 * подписанного манифеста. Ручной ввод этих данных из интерфейса удалён.
 */
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import AdminUpdatesPage from '@/pages/admin/AdminUpdatesPage.vue'

const { getMock, sendMock, uploadMock } = vi.hoisted(() => ({
  getMock: vi.fn(),
  sendMock: vi.fn(),
  uploadMock: vi.fn(),
}))

vi.mock('@/lib/api', () => ({ get: getMock, send: sendMock, upload: uploadMock }))

const checksum = 'a'.repeat(64)

describe('AdminUpdatesPage', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    getMock.mockReset()
    sendMock.mockReset()
    uploadMock.mockReset()
    getMock.mockImplementation(async (path: string) => {
      if (path === '/admin/system/update/check') {
        return { data: { current_version: '1.16.3', available: null, feed_configured: false } }
      }
      if (path === '/admin/system/update/status') return { data: null }
      if (path === '/admin/system/update/history') return { data: [] }
      return { data: null }
    })
    sendMock.mockResolvedValue({ data: { data: { update_id: 1, status: 'preparing', message: 'ok' } } })
  })

  it('starts an upload update with the stored package name only', async () => {
    const wrapper = mount(AdminUpdatesPage)
    await flushPromises()

    const state = (wrapper.vm as unknown as { $: { setupState: Record<string, unknown> } }).$.setupState
    state.uploaded = {
      file: `${checksum}.zip`,
      checksum,
      size: 100,
      version: '1.17.0',
      files_verified: true,
      signed: true,
    }
    state.pendingSource = 'upload'

    await (state.confirmUpdate as () => Promise<void>)()
    await flushPromises()

    const call = sendMock.mock.calls.find(([path]) => path === '/admin/system/update/start')
    expect(call).toBeTruthy()
    expect(call?.[2]).toEqual({ source: 'upload', file: `${checksum}.zip` })
    // Ручные версия и checksum больше не передаются: их держит сервер.
    expect(call?.[2]).not.toHaveProperty('checksum')
    expect(call?.[2]).not.toHaveProperty('version')
    wrapper.unmount()
  })

  it('advances one server step while the updater is in a web-runner state', async () => {
    getMock.mockImplementation(async (path: string) => {
      if (path === '/admin/system/update/check') {
        return { data: { current_version: '1.17.0', available: null, feed_configured: false } }
      }
      if (path === '/admin/system/update/status') {
        return { data: { update_id: 5, status: 'migrating', can_rollback: false, steps: [] } }
      }
      if (path === '/admin/system/update/history') return { data: [] }
      return { data: null }
    })
    sendMock.mockResolvedValue({ data: { data: { update_id: 5, status: 'verifying', can_rollback: false, steps: [] } } })

    const wrapper = mount(AdminUpdatesPage)
    await flushPromises()

    const state = (wrapper.vm as unknown as { $: { setupState: Record<string, unknown> } }).$.setupState
    await (state.pollOnce as () => Promise<void>)()
    await flushPromises()

    expect(sendMock).toHaveBeenCalledWith('/admin/system/update/advance', 'POST', {}, 90_000)
    wrapper.unmount()
  })

  it('does not show current when the feed reports an error', async () => {
    getMock.mockImplementation(async (path: string) => ({ data: path.endsWith('/check')
      ? { current_version: '1.17.6', available: null, feed_configured: true, check_status: 'error', reason: 'Invalid signature' }
      : null }))
    const wrapper = mount(AdminUpdatesPage)
    await flushPromises()
    expect(wrapper.text()).not.toContain('Актуальная версия')
    expect(wrapper.text()).toContain('Invalid signature')
    wrapper.unmount()
  })

  it('shows the installed version, duration and backup after a successful update', async () => {
    getMock.mockImplementation(async (path: string) => {
      if (path === '/admin/system/update/check') {
        return { data: { current_version: '1.18.0', available: null, feed_configured: false } }
      }
      if (path === '/admin/system/update/status') {
        return {
          data: {
            update_id: 7,
            status: 'done',
            status_label: 'Обновление завершено',
            target_version: '1.18.0',
            current_version: '1.17.6',
            source: 'upload',
            duration_seconds: 95,
            backup_status: 'success_local',
            can_rollback: true,
            finished_at: '2026-12-11T12:00:00Z',
            steps: [],
          },
        }
      }
      if (path === '/admin/system/update/history') return { data: [] }
      return { data: null }
    })

    const wrapper = mount(AdminUpdatesPage)
    await flushPromises()

    const text = wrapper.text()
    expect(text).toContain('Система успешно обновлена до версии 1.18.0')
    // Длительность и копия — по серверным меткам, а не по часам браузера.
    expect(text).toContain('1 мин 35 с')
    expect(text).toContain('Локальная проверенная копия')
    expect(text).toContain('Перейти в панель управления')
    wrapper.unmount()
  })

  it('clears a previously available release after a failed refresh', async () => {
    const wrapper = mount(AdminUpdatesPage)
    await flushPromises()
    const state = (wrapper.vm as unknown as { $: { setupState: Record<string, unknown> } }).$.setupState
    state.check = { current_version: '1.17.6', available: { version: '1.18.0' }, feed_configured: true }
    getMock.mockRejectedValue(new Error('Offline'))
    await (state.loadCheck as () => Promise<void>)()
    await flushPromises()
    expect(state.check).toBeNull()
    expect(state.canStartFeed).toBe(false)
    wrapper.unmount()
  })
})
