/**
 * Эффективный статус продаж мероприятия — единственный источник для карточки.
 *
 * Бэкенд (`EventResource`) уже свёл вместе статус события, статус сеанса, окно
 * продаж, остаток билетов и цену и отдаёт готовый `sales_status`. Карточка не
 * пытается угадать статус по `event.status` или `sessions[0].status`: именно
 * такое угадывание раньше давало одновременно «В продаже» и «Скоро в продаже».
 *
 * Фолбэк ниже нужен только для старой выдачи API без `sales_status` (например,
 * закешированный ответ до обновления). Он намеренно не спорит с сервером:
 * если поле пришло — используется только оно.
 */
import type { EventCard, SalesStatus } from '@/lib/types'

export type EffectiveSalesStatus = SalesStatus

type CardSession = NonNullable<EventCard['sessions']>[number]

export interface SalesPresentation {
  status: EffectiveSalesStatus
  /** Подпись статуса. Ровно одна на карточку — отдельной плашки события нет. */
  label: string
  /** Подпись кнопки действия. */
  ctaLabel: string
  /** Можно ли начинать покупку с этой карточки. */
  canPurchase: boolean
  toneClass: string
  buttonClass: string
}

const PRESENTATION: Record<EffectiveSalesStatus, Omit<SalesPresentation, 'label'>> = {
  on_sale: {
    status: 'on_sale',
    ctaLabel: 'Купить билет',
    canPurchase: true,
    toneClass: 'text-mint-700 dark:text-mint-300',
    buttonClass: 'bg-brand-500 text-brand-on hover:bg-brand-600',
  },
  coming_soon: {
    status: 'coming_soon',
    ctaLabel: 'Подробнее',
    canPurchase: false,
    toneClass: 'text-sun-700 dark:text-sun-300',
    buttonClass: 'bg-surface-2 text-content hover:bg-surface-3',
  },
  sold_out: {
    status: 'sold_out',
    ctaLabel: 'Подробнее',
    canPurchase: false,
    toneClass: 'text-muted',
    buttonClass: 'bg-surface-2 text-content hover:bg-surface-3',
  },
  sales_closed: {
    status: 'sales_closed',
    ctaLabel: 'Подробнее',
    canPurchase: false,
    toneClass: 'text-muted',
    buttonClass: 'bg-surface-2 text-content hover:bg-surface-3',
  },
  cancelled: {
    status: 'cancelled',
    ctaLabel: 'Подробнее',
    canPurchase: false,
    toneClass: 'text-rose-600 dark:text-rose-300',
    buttonClass: 'bg-surface-2 text-content hover:bg-surface-3',
  },
  ended: {
    status: 'ended',
    ctaLabel: 'Подробнее',
    canPurchase: false,
    toneClass: 'text-muted',
    buttonClass: 'bg-surface-2 text-content hover:bg-surface-3',
  },
}

const SALES_STATUSES: EffectiveSalesStatus[] = [
  'on_sale',
  'coming_soon',
  'sold_out',
  'sales_closed',
  'cancelled',
  'ended',
]

/** Дата/время сеанса в любом из двух форматов API. */
export function sessionStartsAt(session: CardSession | undefined): string {
  return session?.startsAt ?? session?.starts_at ?? ''
}

function startsAtMs(session: CardSession): number {
  const raw = sessionStartsAt(session)
  if (!raw) return Number.POSITIVE_INFINITY
  const value = new Date(raw).getTime()
  return Number.isNaN(value) ? Number.POSITIVE_INFINITY : value
}

function sortedSessions(event: EventCard): CardSession[] {
  return [...(event.sessions ?? [])].sort((a, b) => startsAtMs(a) - startsAtMs(b))
}

/**
 * Сеанс, к которому относится статус и который карточка показывает в дате.
 *
 * Сервер передаёт `sales_session_id`: это тот же сеанс, по которому считался
 * `sales_status`. Без него берём ближайший будущий неотменённый сеанс — так
 * дата и статус на карточке не могут разойтись.
 */
export function salesSession(event: EventCard): CardSession | undefined {
  const sessions = sortedSessions(event)
  const explicitId = event.sales_session_id ?? event.salesSessionId
  if (explicitId !== undefined && explicitId !== null) {
    const exact = sessions.find((session) => String(session.id) === String(explicitId))
    if (exact) return exact
  }

  const now = Date.now()
  const upcoming = sessions.filter((session) => startsAtMs(session) > now)
  const active = upcoming.filter((session) => session.status !== 'cancelled' && session.status !== 'completed')

  return active[0] ?? upcoming[0] ?? sessions[sessions.length - 1]
}

function fallbackStatus(event: EventCard): EffectiveSalesStatus {
  if (event.status === 'cancelled') return 'cancelled'
  if (event.status === 'completed' || event.status === 'archived') return 'ended'
  if (!['draft', 'scheduled', 'published'].includes(event.status)) return 'sales_closed'

  const sessions = sortedSessions(event)
  const session = salesSession(event)
  if (!session) {
    const now = Date.now()
    const hasPast = sessions.some((item) => startsAtMs(item) <= now)
    if (hasPast) return 'ended'
    return 'coming_soon'
  }

  const status = session.status ?? ''
  if (startsAtMs(session) <= Date.now()) {
    return status === 'cancelled' ? 'cancelled' : 'ended'
  }
  const seats = session.availableSeats ?? session.available_seats
  const sessionClosed = status === 'closed' || status === 'completed'
  const cancelled = status === 'cancelled'
  const soldOut = status === 'sold_out' || (status === 'on_sale' && seats === 0)
  const serverSalesOpen = session.sales_open ?? session.salesOpen

  if (cancelled) return 'cancelled'
  if (status === 'completed') return 'ended'
  if (sessionClosed) return 'sales_closed'
  if (soldOut) return 'sold_out'
  if (typeof serverSalesOpen === 'boolean') {
    if (serverSalesOpen) return 'on_sale'
    return status === 'scheduled' || status === 'draft' ? 'coming_soon' : 'sales_closed'
  }
  if (status === 'on_sale') return 'on_sale'
  if (status === 'scheduled' || status === 'draft') return 'coming_soon'
  return 'sales_closed'
}

/** Итоговый статус: серверный, а при его отсутствии — совместимый фолбэк. */
export function effectiveSalesStatus(event: EventCard): EffectiveSalesStatus {
  const server = event.sales_status ?? event.salesStatus
  if (server && (SALES_STATUSES as string[]).includes(server)) {
    return server as EffectiveSalesStatus
  }
  return fallbackStatus(event)
}

/** Подпись, кнопка и цвета одной карточки. `label` для отмены зависит от того, что отменено. */
export function salesPresentation(event: EventCard): SalesPresentation {
  const status = effectiveSalesStatus(event)
  const base = PRESENTATION[status]
  let label: string
  switch (status) {
    case 'on_sale':
      label = 'В продаже'
      break
    case 'coming_soon':
      label = 'Скоро в продаже'
      break
    case 'sold_out':
      label = 'Все билеты проданы'
      break
    case 'sales_closed':
      label = 'Продажи закрыты'
      break
    case 'cancelled':
      label = event.status === 'cancelled' ? 'Мероприятие отменено' : 'Сеанс отменён'
      break
    case 'ended':
      label = 'Мероприятие завершено'
      break
  }
  return { ...base, label }
}
