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
    state.confirmPhrase = 'UPDATE'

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
  })
})
