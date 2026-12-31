import { expect, test, type Page } from '@playwright/test'

/**
 * Регрессии карточек афиши: адаптивная сетка, единый статус продаж,
 * длинные названия и мероприятия без обложки.
 *
 * Тест герметичен: API витрины подменяется фикстурами, поэтому не зависит от
 * того, какие мероприятия сейчас опубликованы на стенде, и ничего не меняет в
 * базе. Запуск:
 *   E2E_BASE_URL=http://127.0.0.1:5174 npm run e2e -- tests/e2e/storefront-cards.spec.ts
 * На Windows для локального стенда может понадобиться E2E_BROWSER_CHANNEL=chrome.
 */
test.use({ serviceWorkers: 'block' })

const WIDTHS = [320, 360, 375, 390, 430, 601, 768, 1023, 1024, 1440, 1920]

const STATUS_CASES = [
  ['on-sale', 'on_sale', 'В продаже', 'Купить билет'],
  ['coming-soon', 'coming_soon', 'Скоро в продаже', 'Подробнее'],
  ['sold-out', 'sold_out', 'Все билеты проданы', 'Подробнее'],
  ['sales-closed', 'sales_closed', 'Продажи закрыты', 'Подробнее'],
  ['cancelled', 'cancelled', 'Мероприятие отменено', 'Подробнее'],
  ['ended', 'ended', 'Мероприятие завершено', 'Подробнее'],
] as const

function dataPoster(label: string, from: string, to: string): string {
  const svg = [
    '<svg xmlns="http://www.w3.org/2000/svg" width="400" height="600" viewBox="0 0 400 600">',
    `<defs><linearGradient id="g" x1="0" y1="0" x2="1" y2="1"><stop stop-color="${from}"/><stop offset="1" stop-color="${to}"/></linearGradient></defs>`,
    '<rect width="400" height="600" fill="url(#g)"/>',
    '<circle cx="300" cy="150" r="95" fill="rgba(255,255,255,.18)"/>',
    '<circle cx="90" cy="480" r="130" fill="rgba(255,255,255,.10)"/>',
    `<text x="32" y="300" fill="white" font-family="Arial, sans-serif" font-size="34" font-weight="700">${label}</text>`,
    `<text x="32" y="342" fill="rgba(255,255,255,.8)" font-family="Arial, sans-serif" font-size="20">NABILET</text>`,
    '</svg>',
  ].join('')
  return `data:image/svg+xml;charset=utf-8,${encodeURIComponent(svg)}`
}

function iso(daysFromNow: number): string {
  return new Date(Date.now() + daysFromNow * 86_400_000).toISOString()
}

interface FixtureOptions {
  mobileLayout?: 'horizontal' | 'vertical' | 'compact'
  columns?: number
  mode?: 'dark' | 'light'
}

function storefront(options: FixtureOptions = {}) {
  const { mobileLayout = 'horizontal', columns = 3, mode = 'dark' } = options
  return {
    version: 1,
    theme: {
      preset: 'violet',
      brand: '#6D4AFF',
      brandStrong: '#5A31F0',
      accent: '#FF5C22',
      accentStrong: '#F03F00',
      radius: 16,
      mode,
      surface: 'tinted',
    },
    branding: { name: 'NABILET', tagline: 'Билеты на события', logoUrl: '', logoMark: 'Н', faviconUrl: '' },
    header: { showSearch: false, showCart: false, showThemeToggle: false, nav: [] },
    footer: { text: 'NABILET — тестовая витрина', columns: [], links: [], social: [] },
    support: { phone: '', email: '', telegram: '', whatsapp: '', message: '' },
    sections: [
      {
        id: 'sec_posters_test',
        type: 'posters',
        visible: true,
        title: 'Афиша',
        subtitle: 'Ближайшие мероприятия',
        settings: {
          layout: 'grid',
          columns,
          mobileLayout,
          limit: 12,
          sort: 'date',
          category: '',
          showFilters: false,
        },
      },
    ],
  }
}

function eventFixtures() {
  const longTitle =
    'Международный фестиваль современной музыки и визуального искусства «Северное сияние»: гала-концерт с участием симфонического оркестра'
  const one = (
    id: string,
    title: string,
    days: number,
    status: 'on_sale' | 'coming_soon' | 'sold_out' | 'sales_closed' | 'cancelled' | 'ended',
    extra: Record<string, unknown> = {},
  ) => {
    const sessionStatus =
      status === 'on_sale'
        ? 'on_sale'
        : status === 'coming_soon'
          ? 'scheduled'
          : status === 'sold_out'
            ? 'sold_out'
            : status === 'cancelled'
              ? 'cancelled'
              : status === 'ended'
                ? 'completed'
                : 'closed'
    const startsAt = iso(days)
    return {
      id,
      public_id: `01TEST${id.toUpperCase().replace(/[^A-Z0-9]/g, '')}`,
      slug: id,
      title,
      status: status === 'cancelled' ? 'cancelled' : status === 'ended' ? 'completed' : 'published',
      age_limit: 12,
      category: { name: 'Концерты' },
      venue: { name: 'Вавилон', city: 'Сургут' },
      poster: dataPoster(title.slice(0, 14), '#2A2450', '#6D4AFF'),
      price_from_minor: 70000,
      priceFromMinor: 70000,
      sales_status: status,
      salesStatus: status,
      sales_session_id: `s-${id}`,
      salesSessionId: `s-${id}`,
      sessions: [
        {
          id: `s-${id}`,
          startsAt,
          starts_at: startsAt,
          timezone: 'Europe/Moscow',
          status: sessionStatus,
          sales_open: status === 'on_sale',
          salesOpen: status === 'on_sale',
          availableSeats: status === 'on_sale' ? 453 : 0,
          available_seats: status === 'on_sale' ? 453 : 0,
        },
      ],
      ...extra,
    }
  }

  return [
    one('long-title', longTitle, 1, 'on_sale', {
      poster: undefined,
      age_limit: null,
      price_from_minor: 120000,
      priceFromMinor: 120000,
      category: { name: 'Фестивали' },
      venue: { name: 'Большой концертный зал «Вавилон»', city: 'Сургут' },
    }),
    one('on-sale', 'Faktor 2 (Фактор 2)', 2, 'on_sale', { age_limit: 16 }),
    one('sold-out', 'Тестовый концерт NABILET — Вавилон', 4, 'sold_out', { poster: undefined, age_limit: null }),
    one('free', 'Симфония света', 7, 'on_sale', {
      price_from_minor: 0,
      priceFromMinor: 0,
      age_limit: 6,
      category: { name: 'Классика' },
    }),
    one('cancelled', 'Отменённый спектакль «Три сестры»', 12, 'cancelled', { age_limit: 16 }),
    one('coming-soon', 'Линда', 26, 'coming_soon', { age_limit: 12 }),
    // Ссылка задана, но файл недоступен: карточка обязана показать заглушку,
    // а не пустой прямоугольник (такой случай был на реальном стенде).
    one('sales-closed', 'Xcho', 55, 'sales_closed', {
      age_limit: 12,
      poster: 'data:image/svg+xml;charset=utf-8,%3Cnot-an-image',
    }),
    one('ended', 'Завершившийся концерт', -5, 'ended', {
      age_limit: null,
      price_from_minor: null,
      priceFromMinor: null,
    }),
  ]
}

async function mockStorefront(page: Page, options: FixtureOptions = {}) {
  const config = storefront(options)
  await page.route(/\/api\/v1\/storefront(\?.*)?$/, (route) =>
    route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: config }) }),
  )
  await page.route(/\/api\/v1\/events(\?.*)?$/, (route) =>
    route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify({ data: eventFixtures(), meta: { current_page: 1, per_page: 100, total: 8, last_page: 1 } }),
    }),
  )
}

async function openCatalog(page: Page, width: number, options: FixtureOptions = {}) {
  await mockStorefront(page, options)
  await page.setViewportSize({ width, height: width <= 430 ? 844 : 1000 })
  await page.goto('/', { waitUntil: 'domcontentloaded' })
  await expect(page.locator('.event-card')).toHaveCount(8)
  await page.waitForTimeout(150)
}

async function cardInfo(page: Page) {
  return page.evaluate(() =>
    [...document.querySelectorAll<HTMLElement>('.event-card')].map((card) => {
      const media = card.querySelector<HTMLElement>('.event-card__media')!
      const body = card.querySelector<HTMLElement>('.event-card__body')!
      const title = card.querySelector<HTMLElement>('.event-card__title')!
      const cta = card.querySelector<HTMLElement>('.event-card__cta')!
      const favorite = card.querySelector<HTMLElement>('.event-card__favorite')
      const age = card.querySelector<HTMLElement>('.event-card__age')
      const price = card.querySelector<HTMLElement>('.event-card__price')!
      const status = card.querySelector<HTMLElement>('.event-card__status')!
      const box = (el: HTMLElement) => {
        const r = el.getBoundingClientRect()
        return {
          x: r.x,
          y: r.y,
          left: r.left,
          top: r.top,
          right: r.right,
          bottom: r.bottom,
          width: r.width,
          height: r.height,
          // Координаты документа, а не вьюпорта: hover() может прокрутить страницу,
          // это не должно выглядеть как скачок соседней карточки.
          docX: r.left + window.scrollX,
          docY: r.top + window.scrollY,
        }
      }
      const cardStyle = getComputedStyle(card)
      const titleStyle = getComputedStyle(title)
      const bodyStyle = getComputedStyle(body)
      return {
        id: card.dataset.eventId,
        status: card.dataset.salesStatus,
        mobileLayout: card.dataset.mobileLayout,
        card: box(card),
        media: box(media),
        body: box(body),
        title: box(title),
        cta: box(cta),
        favorite: favorite ? box(favorite) : null,
        age: age ? box(age) : null,
        price: box(price),
        statusBox: box(status),
        statusText: status.textContent?.trim(),
        ctaText: cta.textContent?.trim(),
        ctaAction: cta.dataset.action,
        titleText: title.textContent?.trim(),
        cardPadding: { left: parseFloat(cardStyle.paddingLeft), right: parseFloat(cardStyle.paddingRight), top: parseFloat(cardStyle.paddingTop) },
        bodyPadding: { left: parseFloat(bodyStyle.paddingLeft), right: parseFloat(bodyStyle.paddingRight), top: parseFloat(bodyStyle.paddingTop), bottom: parseFloat(bodyStyle.paddingBottom) },
        borderRadius: parseFloat(cardStyle.borderTopLeftRadius),
        flexDirection: cardStyle.flexDirection,
        lineClamp: titleStyle.webkitLineClamp,
        textOverflow: titleStyle.textOverflow,
        titleLineHeight: parseFloat(titleStyle.lineHeight),
        // Высота отрисованного блока, а не scrollHeight: при line-clamp
        // scrollHeight содержит весь невидимый текст и не говорит о числе строк.
        titleLines: Math.round(title.getBoundingClientRect().height / parseFloat(titleStyle.lineHeight)),
        ctaOverflow: cta.scrollWidth > cta.clientWidth + 1,
        cardOverflow: card.scrollWidth > card.clientWidth + 1,
        mediaImage: media.querySelector('img')?.getAttribute('src') ?? null,
        placeholder: Boolean(media.querySelector('.event-card__placeholder')),
        mediaText: media.textContent?.trim() ?? '',
      }
    }),
  )
}

function rowsByTop(cards: Awaited<ReturnType<typeof cardInfo>>) {
  const rows = new Map<number, typeof cards>()
  for (const card of cards) {
    // Разные карточки одного ряда в CSS Grid начинаются на одной координате.
    const key = Math.round(card.card.top / 4) * 4
    const row = rows.get(key) ?? []
    row.push(card)
    rows.set(key, row)
  }
  return [...rows.values()].sort((a, b) => a[0].card.top - b[0].card.top)
}

function overlaps(a: { left: number; top: number; right: number; bottom: number }, b: { left: number; top: number; right: number; bottom: number }): boolean {
  return a.left < b.right - 1 && a.right > b.left + 1 && a.top < b.bottom - 1 && a.bottom > b.top
    ? true
    : false
}

function uniqueColumns(cards: Awaited<ReturnType<typeof cardInfo>>): number {
  return new Set(cards.map((card) => Math.round(card.card.left / 2) * 2)).size
}

test.describe('Карточки афиши / адаптивная сетка', () => {
  for (const width of WIDTHS) {
    test(`[cards.grid.${width}] ширина ${width}: ${width <= 600 ? 'одна колонка' : width <= 1023 ? 'две колонки' : 'три колонки'} без прокрутки и обрезаний`, async ({ page }) => {
      await openCatalog(page, width)
      const cards = await cardInfo(page)

      const expectedColumns = width <= 600 ? 1 : width <= 1023 ? 2 : 3
      const columns = uniqueColumns(cards)
      expect(columns, `колонок на ${width}px`).toBe(expectedColumns)

      // Одинаковая ширина карточек в пределах ряда; ряд не выходит за сетку.
      const rowMap = rowsByTop(cards)
      for (const row of rowMap) {
        for (const card of row) {
          expect(Math.abs(card.card.height - row[0].card.height), 'высота карточек ряда').toBeLessThanOrEqual(1)
          // Кнопка и цена не выходят за карточку.
          expect(card.cta.left).toBeGreaterThanOrEqual(card.card.left - 0.5)
          expect(card.cta.right).toBeLessThanOrEqual(card.card.right + 0.5)
          expect(card.cta.bottom).toBeLessThanOrEqual(card.card.bottom + 0.5)
        }
      }

      const noOverflow = await page.evaluate(() => ({
        document: document.documentElement.scrollWidth <= window.innerWidth + 1,
        body: document.body.scrollWidth <= window.innerWidth + 1,
      }))
      expect(noOverflow.document, 'горизонтальная прокрутка документа').toBe(true)
      expect(noOverflow.body, 'горизонтальная прокрутка body').toBe(true)

      for (const card of cards) {
        expect(card.ctaOverflow, `${card.id}: обрезанная кнопка`).toBe(false)
        expect(card.cardOverflow, `${card.id}: содержимое шире карточки`).toBe(false)
        expect(card.cta.height, `${card.id}: высота кнопки >= 44`).toBeGreaterThanOrEqual(44)
        if (card.favorite) expect(card.favorite.height, `${card.id}: высота избранного >= 44`).toBeGreaterThanOrEqual(44)
        expect(card.borderRadius).toBeGreaterThanOrEqual(12)
        expect(card.borderRadius).toBeLessThanOrEqual(16)
        // Отступы 12–16 px: у горизонтальной карточки они на корне, у
        // вертикальной/компактной — на теле.
        const horizontalPadding = card.mobileLayout === 'horizontal' && width <= 600
        if (horizontalPadding) {
          for (const side of ['left', 'top', 'right']) {
            expect(card.cardPadding[side as 'left' | 'top' | 'right']).toBeGreaterThanOrEqual(12)
            expect(card.cardPadding[side as 'left' | 'top' | 'right']).toBeLessThanOrEqual(16)
          }
        } else {
          expect(card.bodyPadding.left, `${card.id}: левый отступ`).toBeGreaterThanOrEqual(12)
          expect(card.bodyPadding.left, `${card.id}: левый отступ`).toBeLessThanOrEqual(16)
          expect(card.bodyPadding.right, `${card.id}: правый отступ`).toBeGreaterThanOrEqual(12)
          expect(card.bodyPadding.right, `${card.id}: правый отступ`).toBeLessThanOrEqual(16)
        }
        // Избранное и возраст не перекрывают афишу.
        if (card.favorite) expect(overlaps(card.favorite, card.media), `${card.id}: сердце на афише`).toBe(false)
        if (card.age) expect(overlaps(card.age, card.media), `${card.id}: возраст на афише`).toBe(false)
        expect(card.mediaText, `${card.id}: текст поверх афиши`).toBe('')
      }

      // На телефоне по умолчанию — горизонтальная карточка: афиша 2:3 слева,
      // информация и кнопка справа.
      if (width <= 600) {
        for (const card of cards) {
          expect(card.flexDirection, `${card.id}: направление карточки`).toBe('row')
          expect(card.media.left, `${card.id}: афиша слева`).toBeLessThan(card.body.left)
          expect(card.media.width / card.media.height, `${card.id}: пропорции афиши 2:3`).toBeCloseTo(2 / 3, 1)
        }
      } else {
        for (const card of cards) {
          expect(card.flexDirection, `${card.id}: вертикальная карточка`).toBe('column')
          expect(card.media.bottom, `${card.id}: афиша сверху`).toBeLessThanOrEqual(card.body.top + 1)
        }
      }
    })
  }

  test('[cards.grid.boundary] 600 px — ещё телефон, 601 px — уже две колонки', async ({ page }) => {
    await openCatalog(page, 600)
    let cards = await cardInfo(page)
    expect(uniqueColumns(cards)).toBe(1)
    expect(cards[0].flexDirection).toBe('row')

    await page.setViewportSize({ width: 601, height: 900 })
    await page.waitForTimeout(150)
    cards = await cardInfo(page)
    expect(uniqueColumns(cards)).toBe(2)
    expect(cards[0].flexDirection).toBe('column')
  })

  test('[cards.grid.columns] на 1440 px настройка «4 колонки» даёт четыре карточки в ряд', async ({ page }) => {
    await openCatalog(page, 1440, { columns: 4 })
    const cards = await cardInfo(page)
    expect(uniqueColumns(cards)).toBe(4)
    expect(rowsByTop(cards)[0]).toHaveLength(4)
  })
})

test.describe('Карточки афиши / единый статус продаж', () => {
  test('[cards.status] каждая карточка показывает ровно один согласованный статус и одну кнопку', async ({ page }) => {
    await openCatalog(page, 390)
    const cards = await cardInfo(page)
    const byId = Object.fromEntries(cards.map((card) => [card.id, card]))

    for (const [id, status, label, cta] of STATUS_CASES) {
      const card = byId[id]
      expect(card, id).toBeTruthy()
      expect(card.status).toBe(status)
      expect(card.statusText).toBe(label)
      expect(card.ctaAction).toBe(status === 'on_sale' ? 'buy' : 'details')
      expect(card.ctaText).toBe(cta)
      expect(card.ctaText).not.toBe('Выбрать')
    }

    const labels = await page.evaluate(() =>
      [...document.querySelectorAll('.event-card')].map((card) => ({
        id: (card as HTMLElement).dataset.eventId,
        text: card.textContent ?? '',
        statusCount: card.querySelectorAll('.event-card__status').length,
        badges: card.querySelectorAll('[class*="badge"], [class*="Badge"]').length,
      })),
    )
    for (const card of labels) {
      expect(card.statusCount, `${card.id}: подписей статуса`).toBe(1)
      expect(card.badges, `${card.id}: лишних плашек статуса`).toBe(0)
      if (card.id === 'on_sale') {
        expect(card.text).not.toContain('Скоро в продаже')
        expect(card.text).not.toContain('Все билеты проданы')
        expect(card.text).not.toContain('Продажи закрыты')
      }
      if (card.id === 'coming_soon' || card.id === 'sold_out' || card.id === 'sales_closed') {
        expect(card.text).not.toContain('Купить билет')
        expect(card.text).not.toContain('В продаже')
      }
      if (card.id === 'cancelled' || card.id === 'ended') {
        expect(card.text).not.toContain('Купить билет')
        expect(card.text).not.toContain('В продаже')
      }
    }
  })

  test('[cards.status] отменённое мероприятие нельзя купить, но можно открыть подробности', async ({ page }) => {
    await openCatalog(page, 360)
    const cancelled = page.locator('.event-card[data-event-id="cancelled"]')
    await expect(cancelled.locator('.event-card__status')).toHaveText('Мероприятие отменено')
    await expect(cancelled.locator('.event-card__cta')).toHaveText('Подробнее')
    await expect(cancelled.locator('.event-card__cta')).toHaveAttribute('data-action', 'details')
    await expect(cancelled.locator('.event-card__cta')).toHaveAttribute('href', '/event/cancelled')
    await expect(page.locator('.event-card[data-event-id="cancelled"]')).not.toContainText('Купить билет')
  })

  test('[cards.status] кнопка «Купить билет» ведёт на страницу мероприятия', async ({ page }) => {
    await openCatalog(page, 390)
    const buy = page.locator('.event-card[data-event-id="on-sale"] .event-card__cta')
    await expect(buy).toHaveAttribute('data-action', 'buy')
    await expect(buy).toHaveAttribute('href', '/event/on-sale')
  })

  test('[cards.link] карточка открывается по доступному имени «Открыть событие …»', async ({ page }) => {
    await openCatalog(page, 390)
    const cardLink = page.getByRole('link', { name: 'Открыть событие Faktor 2 (Фактор 2)', exact: true })
    await expect(cardLink).toBeVisible()
    await cardLink.click()
    await expect(page).toHaveURL(/\/event\/on-sale$/)
  })
})

test.describe('Карточки афиши / длинные названия и отсутствующая обложка', () => {
  test('[cards.long-title] длинное название занимает не более трёх строк и не распирает карточку', async ({ page }) => {
    await openCatalog(page, 320)
    let cards = await cardInfo(page)
    let long = cards.find((card) => card.id === 'long-title')!
    expect(long.titleText).toContain('Международный фестиваль современной музыки')
    expect(long.lineClamp).toBe('3')
    expect(long.titleLines).toBeLessThanOrEqual(3)
    expect(long.cardOverflow).toBe(false)

    // Длинное название не должно создавать горизонтальную прокрутку и в
    // компактной сетке 2×N на самом узком экране.
    await openCatalog(page, 320, { mobileLayout: 'compact' })
    cards = await cardInfo(page)
    long = cards.find((card) => card.id === 'long-title')!
    expect(long.titleLines).toBeLessThanOrEqual(3)
    expect(long.cardOverflow).toBe(false)
    const docOverflow = await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1)
    expect(docOverflow).toBe(true)
  })

  test('[cards.missing-cover] без обложки показывается нейтральная заглушка без градиента', async ({ page }) => {
    await openCatalog(page, 390)
    for (const id of ['long-title', 'sold-out']) {
      const card = page.locator(`.event-card[data-event-id="${id}"]`)
      await expect(card.locator('.event-card__media img')).toHaveCount(0)
      await expect(card.locator('.event-card__placeholder')).toBeVisible()
      await expect(card.locator('.event-card__placeholder')).toHaveAttribute('aria-label', 'Афиша отсутствует')
    }
    // Битая ссылка: изображение ленивое, поэтому сначала прокручиваем к нему —
    // браузер пытается загрузить файл, получает ошибку и карточка переключается
    // на ту же заглушку.
    const broken = page.locator('.event-card[data-event-id="sales-closed"]')
    await broken.scrollIntoViewIfNeeded()
    await expect(broken.locator('.event-card__placeholder')).toBeVisible()
    await expect(broken.locator('.event-card__media img')).toHaveCount(0)
    const styles = await page.evaluate(() =>
      [...document.querySelectorAll<HTMLElement>('.event-card__placeholder')].map((el) => {
        const style = getComputedStyle(el)
        return { backgroundImage: style.backgroundImage, background: style.background }
      }),
    )
    for (const style of styles) {
      expect(style.backgroundImage).toBe('none')
      expect(style.background).not.toContain('gradient')
    }
    const media = await cardInfo(page)
    const missing = media.find((card) => card.id === 'long-title')!
    expect(missing.mediaImage).toBeNull()
    expect(missing.mediaText).toBe('')
    // Заглушка сохраняет вертикальные пропорции афиши 2:3.
    expect(missing.media.width / missing.media.height).toBeCloseTo(2 / 3, 1)
  })

  test('[cards.missing-cover] заглушка и длинное название не ломают десктопную сетку', async ({ page }) => {
    await openCatalog(page, 1440)
    const cards = await cardInfo(page)
    expect(uniqueColumns(cards)).toBe(3)
    const long = cards.find((card) => card.id === 'long-title')!
    expect(long.placeholder).toBe(true)
    expect(long.titleLines).toBeLessThanOrEqual(3)
    for (const row of rowsByTop(cards)) {
      expect(new Set(row.map((card) => Math.round(card.card.height))).size).toBe(1)
    }
  })
})

test.describe('Карточки афиши / мобильные представления конструктора', () => {
  test('[cards.mobile.vertical] вертикальные карточки — по одной в ряд', async ({ page }) => {
    await openCatalog(page, 390, { mobileLayout: 'vertical' })
    const cards = await cardInfo(page)
    expect(uniqueColumns(cards)).toBe(1)
    for (const card of cards) {
      expect(card.flexDirection).toBe('column')
      expect(card.media.bottom).toBeLessThanOrEqual(card.body.top + 1)
      expect(card.cta.height).toBeGreaterThanOrEqual(44)
    }
    const noOverflow = await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1)
    expect(noOverflow).toBe(true)
  })

  test('[cards.mobile.compact] компактная сетка — две карточки в ряд, без обрезаний и переполнения', async ({ page }) => {
    for (const width of [320, 360, 390, 430]) {
      await openCatalog(page, width, { mobileLayout: 'compact' })
      const cards = await cardInfo(page)
      expect(uniqueColumns(cards), `компактных колонок на ${width}px`).toBe(2)
      for (const card of cards) {
        expect(card.flexDirection, 'компактная карточка вертикальная').toBe('column')
        expect(card.cta.height).toBeGreaterThanOrEqual(44)
        expect(card.ctaOverflow).toBe(false)
        expect(card.cardOverflow).toBe(false)
        expect(card.media.width / card.media.height).toBeCloseTo(2 / 3, 1)
        if (card.favorite) expect(card.favorite.height).toBeGreaterThanOrEqual(44)
      }
      const rows = rowsByTop(cards)
      for (const row of rows) {
        expect(row).toHaveLength(2)
        expect(Math.abs(row[0].card.height - row[1].card.height)).toBeLessThanOrEqual(1)
      }
      const overflow = await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1)
      expect(overflow, `прокрутка на ${width}px`).toBe(true)
    }
  })

  test('[cards.mobile.preview] настройка сохраняется в конфиге и не влияет на планшет', async ({ page }) => {
    await openCatalog(page, 768, { mobileLayout: 'compact' })
    const cards = await cardInfo(page)
    // До 600 px — 2×N, но на планшете правило «две колонки» уже диктует сетка.
    expect(uniqueColumns(cards)).toBe(2)
    expect(cards[0].flexDirection).toBe('column')
    expect(cards[0].mobileLayout).toBe('compact')
  })
})

test.describe('Карточки афиши / наведение и светлая тема', () => {
  test('[cards.hover] наведение не меняет размеры карточек и не сдвигает соседей', async ({ page }) => {
    await openCatalog(page, 1440)
    const first = page.locator('.event-card').first()
    const before = (await cardInfo(page)).slice(0, 2)

    await first.hover()
    await page.waitForTimeout(280)
    const after = (await cardInfo(page)).slice(0, 2)

    expect(after[0].card.width).toBeCloseTo(before[0].card.width, 1)
    expect(after[0].card.height).toBeCloseTo(before[0].card.height, 1)
    expect(after[0].card.docX).toBeCloseTo(before[0].card.docX, 1)
    // Соседняя карточка не должна прыгать из-за hover-эффекта.
    expect(after[1].card.docX).toBeCloseTo(before[1].card.docX, 1)
    expect(after[1].card.docY).toBeCloseTo(before[1].card.docY, 1)
  })

  test('[cards.theme.light] светлая тема целиком оформлена и не содержит градиентных плашек на афише', async ({ page }) => {
    await openCatalog(page, 1440, { mode: 'light' })
    const htmlClass = await page.locator('html').getAttribute('class')
    expect(htmlClass ?? '').not.toContain('dark')
    await expect(page.locator('.event-card')).toHaveCount(8)
    const backgrounds = await page.evaluate(() =>
      [...document.querySelectorAll<HTMLElement>('.event-card')].map((card) => getComputedStyle(card).backgroundColor),
    )
    for (const background of backgrounds) expect(background).not.toBe('rgba(0, 0, 0, 0)')
    const docOverflow = await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1)
    expect(docOverflow).toBe(true)
  })
})

// Типографика не должна возвращаться к мелким размерам после редизайна.
test('карточки: читаемые размеры текста на десктопе и телефоне', async ({ page }) => {
  for (const [width, titleMin, metaMin, priceMin] of [[1440, 19, 14, 18], [390, 17, 13, 17]]) {
    await openCatalog(page, width)
    const metrics = await page.locator('.event-card').first().evaluate((card) => {
      const style = (selector: string) => getComputedStyle(card.querySelector(selector)!)
      return {
        title: parseFloat(style('.event-card__title').fontSize),
        family: style('.event-card__title').fontFamily,
        venue: parseFloat(style('.event-card__venue').fontSize),
        price: parseFloat(style('.event-card__price').fontSize),
        ctaHeight: card.querySelector('.event-card__cta')!.getBoundingClientRect().height,
      }
    })
    const loaded = await page.evaluate(async () => {
      const faces = await Promise.all([
        document.fonts.load('700 19px "Nabilet Manrope"', 'Афиша'),
        document.fonts.load('400 14px "Nabilet Inter"', 'Билеты ₽'),
        document.fonts.load('700 18px "Nabilet Inter"', '2 500 ₽'),
      ])
      return faces.every((group) => group.length > 0 && group.every((face) => face.status === 'loaded'))
    })
    expect(loaded).toBe(true)
    expect(metrics.title).toBeGreaterThanOrEqual(titleMin)
    expect(metrics.family).toContain('Nabilet Manrope')
    expect(metrics.venue).toBeGreaterThanOrEqual(metaMin)
    expect(metrics.price).toBeGreaterThanOrEqual(priceMin)
    expect(metrics.ctaHeight).toBeGreaterThanOrEqual(44)
  }
})
