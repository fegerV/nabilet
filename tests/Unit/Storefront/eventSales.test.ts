import { describe, expect, it } from 'vitest'
import {
  effectiveSalesStatus,
  salesPresentation,
  salesSession,
} from '@/lib/eventSales'
import type { EventCard, SalesStatus } from '@/lib/types'

const START = '2030-03-14T19:00:00+05:00'

function card(overrides: Partial<EventCard> = {}): EventCard {
  return {
    id: '1',
    title: 'Тестовое событие',
    status: 'published',
    price_from_minor: 70000,
    age_limit: 12,
    sessions: [
      {
        id: 's1',
        startsAt: START,
        status: 'on_sale',
        sales_open: true,
        availableSeats: 10,
      },
    ],
    ...overrides,
  }
}

describe('eventSales / единый эффективный статус', () => {
  it.each<[SalesStatus, string, string, boolean]>([
    ['on_sale', 'В продаже', 'Купить билет', true],
    ['coming_soon', 'Скоро в продаже', 'Подробнее', false],
    ['sold_out', 'Все билеты проданы', 'Подробнее', false],
    ['sales_closed', 'Продажи закрыты', 'Подробнее', false],
    ['cancelled', 'Мероприятие отменено', 'Подробнее', false],
    ['ended', 'Мероприятие завершено', 'Подробнее', false],
  ])('статус %s даёт одну подпись, одну кнопку и признак покупки', (status, label, cta, canPurchase) => {
    const view = salesPresentation(card({ status: status === 'cancelled' ? 'cancelled' : 'published', sales_status: status }))

    expect(view.status).toBe(status)
    expect(view.label).toBe(label)
    expect(view.ctaLabel).toBe(cta)
    expect(view.canPurchase).toBe(canPurchase)
  })

  it('серверный sales_status важнее локального статуса сеанса', () => {
    // Сеанс ещё on_sale, но окно продаж уже закрыто — сервер говорит sales_closed.
    // Карточка не имеет права вывести «В продаже» только по статусу сеанса.
    const view = salesPresentation(card({
      sales_status: 'sales_closed',
      sessions: [{ id: 's1', startsAt: START, status: 'on_sale', sales_open: false, availableSeats: 10 }],
    }))

    expect(view.status).toBe('sales_closed')
    expect(view.ctaLabel).toBe('Подробнее')
    expect(view.label).not.toBe('В продаже')
  })

  it('без sales_status не обещает продажу для scheduled-сеанса', () => {
    const event = card({
      sessions: [{ id: 's1', startsAt: START, status: 'scheduled', sales_open: false, availableSeats: 10 }],
    })

    expect(effectiveSalesStatus(event)).toBe('coming_soon')
    expect(salesPresentation(event).ctaLabel).toBe('Подробнее')
  })

  it('отменённый сеанс не покупается, но подпись различает отмену мероприятия', () => {
    const sessionCancelled = card({
      sales_status: 'cancelled',
      sessions: [{ id: 's1', startsAt: START, status: 'cancelled', sales_open: false }],
    })
    const eventCancelled = card({
      status: 'cancelled',
      sales_status: 'cancelled',
      sessions: [{ id: 's1', startsAt: START, status: 'on_sale', sales_open: true, availableSeats: 10 }],
    })

    expect(salesPresentation(sessionCancelled).label).toBe('Сеанс отменён')
    expect(salesPresentation(eventCancelled).label).toBe('Мероприятие отменено')
    expect(salesPresentation(eventCancelled).canPurchase).toBe(false)
    expect(salesPresentation(eventCancelled).ctaLabel).toBe('Подробнее')
  })

  it('карточка показывает дату того же сеанса, по которому посчитан статус', () => {
    const event = card({
      sales_status: 'on_sale',
      sales_session_id: 's2',
      sessions: [
        { id: 's1', startsAt: '2030-03-10T12:00:00+05:00', status: 'closed', sales_open: false },
        { id: 's2', startsAt: '2030-03-20T19:00:00+05:00', status: 'on_sale', sales_open: true, availableSeats: 3 },
      ],
    })

    expect(salesSession(event)?.id).toBe('s2')
  })
})
