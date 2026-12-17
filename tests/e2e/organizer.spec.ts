import { expect, test, type APIRequestContext, type Browser } from '@playwright/test'
import { admin, buy, decodePdf, evidence, site, verify } from './helpers'

/**
 * Подготовка площадки для UI-сценария организатора.
 *
 * Мероприятие, сеанс, цены, макет билета, публикация и запуск продаж создаются
 * только через интерфейс. Площадке нужна опубликованная схема зала, иначе
 * сеанс не из чего собрать; её готовим через API теми же админскими
 * маршрутами, что использует конструктор зала.
 */
async function seedVenueWithSchema(
  request: APIRequestContext,
  url: string,
  headers: Record<string, string>,
  name: string,
): Promise<void> {
  const venueRes = await request.post(`${url}/api/v1/venues`, {
    headers,
    data: { name, city: 'Сургут' },
  })
  expect(venueRes.ok(), `POST /venues: ${venueRes.status()} ${await venueRes.text()}`).toBeTruthy()
  const venueJson = await venueRes.json()
  const hallPublicId = String(venueJson.hall?.public_id ?? '')
  expect(hallPublicId).not.toBe('')

  const payload = {
    canvas: { width: 900, height: 520 },
    sectors: [{
      name: 'Партер',
      priceMinor: 150000,
      seats: [
        { id: 'seat-1', row: 1, number: 1, x: 40, y: 40 },
        { id: 'seat-2', row: 1, number: 2, x: 70, y: 40 },
        { id: 'seat-3', row: 1, number: 3, x: 100, y: 40 },
        { id: 'seat-4', row: 1, number: 4, x: 130, y: 40 },
      ],
    }],
  }

  const draftRes = await request.post(`${url}/api/v1/halls/${hallPublicId}/schema-versions/draft`, {
    headers,
    data: { payload },
  })
  expect(draftRes.ok(), `POST draft: ${draftRes.status()} ${await draftRes.text()}`).toBeTruthy()
  const versionId = Number((await draftRes.json()).data?.id)
  expect(versionId).toBeGreaterThan(0)

  const publishRes = await request.post(`${url}/api/v1/halls/${hallPublicId}/schema-versions/${versionId}/publish`, {
    headers,
    data: { base_revision: 1 },
  })
  expect(publishRes.ok(), `POST publish: ${publishRes.status()} ${await publishRes.text()}`).toBeTruthy()
}

test.describe('organizer flow', () => {
  test.skip(!process.env.E2E_BASE_URL, 'E2E_BASE_URL not set: no disposable stand selected')
  test('@organizer organizer creates event, session, prices, ticket, publishes and launches sales through the UI', async ({ page, request, browser }, info) => {
    const url = process.env.E2E_BASE_URL!
    expect((await request.get('/install')).status()).toBe(404)
    expect((await request.get('/api/v1/health')).ok()).toBeTruthy()

    const headers = await admin(page, url)
    const stamp = Date.now()
    const venueName = `E2E Площадка ${stamp}`
    const title = `E2E Создание ${stamp}`
    const slug = `e2e-organizer-${stamp}`
    const startsDate = new Date(Date.now() + 30 * 86_400_000).toISOString().slice(0, 10)

    await seedVenueWithSchema(request, url, headers, venueName)

    // Шаг 1: минимальные данные создают серверный черновик и постоянный URL.
    await page.goto(`${url}/admin/events`)
    await page.getByRole('button', { name: 'Новое мероприятие', exact: true }).click()
    await expect(page).toHaveURL(/\/admin\/events\/new$/)
    await page.getByLabel(/^Название/).fill(title)
    await page.getByLabel(/^Slug \(URL\)/).fill(slug)
    const createDraftPromise = page.waitForResponse(
      (r) => r.request().method() === 'POST' && new URL(r.url()).pathname === '/api/v1/events',
    )
    await page.getByRole('button', { name: 'Далее', exact: true }).click()
    const createDraftResponse = await createDraftPromise
    expect(createDraftResponse.status()).toBe(201)
    const createdDraft = (await createDraftResponse.json()).data as {
      id: number
      primary_session_id: number | null
    }
    const eventId = Number(createdDraft.id)
    expect(eventId).toBeGreaterThan(0)
    expect(createdDraft.primary_session_id == null).toBeTruthy()
    await expect(page).toHaveURL(new RegExp(`/admin/events/${eventId}\\?.*step=2`))

    // Восстановление после F5: мероприятие и шаг не теряются.
    await page.reload()
    await expect(page.getByRole('heading', { name: 'Шаг 2 — Площадка и сеанс', exact: true })).toBeVisible()

    // Шаг 2: площадка и автоматический основной сеанс.
    const venueSelect = page.getByLabel('Площадка', { exact: true })
    await expect.poll(async () => await venueSelect.locator('option').count()).toBeGreaterThan(1)
    await venueSelect.selectOption({ label: venueName })
    const hallSelect = page.getByLabel('Зал', { exact: true })
    await expect.poll(async () => await hallSelect.locator('option').count()).toBeGreaterThan(1)
    await hallSelect.selectOption({ index: 1 })
    await page.getByLabel(/^Дата/).fill(startsDate)
    const sessionResponsePromise = page.waitForResponse(
      (r) => r.request().method() === 'PATCH' && new URL(r.url()).pathname === `/api/v1/events/${eventId}`,
    )
    await page.getByRole('button', { name: 'Создать сеанс и перейти к ценам', exact: true }).click()
    const sessionResponse = await sessionResponsePromise
    expect(sessionResponse.ok()).toBeTruthy()
    const createdSession = (await sessionResponse.json()).data as { primary_session_id: number }
    const sessionId = Number(createdSession.primary_session_id)
    expect(sessionId).toBeGreaterThan(0)

    // Шаг 3: цены на ряды сеанса.
    await expect(page.getByRole('heading', { name: 'Шаг 3 — Цены', exact: true })).toBeVisible()
    const priceInput = page.getByLabel('Новая цена, ₽').first()
    await expect(priceInput).toBeVisible()
    await priceInput.fill('1500')
    const pricesResponsePromise = page.waitForResponse(
      (r) => r.request().method() === 'PATCH' && /\/api\/v1\/inventory\/sessions\/\d+\/prices$/.test(new URL(r.url()).pathname),
    )
    await page.getByRole('button', { name: /^Применить \(1\)$/ }).click()
    const pricesResponse = await pricesResponsePromise
    expect(pricesResponse.ok()).toBeTruthy()
    await expect(page.getByText(/Обновлено:/)).toBeVisible()
    await page.getByRole('button', { name: 'Далее к билету', exact: true }).click()

    // Шаг 4: макет билета.
    await expect(page.getByRole('heading', { name: 'Шаг 4 — Билет', exact: true })).toBeVisible()
    const templateSelect = page.getByLabel('Макет', { exact: true })
    await expect(templateSelect).toBeEnabled()
    await expect.poll(async () => await templateSelect.locator('option').count()).toBeGreaterThan(1)
    await templateSelect.selectOption({ index: 1 })
    const templateValue = await templateSelect.inputValue()
    expect(templateValue).not.toBe('')
    const saveResponsePromise = page.waitForResponse(
      (r) => r.request().method() === 'PATCH' && new URL(r.url()).pathname === `/api/v1/events/${eventId}`,
    )
    await page.getByRole('button', { name: 'Сохранить', exact: true }).click()
    expect((await saveResponsePromise).ok()).toBeTruthy()
    await page.getByRole('button', { name: 'Далее к публикации', exact: true }).click()

    // Шаг 5: публикация анонса.
    await expect(page.getByRole('heading', { name: 'Шаг 5 — Публикация', exact: true })).toBeVisible()
    const publishResponsePromise = page.waitForResponse(
      (r) => r.request().method() === 'POST' && new URL(r.url()).pathname === `/api/v1/events/${eventId}/publish`,
    )
    await page.getByRole('button', { name: 'Опубликовать анонс', exact: true }).click()
    expect((await publishResponsePromise).ok()).toBeTruthy()

    // Проверка готовности и запуск продаж.
    const readinessResponsePromise = page.waitForResponse(
      (r) => r.request().method() === 'GET' && new URL(r.url()).pathname === `/api/v1/events/${eventId}/sales-readiness`,
    )
    await page.getByRole('button', { name: 'Проверить готовность', exact: true }).click()
    const readinessResponse = await readinessResponsePromise
    expect(readinessResponse.ok()).toBeTruthy()
    expect((await readinessResponse.json()).data.ready).toBe(true)
    await expect(page.getByText('✓ Есть продаваемый инвентарь')).toBeVisible()
    const launchResponsePromise = page.waitForResponse(
      (r) => r.request().method() === 'POST' && new URL(r.url()).pathname === `/api/v1/events/${eventId}/sales/launch`,
    )
    await page.getByRole('button', { name: 'Запустить продажи', exact: true }).click()
    expect((await launchResponsePromise).ok()).toBeTruthy()
    await expect(page.getByText('Продажи запущены.')).toBeVisible()

    // Проверяем сохранённое состояние через API и витрину.
    const eventRes = await request.get(`${url}/api/v1/events/${eventId}`, { headers })
    expect(eventRes.ok()).toBeTruthy()
    const eventData = (await eventRes.json()).data
    expect(eventData.status).toBe('published')
    expect(eventData.published_at).toBeTruthy()
    expect(Number(eventData.ticket_template_id)).toBe(Number(templateValue))

    const sessionRes = await request.get(`${url}/api/v1/sessions/${sessionId}`, { headers })
    expect(sessionRes.ok()).toBeTruthy()
    const sessionData = (await sessionRes.json()).data
    expect(sessionData.status).toBe('on_sale')
    expect(sessionData.sales_start_at).toBeTruthy()

    const inventoryRes = await request.get(`${url}/api/v1/inventory?session_id=${sessionId}&per_page=100`, { headers })
    expect(inventoryRes.ok()).toBeTruthy()
    const inventoryBody = await inventoryRes.json()
    const items = Array.isArray(inventoryBody.data) ? inventoryBody.data : inventoryBody.data?.data ?? []
    expect(items).toHaveLength(4)
    for (const item of items) {
      expect(Number(item.price_amount)).toBe(150000)
    }

    await page.goto(`${url}/`)
    await expect(page.getByRole('link', { name: `Открыть событие ${title}`, exact: true })).toBeVisible()

    // Отдельный браузерный контекст покупателя: покупка не должна зависеть
    // от админской сессии, под которой прошёл мастер.
    const buyerContext = await browser.newContext()
    const buyerPage = await buyerContext.newPage()
    const buyerFixture = {
      event: eventId,
      title,
      slug,
      session: sessionId,
      starts_at: String(sessionData.starts_at).replace('T', ' '),
      timezone: 'UTC',
      venue: 0,
      seat: 0,
      row: 1,
      number: 1,
      inventory: 0,
      price: 150000,
    }
    await buy(buyerPage, url, buyerFixture as any)

    const before = site('snapshot')
    expect(before.orders).toHaveLength(1)
    expect(before.tickets).toHaveLength(1)
    expect(before.orders[0].status).toBe('paid')
    expect(Number(before.orders[0].total_amount)).toBe(150000)
    expect(Number(before.tickets[0].seat_id)).toBeGreaterThan(0)

    const download = buyerPage.waitForEvent('download')
    await buyerPage.getByRole('button', { name: 'Скачать PDF', exact: true }).click()
    const ticketFile = info.outputPath('organizer-ticket.pdf')
    await (await download).saveAs(ticketFile)
    const qr = await decodePdf(ticketFile, buyerFixture as any, info)
    expect(qr).toBe(before.tickets[0].qr_payload)
    await verify(request, url, headers, qr, buyerFixture as any, true)

    const refund = await request.post(`/api/v1/admin/orders/${before.orders[0].public_id}/refund`, {
      headers,
      data: { reason: 'E2E возврат' },
    })
    expect(refund.ok()).toBeTruthy()
    await verify(request, url, headers, qr, buyerFixture as any, false)

    await buyerContext.close()

    await evidence(info, 'organizer-created-event', { event: eventData, session: sessionData, inventory: items })
  })
})
