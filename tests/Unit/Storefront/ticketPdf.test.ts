import { beforeEach, describe, expect, it, vi } from 'vitest'
import { request, setCustomerToken, setToken, setCartToken } from '@/lib/api'
import { downloadTicketPdf, fetchMyTickets } from '@/lib/tickets'

/**
 * Скачивание PDF ходит с теми же правами, что и список билетов.
 *
 * ДЕФЕКТ. `downloadTicketPdf` собирала заголовки вручную: брала только
 * `getCustomerToken()` и теряла токен сотрудника, который `request()` считает
 * приоритетным. В браузере с открытой админкой (`GET /my-tickets` — с токеном
 * сотрудника, PDF — без него) две части одного экрана ходили с разными правами,
 * и PDF отвечал 401/403 при видимом списке. Тест фиксирует свойство: заголовки
 * скачивания совпадают с заголовками списка при любом наборе сессий.
 */
const PDF_BLOB = new Blob(['%PDF-1.7'], { type: 'application/pdf' })

function pdfFetchMock(status = 200) {
  return vi.fn(async () => ({
    ok: status === 200,
    status,
    headers: new Headers({ 'Content-Type': status === 200 ? 'application/pdf' : 'application/json' }),
    blob: async () => PDF_BLOB,
    json: async () => ({ data: [] }),
  }))
}

async function capturedHeaders(fetchMock: ReturnType<typeof pdfFetchMock>) {
  const [, init] = fetchMock.mock.calls[0] as unknown as [string, RequestInit]
  return (init.headers ?? {}) as Record<string, string>
}

beforeEach(() => {
  localStorage.clear()
  vi.unstubAllGlobals()
  // jsdom не реализует object URL: без заглушки успешный путь падал бы на
  // инфраструктуре браузера, а не на проверяемом поведении.
  vi.stubGlobal('URL', Object.assign(URL, { createObjectURL: () => 'blob:test', revokeObjectURL: () => {} }))
  vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})
})

describe('downloadTicketPdf', () => {
  it('sends exactly the Authorization header the ticket list sends', async () => {
    setToken('staff-token')
    setCustomerToken('customer-token')
    setCartToken('cart-token')

    const listFetch = pdfFetchMock()
    vi.stubGlobal('fetch', listFetch)
    await fetchMyTickets()
    const listHeaders = await capturedHeaders(listFetch)

    const pdfFetch = pdfFetchMock()
    vi.stubGlobal('fetch', pdfFetch)
    await downloadTicketPdf('ticket-1')
    const pdfHeaders = await capturedHeaders(pdfFetch)

    expect(pdfHeaders.Authorization).toBe(listHeaders.Authorization)
    expect(pdfHeaders['X-Cart-Token']).toBe(listHeaders['X-Cart-Token'])
    // Сотрудник остаётся собой: именно этот токен `activeToken()` ставит первым.
    expect(pdfHeaders.Authorization).toBe('Bearer staff-token')
    expect(pdfHeaders.Accept).toBe('application/pdf')
  })

  it('falls back to the customer token and keeps the guest cart token', async () => {
    setCustomerToken('customer-token')
    setCartToken('cart-token')

    const fetchMock = pdfFetchMock()
    vi.stubGlobal('fetch', fetchMock)
    await downloadTicketPdf('ticket-1')

    const headers = await capturedHeaders(fetchMock)
    expect(headers.Authorization).toBe('Bearer customer-token')
    expect(headers['X-Cart-Token']).toBe('cart-token')
  })

  it('does not invent a cart token for a guest and reports a non-PDF answer', async () => {
    const fetchMock = pdfFetchMock(500)
    vi.stubGlobal('fetch', fetchMock)

    await expect(downloadTicketPdf('ticket-1')).rejects.toThrow('Не удалось подготовить PDF')

    const headers = await capturedHeaders(fetchMock)
    expect(headers.Authorization).toBeUndefined()
    expect(headers['X-Cart-Token']).toBeUndefined()
  })
})

describe('explicit audience', () => {
  // Вынос выбора токена в `buyerHeaders()` не должен был потерять `options.as`.
  // Потеря незаметна в браузере без админки и опасна в браузере с ней:
  // `logoutCustomer()` погасил бы сессию СОТРУДНИКА, а `GET /me` вернул бы его
  // профиль вместо профиля покупателя.
  it('keeps as: customer even when a staff token is present', async () => {
    setToken('staff-token')
    setCustomerToken('customer-token')

    const fetchMock = vi.fn(async () => ({
      ok: true,
      status: 200,
      headers: new Headers(),
      json: async () => ({ data: { id: 'buyer' } }),
    }))
    vi.stubGlobal('fetch', fetchMock)

    await request('/me', { as: 'customer' })

    const headers = await capturedHeaders(fetchMock as never)
    expect(headers.Authorization).toBe('Bearer customer-token')
  })
})
