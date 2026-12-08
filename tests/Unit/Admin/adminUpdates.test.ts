/** Ручное обновление: при старте обязательно передавать checksum загруженного ZIP. */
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

  it('sends checksum together with the uploaded archive when starting an update', async () => {
    const wrapper = mount(AdminUpdatesPage)
    await flushPromises()

    const state = (wrapper.vm as unknown as { $: { setupState: Record<string, unknown> } }).$.setupState
    state.uploaded = { file: `${checksum}.zip`, checksum, size: 100 }
    state.uploadVersion = '1.17.0'
    state.pendingSource = 'upload'

    await (state.confirmUpdate as () => Promise<void>)()
    await flushPromises()

    expect(sendMock).toHaveBeenCalledWith(
      '/admin/system/update/start',
      'POST',
      expect.objectContaining({
        version: '1.17.0',
        source: 'upload',
        file: `${checksum}.zip`,
        checksum,
      }),
      180_000,
    )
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
