import { afterEach, describe, expect, it, vi } from 'vitest'

/**
 * База установки: один источник `<base href>` для router, API и ошибок фронтенда.
 * Проверяем и корень, и подкаталог — именно расхождение этих трёх баз ломает
 * установку в /sub/ («битая витрина» при живом /sub/api/v1/health).
 */
describe('appBase / apiBase', () => {
  afterEach(() => {
    document.querySelector('base')?.remove()
    vi.resetModules()
  })

  async function loadWithBase(href: string | null) {
    document.querySelector('base')?.remove()
    if (href !== null) {
      const base = document.createElement('base')
      base.setAttribute('href', href)
      document.head.appendChild(base)
    }
    vi.resetModules()
    const appBase = await import('@/lib/appBase')
    const apiBase = await import('@/lib/apiBase')
    return { appBase, apiBase }
  }

  it('без <base> возвращает корень', async () => {
    const { appBase, apiBase } = await loadWithBase(null)
    expect(appBase.APP_BASE).toBe('/')
    expect(apiBase.BASE_URL).toBe('/api/v1')
  })

  it('при установке в корень даёт / и /api/v1', async () => {
    const { appBase, apiBase } = await loadWithBase('/')
    expect(appBase.APP_BASE).toBe('/')
    expect(apiBase.BASE_URL).toBe('/api/v1')
  })

  it('при установке в подкаталог даёт /sub/ и /sub/api/v1', async () => {
    const { appBase, apiBase } = await loadWithBase('/sub/')
    expect(appBase.detectBasePath()).toBe('/sub/')
    expect(appBase.APP_BASE).toBe('/sub/')
    expect(apiBase.BASE_URL).toBe('/sub/api/v1')
  })

  it('нормализует <base href> без завершающего слеша', async () => {
    const { appBase } = await loadWithBase('/partner/nabilet')
    expect(appBase.APP_BASE).toBe('/partner/nabilet/')
  })
})
