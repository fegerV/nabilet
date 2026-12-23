/**
 * Сбор ошибок фронтенда для QA Center.
 *
 * Ловим три класса:
 *   - `error`               — `window.onerror` (исключения и ошибки загрузки скриптов);
 *   - `unhandledrejection`  — отклонённые промисы без обработчика;
 *   - `http`                — неуспешные ответы API и сетевые отказы (вызывает `api.ts`).
 *
 * ПРАВИЛА БЕЗОПАСНОСТИ
 *   Клиент обезличивает текст ДО отправки (дублирующая защита: серверный
 *   `FrontendErrorSanitizer` всё равно чистит запись). Не уходят: токены,
 *   `Authorization`, значения query-string, e-mail, телефоны, номера карт,
 *   приватные ключи и JWT. URL страницы отправляется только путём — без query
 *   и фрагмента. Запрос идёт без заголовка Authorization и не через `request()`,
 *   поэтому ошибка отправки не порождает новую ошибку (защита от рекурсии).
 *
 * Ограничения: пачка до 20 записей, одинаковые сообщения в течение 5 секунд
 * схлопываются, отправка — `sendBeacon` (переживает уход со страницы) или
 * `fetch(keepalive)`.
 */
import { BASE_URL } from './apiBase'

export type FrontendErrorType = 'error' | 'unhandledrejection' | 'http'

export interface FrontendErrorEntry {
  type: FrontendErrorType
  message: string
  page: string
  source: string
  line: number | null
  column: number | null
  stack: string
  method: string
  status: number | null
  code: string
  request_id: string
  at: string
}

export interface FrontendErrorReporterOptions {
  /** Куда отправлять; по умолчанию `${BASE_URL}/qa/frontend-errors`. */
  endpoint?: string
  /** Максимум записей в одной пачке (сервер принимает до 20). */
  batchSize?: number
  /** Окно схлопывания одинаковых сообщений, мс. */
  dedupeWindowMs?: number
  /** Задержка перед отправкой пачки, мс (0 — сразу). */
  flushDelayMs?: number
  /** Транспорт для тестов; по умолчанию sendBeacon/fetch. */
  send?: (endpoint: string, body: string) => boolean
  /** Источник времени для тестов. */
  now?: () => number
  /** Источник location для тестов. */
  pagePath?: () => string
}

export const MAX_MESSAGE = 500
export const MAX_STACK = 2000
export const MAX_BATCH = 20

/** Обрезать и обезличить текст (зеркало серверных правил). */
export function sanitizeFrontendText(raw: unknown, limit = MAX_MESSAGE): string {
  let value = String(raw ?? '')
  value = value.replace(/\r\n?/g, '\n')
  // eslint-disable-next-line no-control-regex
  value = value.replace(/[\u0000-\u0008\u000B\u000C\u000E-\u001F\u007F]/g, '')
  value = value.replace(/-----BEGIN [A-Z ]*PRIVATE KEY-----[\s\S]*?(?:-----END [A-Z ]*PRIVATE KEY-----|$)/g, '[private-key]')
  value = value.replace(/\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\b/g, '[jwt]')
  value = value.replace(/\bBearer\s+[A-Za-z0-9._~+/=-]{8,}/gi, 'Bearer [redacted]')
  value = value.replace(
    /\b(access_token|refresh_token|id_token|token|password|passwd|secret|api[_-]?key|apikey|authorization|session|cookie|x-cart-token|x-install-key|x-xsrf-token)\b(\s*[:=]\s*)("[^"]*"|'[^']*'|[^\s&,;"']+)/gi,
    '$1$2[redacted]',
  )
  value = value.replace(/(https?:\/\/[^\s?#]+)[?#][^\s]*/gi, '$1?[query-redacted]')
  value = value.replace(/\b[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}\b/g, '[email]')
  value = value.replace(/(?:\+7|\b8)[\s\-()]*\d{3}[\s\-()]*\d{3}[\s\-]*\d{2}[\s\-]*\d{2}\b/g, '[phone]')
  value = value.replace(/\b\d{13,19}\b/g, '[number]')
  value = value.replace(/\n{3,}/g, '\n\n').trim()
  return value.length > limit ? `${value.slice(0, limit)}…` : value
}

/** Только путь URL: без схемы, хоста, query и фрагмента. */
export function pathOnly(raw: unknown, limit = 200): string {
  let value = String(raw ?? '').trim()
  if (!value) return ''
  value = value.replace(/^[a-z][a-z0-9+.-]*:\/\/[^/]*/i, '')
  value = value.replace(/[?#].*$/, '')
  if (!value.startsWith('/')) value = `/${value.replace(/^\/+/, '')}`
  value = sanitizeFrontendText(value, limit)
  return value
}

function boundedInt(raw: unknown): number | null {
  if (raw === null || raw === undefined || raw === '') return null
  const n = Number(raw)
  if (!Number.isFinite(n)) return null
  return Math.max(0, Math.min(1_000_000, Math.trunc(n)))
}

function requestIdOnly(raw: unknown): string {
  const value = String(raw ?? '').trim()
  return /^[A-Za-z0-9._-]{8,64}$/.test(value) && !value.includes('@') ? value : ''
}

/** Нормализовать и обезличить одну запись; null — запись непригодна. */
export function sanitizeFrontendEntry(input: Record<string, unknown>, nowMs = Date.now()): FrontendErrorEntry | null {
  const type = String(input.type ?? '').toLowerCase()
  if (type !== 'error' && type !== 'unhandledrejection' && type !== 'http') return null
  const message = sanitizeFrontendText(input.message, MAX_MESSAGE)
  if (type !== 'http' && !message) return null
  return {
    type,
    message,
    page: pathOnly(input.page),
    source: pathOnly(input.source),
    line: boundedInt(input.line),
    column: boundedInt(input.column),
    stack: sanitizeFrontendText(input.stack, MAX_STACK),
    method: String(input.method ?? '').toUpperCase().replace(/[^A-Z]/g, '').slice(0, 8),
    status: boundedInt(input.status),
    code: sanitizeFrontendText(input.code, 64),
    request_id: requestIdOnly(input.request_id),
    at: new Date(nowMs).toISOString(),
  }
}

export interface FrontendErrorReporter {
  report(input: Record<string, unknown>): void
  flush(): void
  pending(): number
  stop(): void
}

function defaultSend(endpoint: string, body: string): boolean {
  try {
    if (typeof navigator !== 'undefined' && typeof navigator.sendBeacon === 'function') {
      const blob = new Blob([body], { type: 'application/json' })
      if (navigator.sendBeacon(endpoint, blob)) return true
    }
  } catch {
    /* падаем в fetch */
  }
  try {
    if (typeof fetch === 'function') {
      void fetch(endpoint, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body,
        keepalive: true,
        credentials: 'omit',
      }).catch(() => undefined)
      return true
    }
  } catch {
    /* ignore */
  }
  return false
}

export function createFrontendErrorReporter(options: FrontendErrorReporterOptions = {}): FrontendErrorReporter {
  const endpoint = options.endpoint ?? `${BASE_URL}/qa/frontend-errors`
  const batchSize = Math.max(1, Math.min(MAX_BATCH, options.batchSize ?? MAX_BATCH))
  const dedupeWindowMs = options.dedupeWindowMs ?? 5_000
  const flushDelayMs = options.flushDelayMs ?? 300
  const send = options.send ?? defaultSend
  const now = options.now ?? (() => Date.now())
  const pagePath = options.pagePath ?? (() => (typeof window !== 'undefined' ? window.location.pathname : ''))

  let queue: FrontendErrorEntry[] = []
  let timer: ReturnType<typeof setTimeout> | null = null
  const recent = new Map<string, number>()
  let stopped = false

  function signature(entry: FrontendErrorEntry): string {
    return `${entry.type}|${entry.method}|${entry.status ?? ''}|${entry.message.slice(0, 160)}|${entry.page}`
  }

  function flush(): void {
    if (timer !== null) {
      clearTimeout(timer)
      timer = null
    }
    if (queue.length === 0) return
    const batch = queue.slice(0, batchSize)
    queue = queue.slice(batch.length)
    send(endpoint, JSON.stringify({ errors: batch }))
    if (queue.length > 0) schedule()
  }

  function schedule(): void {
    if (timer !== null) return
    timer = setTimeout(() => {
      timer = null
      flush()
    }, flushDelayMs)
  }

  function report(input: Record<string, unknown>): void {
    if (stopped) return
    const entry = sanitizeFrontendEntry({ ...input, page: input.page ?? pagePath() }, now())
    if (!entry) return
    const key = signature(entry)
    const ts = now()
    const seen = recent.get(key)
    if (seen !== undefined && ts - seen < dedupeWindowMs) return
    recent.set(key, ts)
    if (recent.size > 200) {
      for (const [k, t] of recent) {
        if (ts - t >= dedupeWindowMs) recent.delete(k)
      }
    }
    queue.push(entry)
    if (queue.length >= batchSize) flush()
    else schedule()
  }

  return {
    report,
    flush,
    pending: () => queue.length,
    stop: () => {
      stopped = true
      if (timer !== null) {
        clearTimeout(timer)
        timer = null
      }
      queue = []
    },
  }
}

let shared: FrontendErrorReporter | null = null

function reporter(): FrontendErrorReporter {
  if (shared === null) shared = createFrontendErrorReporter()
  return shared
}

/** Сообщить о неуспешном HTTP-запросе или сетевом отказе (вызывает `api.ts`). */
export function reportHttpFailure(input: {
  method: string
  path: string
  status: number
  code?: string | null
  requestId?: string | null
  message?: string
}): void {
  const path = pathOnly(input.path)
  if (path.startsWith('/qa/frontend-errors')) return
  const status = input.status
  const message = sanitizeFrontendText(
    input.message ?? (status > 0 ? `HTTP ${status} ${input.method.toUpperCase()} ${path}` : `Сеть недоступна: ${input.method.toUpperCase()} ${path}`),
  )
  reporter().report({
    type: 'http',
    message,
    method: input.method,
    status,
    code: input.code ?? '',
    request_id: input.requestId ?? '',
    page: typeof window !== 'undefined' ? window.location.pathname : '',
    source: path,
  })
}

/**
 * Установить глобальные обработчики. Возвращает функцию отключения.
 * Вызывается один раз из `main.ts` до монтирования приложения.
 */
export function installFrontendErrorCapture(options: FrontendErrorReporterOptions = {}): () => void {
  if (typeof window === 'undefined') return () => undefined
  const rep = createFrontendErrorReporter(options)
  shared = rep

  const onError = (event: ErrorEvent): void => {
    const err = event.error as { stack?: string } | null
    rep.report({
      type: 'error',
      message: event.message || (event.target instanceof HTMLScriptElement ? `Ошибка загрузки скрипта: ${pathOnly(event.target.src)}` : 'Неизвестная ошибка'),
      source: event.filename || (event.target instanceof HTMLScriptElement ? event.target.src : ''),
      line: event.lineno,
      column: event.colno,
      stack: err?.stack ?? '',
    })
  }

  const onRejection = (event: PromiseRejectionEvent): void => {
    const reason = event.reason as { message?: string; stack?: string } | string | undefined
    const message = typeof reason === 'string' ? reason : (reason?.message ?? 'Необработанный отказ промиса')
    rep.report({
      type: 'unhandledrejection',
      message,
      stack: typeof reason === 'object' && reason !== null ? (reason.stack ?? '') : '',
    })
  }

  window.addEventListener('error', onError, true)
  window.addEventListener('unhandledrejection', onRejection)

  return () => {
    window.removeEventListener('error', onError, true)
    window.removeEventListener('unhandledrejection', onRejection)
    rep.flush()
    rep.stop()
  }
}
