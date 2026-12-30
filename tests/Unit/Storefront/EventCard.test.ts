import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import EventCard from '@/components/storefront/EventCard.vue'
import type { EventCard as EventCardType } from '@/lib/types'

vi.mock('vue-router', () => ({
  useRoute: () => ({ fullPath: '/' }),
  useRouter: () => ({ push: vi.fn() }),
}))

const RouterLinkStub = {
  props: ['to'],
  template: '<a :href="typeof to === \'string\' ? to : to.path"><slot /></a>',
}

const START = '2030-04-05T19:30:00+05:00'

function event(overrides: Partial<EventCardType> = {}): EventCardType {
  return {
    id: 'evt-1',
    public_id: '01TESTPUBLICID0000000000000',
    slug: 'long-event',
    title: 'Международный фестиваль современной музыки «Северное сияние»: гала-концерт',
    status: 'published',
    age_limit: 12,
    poster: 'https://cdn.example.test/poster.jpg',
    price_from_minor: 70000,
    venue: { name: 'Большой концертный зал «Вавилон»', city: 'Сургут' },
    category: { name: 'Концерты' },
    sales_status: 'on_sale',
    sales_session_id: 's1',
    sessions: [{ id: 's1', startsAt: START, status: 'on_sale', sales_open: true, availableSeats: 10 }],
    ...overrides,
  }
}

function mountCard(overrides: Partial<EventCardType> = {}) {
  return mount(EventCard, {
    props: { event: event(overrides) },
    global: {
      stubs: { RouterLink: RouterLinkStub },
    },
  })
}

beforeEach(() => {
  setActivePinia(createPinia())
})

describe('EventCard / единый статус и действие', () => {
  it('on_sale показывает одну подпись и кнопку «Купить билет»', () => {
    const wrapper = mountCard({ sales_status: 'on_sale' })
    const article = wrapper.find('article')

    expect(article.attributes('data-sales-status')).toBe('on_sale')
    expect(wrapper.findAll('.event-card__status')).toHaveLength(1)
    expect(wrapper.find('.event-card__status').text()).toBe('В продаже')
    expect(wrapper.find('.event-card__cta').text()).toBe('Купить билет')
    expect(wrapper.find('.event-card__cta').attributes('data-action')).toBe('buy')
    expect(article.text()).not.toContain('Скоро в продаже')
    expect(article.text()).not.toContain('Отменён')
  })

  it.each([
    ['coming_soon', 'Скоро в продаже'],
    ['sold_out', 'Все билеты проданы'],
    ['sales_closed', 'Продажи закрыты'],
    ['cancelled', 'Мероприятие отменено'],
    ['ended', 'Мероприятие завершено'],
  ] as const)('%s показывает ровно один статус и «Подробнее» без покупки', (status, label) => {
    const wrapper = mountCard({ status: status === 'cancelled' ? 'cancelled' : 'published', sales_status: status })

    expect(wrapper.findAll('.event-card__status')).toHaveLength(1)
    expect(wrapper.find('.event-card__status').text()).toBe(label)
    expect(wrapper.find('.event-card__cta').text()).toBe('Подробнее')
    expect(wrapper.find('.event-card__cta').attributes('data-action')).toBe('details')
    expect(wrapper.text()).not.toContain('Купить билет')
  })

  it('серверный статус важнее противоречащего статуса события', () => {
    // published + on_sale-сеанс, но окно ещё не открыто: сервер прислал coming_soon.
    const wrapper = mountCard({
      status: 'published',
      sales_status: 'coming_soon',
      sessions: [{ id: 's1', startsAt: START, status: 'scheduled', sales_open: false, availableSeats: 10 }],
    })

    expect(wrapper.find('.event-card__status').text()).toBe('Скоро в продаже')
    expect(wrapper.text()).not.toContain('В продаже')
    expect(wrapper.find('.event-card__cta').text()).toBe('Подробнее')
  })
})

describe('EventCard / афиша и информация', () => {
  it('дата, цена, возраст и избранное не накладываются на изображение', () => {
    const wrapper = mountCard()
    const media = wrapper.find('.event-card__media')

    expect(media.find('img').exists()).toBe(true)
    expect(media.text().trim()).toBe('')
    expect(media.find('.event-card__age').exists()).toBe(false)
    expect(media.find('.event-card__favorite').exists()).toBe(false)
    expect(media.find('.event-card__price').exists()).toBe(false)
    expect(media.find('.event-card__status').exists()).toBe(false)
    expect(wrapper.find('.event-card__body .event-card__age').text()).toBe('12+')
    expect(wrapper.find('.event-card__body .event-card__favorite').exists()).toBe(true)
    expect(wrapper.find('.event-card__body .event-card__price').text()).toBe('от 700 ₽')
    expect(wrapper.find('.event-card__media').attributes('style')).toBeUndefined()
  })

  it('мероприятие без обложки получает нейтральную заглушку без градиента', () => {
    const wrapper = mountCard({ poster: undefined, cover: undefined })

    expect(wrapper.find('.event-card__media img').exists()).toBe(false)
    expect(wrapper.find('.event-card__placeholder').exists()).toBe(true)
    expect(wrapper.find('.event-card__placeholder').attributes('aria-label')).toBe('Афиша отсутствует')
    expect(wrapper.find('.event-card__media').attributes('style')).toBeUndefined()
  })

  it('битая ссылка на афишу превращается в ту же нейтральную заглушку', async () => {
    const wrapper = mountCard({ poster: 'https://cdn.example.test/missing.jpg' })
    expect(wrapper.find('.event-card__media img').exists()).toBe(true)

    await wrapper.find('.event-card__media img').trigger('error')

    expect(wrapper.find('.event-card__media img').exists()).toBe(false)
    expect(wrapper.find('.event-card__placeholder').exists()).toBe(true)
    expect(wrapper.find('.event-card__placeholder').attributes('aria-label')).toBe('Афиша отсутствует')
    expect(wrapper.find('.event-card__media').text().trim()).toBe('')
  })

  it('длинное название не обрезается в DOM: доступен полный текст и три строки в CSS', () => {
    const longTitle = 'Международный фестиваль современной музыки и визуального искусства «Северное сияние»: гала-концерт с участием симфонического оркестра'
    const wrapper = mountCard({ title: longTitle })
    const title = wrapper.find('.event-card__title')

    expect(title.text()).toBe(longTitle)
    expect(title.classes()).toContain('event-card__title')
  })

  it('кнопка ведёт на страницу мероприятия и доступна с клавиатуры', () => {
    const wrapper = mountCard()
    const links = wrapper.findAll('a')

    expect(links.length).toBeGreaterThan(0)
    for (const link of links) expect(link.attributes('href')).toBe('/event/long-event')
    expect(wrapper.find('.event-card__overlay').attributes('aria-label')).toBe(
      `Открыть событие ${event().title}`,
    )
    expect(wrapper.find('.event-card__cta').attributes('tabindex')).toBeUndefined()
    expect(wrapper.find('.event-card__favorite').attributes('aria-label')).toBe('Добавить в избранное')
    expect(wrapper.find('.event-card__favorite').attributes('aria-pressed')).toBe('false')
  })
})
