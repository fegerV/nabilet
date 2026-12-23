import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import {
  createFrontendErrorReporter,
  installFrontendErrorCapture,
  pathOnly,
  reportHttpFailure,
  sanitizeFrontendEntry,
  sanitizeFrontendText,
} from '@/lib/frontendErrors'

/**
 * Сбор ошибок фронтенда: обезличивание, дедупликация, пачки и глобальные
 * обработчики. Правила зеркалят серверный `FrontendErrorSanitizer` — если
 * меняется одно, тест должен упасть и заставить поправить второе.
 */
describe('frontendErrors: обезличивание', () => {
  it('вырезает секреты, e-mail, телефон, номер карты и query-string', () => {
    const raw = [
      'POST https://example.test/api/v1/orders?token=abc123&x=1 failed',
      'Authorization: Bearer abcdefghijklmnop',
      'password=hunter2 user@example.com +7 (999) 123-45-67',
      'card 4111111111111111',
    ].join('\n')
    const clean = sanitizeFrontendText(raw)

    expect(clean).not.toContain('abc123')
    expect(clean).not.toContain('abcdefghijklmnop')
    expect(clean).not.toContain('hunter2')
    expect(clean).not.toContain('user@example.com')
    expect(clean).not.toContain('999')
    expect(clean).not.toContain('4111111111111111')
    expect(clean).toContain('[redacted]')
    expect(clean).toContain('[email]')
    expect(clean).toContain('[phone]')
    expect(clean).toContain('[number]')
    expect(clean).toContain('[query-redacted]')
  })

  it('заменяет JWT и приватный ключ целиком', () => {
    // Синтетические фикстуры собираются из частей: в исходнике нет секретов.
    const jwt = ['eyJhbGciOiJIUzI1NiJ9', '.eyJzdWIiOiIxMjM0NTY3ODkwIn0', '.abcdefghijklmnop'].join('')
    expect(sanitizeFrontendText(`token ${jwt}`)).toContain('[jwt]')
    expect(sanitizeFrontendText(`token ${jwt}`)).not.toContain(jwt)

    const begin = ['-----BEGIN ', 'PRIVATE KEY-----'].join('')
    const key = `${begin}\nMIIEvQIBADANBg\n-----END PRIVATE KEY-----`
    const clean = sanitizeFrontendText(`boom ${key}`)
    expect(clean).toContain('[private-key]')
    expect(clean).not.toContain('MIIEvQIBADANBg')
  })

  it('обрезает длину и убирает управляющие символы', () => {
    const clean = sanitizeFrontendText(`a\u0000b\u0007c${'x'.repeat(700)}`, 100)
    expect(clean).not.toContain('\u0000')
    expect(clean).not.toContain('\u0007')
    expect(clean.length).toBeLessThanOrEqual(101)
    expect(clean.endsWith('…')).toBe(true)
  })

  it('pathOnly оставляет только путь без хоста, query и фрагмента', () => {
    expect(pathOnly('https://example.test/admin/orders?token=secret#frag')).toBe('/admin/orders')
    expect(pathOnly('admin/orders')).toBe('/admin/orders')
    expect(pathOnly('/checkout?x=1')).toBe('/checkout')
    expect(pathOnly('')).toBe('')
  })
})

describe('frontendErrors: нормализация записи', () => {
  it('отклоняет неизвестный тип и пустое сообщение ошибки', () => {
    expect(sanitizeFrontendEntry({ type: 'debug', message: 'x' })).toBeNull()
    expect(sanitizeFrontendEntry({ type: 'error', message: '   ' })).toBeNull()
    expect(sanitizeFrontendEntry({ type: 'http', message: '', status: 500 })).not.toBeNull()
  })

  it('нормализует http-запись и ограничивает числа', () => {
    const entry = sanitizeFrontendEntry(
      {
        type: 'http',
        message: 'HTTP 500 GET /admin/orders',
        method: 'gEt',
        status: 500,
        line: 10_000_000,
        column: -5,
        request_id: 'req-12345678',
        page: 'https://example.test/admin/orders?token=secret',
      },
      1_700_000_000_000,
    )
    expect(entry).not.toBeNull()
    expect(entry?.type).toBe('http')
    expect(entry?.method).toBe('GET')
    expect(entry?.status).toBe(500)
    expect(entry?.line).toBe(1_000_000)
    expect(entry?.column).toBe(0)
    expect(entry?.request_id).toBe('req-12345678')
    expect(entry?.page).toBe('/admin/orders')
    expect(entry?.at).toBe(new Date(1_700_000_000_000).toISOString())
  })

  it('не принимает request_id с e-mail и мусором', () => {
    expect(sanitizeFrontendEntry({ type: 'http', message: 'x', request_id: 'user@example.com' })?.request_id).toBe('')
    expect(sanitizeFrontendEntry({ type: 'http', message: 'x', request_id: 'short' })?.request_id).toBe('')
    expect(sanitizeFrontendEntry({ type: 'http', message: 'x', request_id: 'a b c d e f g h' })?.request_id).toBe('')
  })
})

describe('frontendErrors: репортёр', () => {
  beforeEach(() => {
    vi.useFakeTimers()
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  it('схлопывает одинаковые сообщения в окне дедупликации', () => {
    const sent: string[] = []
    const reporter = createFrontendErrorReporter({
      send: (_endpoint, body) => {
        sent.push(body)
        return true
      },
      flushDelayMs: 0,
      dedupeWindowMs: 5_000,
      now: () => 1_000,
      pagePath: () => '/checkout',
    })

    reporter.report({ type: 'error', message: 'boom' })
    reporter.report({ type: 'error', message: 'boom' })
    reporter.report({ type: 'error', message: 'boom' })
    reporter.flush()

    expect(sent).toHaveLength(1)
    const parsed = JSON.parse(sent[0]) as { errors: Array<{ message: string; page: string }> }
    expect(parsed.errors).toHaveLength(1)
    expect(parsed.errors[0].message).toBe('boom')
    expect(parsed.errors[0].page).toBe('/checkout')
  })

  it('отправляет пачками не больше MAX_BATCH и добирает остаток', () => {
    const batches: Array<{ errors: unknown[] }> = []
    const reporter = createFrontendErrorReporter({
      batchSize: 3,
      send: (_endpoint, body) => {
        batches.push(JSON.parse(body) as { errors: unknown[] })
        return true
      },
      flushDelayMs: 1_000,
      dedupeWindowMs: 0,
      now: () => 1_000,
      pagePath: () => '/admin',
    })

    for (let i = 0; i < 7; i += 1) {
      reporter.report({ type: 'http', message: `HTTP 500 GET /admin/${i}`, method: 'GET', status: 500 })
    }
    expect(reporter.pending()).toBe(1)
    expect(batches.map((b) => b.errors.length)).toEqual([3, 3])

    vi.advanceTimersByTime(1_000)
    expect(batches.map((b) => b.errors.length)).toEqual([3, 3, 1])
    expect(reporter.pending()).toBe(0)
  })

  it('stop() отключает приём и очищает очередь', () => {
    const send = vi.fn(() => true)
    const reporter = createFrontendErrorReporter({ send, flushDelayMs: 0, now: () => 1_000 })
    reporter.report({ type: 'error', message: 'boom' })
    reporter.stop()
    reporter.report({ type: 'error', message: 'after stop' })
    reporter.flush()

    expect(send).not.toHaveBeenCalled()
    expect(reporter.pending()).toBe(0)
  })
})

describe('frontendErrors: глобальные обработчики и HTTP', () => {
  afterEach(() => {
    vi.restoreAllMocks()
    vi.useRealTimers()
  })

  it('ловит window error и unhandledrejection, снимает обработчики при остановке', () => {
    vi.useFakeTimers()
    const bodies: Array<{ errors: Array<{ type: string; message: string; source: string; page: string }> }> = []
    const stop = installFrontendErrorCapture({
      send: (_endpoint, body) => {
        bodies.push(JSON.parse(body) as { errors: Array<{ type: string; message: string; source: string; page: string }> })
        return true
      },
      flushDelayMs: 0,
      now: () => 1_000,
      pagePath: () => '/checkout',
    })

    const err = new Error('boom')
    window.dispatchEvent(
      new ErrorEvent('error', { message: 'boom', filename: 'https://example.test/assets/app.js?v=1', lineno: 12, colno: 3, error: err }),
    )
    const rejection = new Event('unhandledrejection') as Event & { reason?: unknown }
    rejection.reason = new Error('promise failed')
    window.dispatchEvent(rejection)
    vi.advanceTimersByTime(1)

    const types = bodies.flatMap((b) => b.errors.map((e) => e.type))
    expect(types).toContain('error')
    expect(types).toContain('unhandledrejection')
    const errorEntry = bodies.flatMap((b) => b.errors).find((e) => e.type === 'error')
    expect(errorEntry?.message).toBe('boom')
    expect(errorEntry?.source).toBe('/assets/app.js')
    expect(errorEntry?.page).toBe('/checkout')

    stop()
    const before = bodies.length
    window.dispatchEvent(new ErrorEvent('error', { message: 'after stop' }))
    vi.advanceTimersByTime(1)
    expect(bodies.length).toBe(before)
  })

  it('reportHttpFailure отправляет путь без query и не шлёт ошибки собственного эндпоинта', () => {
    vi.useFakeTimers()
    const fetchMock = vi.fn(() => Promise.resolve(new Response('{}', { status: 202 })))
    vi.stubGlobal('fetch', fetchMock)
    const stop = installFrontendErrorCapture({
      flushDelayMs: 0,
      now: () => 1_000,
      pagePath: () => '/admin/orders',
    })

    reportHttpFailure({ method: 'get', path: '/orders?token=secret', status: 500, code: 'server_error', requestId: 'req-12345678' })
    vi.advanceTimersByTime(1)

    expect(fetchMock).toHaveBeenCalledTimes(1)
    const [endpoint, init] = fetchMock.mock.calls[0] as unknown as [string, RequestInit]
    expect(endpoint).toBe('/api/v1/qa/frontend-errors')
    expect(init.credentials).toBe('omit')
    const payload = JSON.parse(String(init.body)) as { errors: Array<{ message: string; source: string; request_id: string }> }
    expect(payload.errors[0].source).toBe('/orders')
    expect(payload.errors[0].message).not.toContain('secret')
    expect(payload.errors[0].request_id).toBe('req-12345678')

    reportHttpFailure({ method: 'post', path: '/qa/frontend-errors', status: 500 })
    vi.advanceTimersByTime(1)
    expect(fetchMock).toHaveBeenCalledTimes(1)

    stop()
  })
})
