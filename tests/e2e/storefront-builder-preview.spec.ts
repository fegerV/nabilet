import { expect, test } from '@playwright/test'

/**
 * Конструктор витрины: мобильный и десктопный предпросмотр должны быть в
 * одном окне и использовать ЧЕРНОВИК настроек, не дожидаясь сохранения.
 *
 * Требуются учётные данные администратора стенда:
 *   E2E_ADMIN_EMAIL / E2E_ADMIN_PASSWORD
 * Без них тест пропускается, чтобы обычный публичный прогон не падал.
 * Запуск локально:
 *   E2E_BASE_URL=http://127.0.0.1:5174 E2E_BROWSER_CHANNEL=chrome \
 *   E2E_ADMIN_EMAIL=admin@nabilet.local E2E_ADMIN_PASSWORD=admin123 \
 *   npx playwright test tests/e2e/storefront-builder-preview.spec.ts
 */
test.use({ serviceWorkers: 'block' })

const EMAIL = process.env.E2E_ADMIN_EMAIL || ''
const PASSWORD = process.env.E2E_ADMIN_PASSWORD || ''

function poster(label: string): string {
  const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="400" height="600"><rect width="400" height="600" fill="#4b2ed1"/><circle cx="300" cy="150" r="95" fill="#ffffff33"/><text x="32" y="310" fill="white" font-family="Arial" font-size="34">${label}</text></svg>`
  return `data:image/svg+xml;charset=utf-8,${encodeURIComponent(svg)}`
}

const iso = (days: number) => new Date(Date.now() + days * 86_400_000).toISOString()

const config = {
  version: 1,
  theme: { preset: 'violet', brand: '#6D4AFF', brandStrong: '#5A31F0', accent: '#FF5C22', accentStrong: '#F03F00', radius: 16, mode: 'dark', surface: 'tinted' },
  branding: { name: 'NABILET', tagline: 'Билеты на события', logoUrl: '', logoMark: 'Н', faviconUrl: '' },
  header: { showSearch: false, showCart: false, showThemeToggle: false, nav: [] },
  footer: { text: 'NABILET — тестовая витрина', columns: [], links: [], social: [] },
  support: { phone: '', email: '', telegram: '', whatsapp: '', message: '' },
  sections: [
    {
      id: 'sec_posters_builder',
      type: 'posters',
      visible: true,
      title: 'Афиша',
      subtitle: 'Ближайшие мероприятия',
      settings: { layout: 'grid', columns: 3, mobileLayout: 'horizontal', limit: 12, sort: 'date', category: '', showFilters: false },
    },
  ],
}

function event(id: string, title: string, days: number, withPoster: boolean) {
  const startsAt = iso(days)
  return {
    id,
    public_id: `01BUILDER${id.toUpperCase()}`,
    slug: id,
    title,
    status: 'published',
    age_limit: 12,
    category: { name: 'Концерты' },
    venue: { name: 'Вавилон', city: 'Сургут' },
    poster: withPoster ? poster(title.slice(0, 14)) : undefined,
    price_from_minor: 70000,
    priceFromMinor: 70000,
    sales_status: 'on_sale',
    salesStatus: 'on_sale',
    sales_session_id: `s-${id}`,
    salesSessionId: `s-${id}`,
    sessions: [{ id: `s-${id}`, startsAt, starts_at: startsAt, timezone: 'Europe/Moscow', status: 'on_sale', sales_open: true, salesOpen: true, availableSeats: 10, available_seats: 10 }],
  }
}

test.describe('Конструктор витрины / предпросмотр устройств', () => {
  test.skip(!EMAIL || !PASSWORD, 'Нужны E2E_ADMIN_EMAIL и E2E_ADMIN_PASSWORD')

  test('[builder.preview] телефон и компьютер видны одновременно, настройка меняет мобильную сетку без сохранения', async ({ page, request }) => {
    const login = await request.post('/api/v1/auth/login', { data: { email: EMAIL, password: PASSWORD } })
    expect(login.ok(), `login: ${login.status()}`).toBeTruthy()
    const body = await login.json() as { data: { token: string; user: unknown } }

    await page.addInitScript(({ token, user }) => {
      localStorage.setItem('nabilet_admin_token', token)
      localStorage.setItem('nabilet_admin_user', JSON.stringify(user))
    }, { token: body.data.token, user: body.data.user })

    await page.route(/\/api\/v1\/admin\/storefront(\?.*)?$/, (route) =>
      route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: config, meta: { is_default: false, organization_id: '1' } }) }),
    )
    await page.route(/\/api\/v1\/storefront(\?.*)?$/, (route) =>
      route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: config, meta: { organization_id: '1' } }) }),
    )
    await page.route(/\/api\/v1\/events(\?.*)?$/, (route) =>
      route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
          data: [
            event('builder-1', 'Первый концерт', 2, true),
            event('builder-2', 'Второй концерт', 5, true),
            event('builder-3', 'Третий концерт', 9, false),
          ],
        }),
      }),
    )

    await page.setViewportSize({ width: 1440, height: 1100 })
    await page.goto('/admin/storefront', { waitUntil: 'domcontentloaded' })
    await expect(page.getByRole('tab', { name: 'Предпросмотр' })).toBeVisible()

    // Настройка лежит в инспекторе выбранной секции «Афиша».
    const mobileSetting = page.getByLabel('Карточки на телефоне')
    await expect(mobileSetting).toHaveValue('horizontal')

    await page.getByRole('tab', { name: 'Предпросмотр' }).click()
    await expect(page.getByText('Мобильная версия', { exact: true })).toBeVisible()
    await expect(page.getByText('Десктопная версия', { exact: true })).toBeVisible()

    const mobilePane = page.locator('.preview-viewport--mobile')
    const desktopPane = page.locator('.preview-viewport--desktop')
    await expect(mobilePane.locator('.event-card')).toHaveCount(3)
    await expect(desktopPane.locator('.event-card')).toHaveCount(3)

    const styles = async (pane: ReturnType<typeof page.locator>) => pane.evaluate((root) => {
      const card = root.querySelector<HTMLElement>('.event-card')!
      const grid = root.querySelector<HTMLElement>('.event-grid')!
      const media = root.querySelector<HTMLElement>('.event-card__media')!
      return {
        direction: getComputedStyle(card).flexDirection,
        columns: getComputedStyle(grid).gridTemplateColumns.split(' ').length,
        mediaTop: media.getBoundingClientRect().top,
        bodyTop: root.querySelector<HTMLElement>('.event-card__body')!.getBoundingClientRect().top,
      }
    })

    let mobile = await styles(mobilePane)
    let desktop = await styles(desktopPane)
    expect(mobile.direction, 'мобильный предпросмотр — горизонтальная карточка').toBe('row')
    expect(mobile.columns, 'одна карточка в ряд на телефоне').toBe(1)
    expect(desktop.direction, 'десктопный предпросмотр — вертикальная карточка').toBe('column')
    expect(desktop.columns, 'три колонки на компьютере').toBe(3)
    expect(desktop.mediaTop).toBeLessThan(desktop.bodyTop)

    // Меняем черновик без сохранения: предпросмотр обязан обновиться сразу.
    await page.getByRole('tab', { name: 'Секции' }).click()
    await page.getByLabel('Карточки на телефоне').selectOption('compact')
    await page.getByRole('tab', { name: 'Предпросмотр' }).click()
    await expect(page.locator('.preview-viewport--mobile .event-card')).toHaveCount(3)

    mobile = await styles(page.locator('.preview-viewport--mobile'))
    expect(mobile.direction, 'компактная карточка вертикальная').toBe('column')
    expect(mobile.columns, 'компактная сетка — две колонки').toBe(2)

    // Черновик не сохранён: запрос PUT не должен уходить до нажатия «Сохранить».
    await expect(page.getByText('Есть несохранённые изменения.')).toBeVisible()
  })
})
