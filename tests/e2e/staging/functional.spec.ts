import { expect, test } from '@playwright/test'
import {
  apiAdmin,
  createTestOrganization,
  qaMeta,
  seedPublishedEvent,
  seedVenueWithSchema,
  stagingUrl,
  uiAdmin,
} from './helpers'

/**
 * functional — авторизованные сценарии админки и публичной витрины
 * на уже установленном staging, на отдельной тестовой организации и
 * синтетических данных. Реальные платежи не выполняются: место бронируется
 * и сразу отпускается по API.
 */
test.describe('staging functional', () => {
  test.skip(!stagingUrl(), 'QA_BASE_URL / STAGING_URL не заданы')

  test('[staging-functional.admin-setup] @staging-functional admin creates synthetic org, venue, event and launches sales', async ({ page, request }, info) => {
    const url = stagingUrl()
    const stamp = `${Date.now()}`
    qaMeta(info, {
      id: 'staging-functional.admin-setup',
      url: `${url}/admin/events`,
      expected: 'в отдельной тестовой организации созданы площадка, схема, событие и запущены продажи',
    })

    const headers = await apiAdmin(request, url)
    const org = await createTestOrganization(request, headers, stamp, url)
    const venue = await seedVenueWithSchema(request, headers, org.id, `QA Площадка ${stamp}`, url)
    const event = await seedPublishedEvent(request, headers, org.id, venue, stamp, url)

    info.attach('synthetic-data', {
      body: JSON.stringify({ org: { name: org.name, public_id: org.public_id }, event: { id: event.id, title: event.title, slug: event.slug } }),
      contentType: 'application/json',
    })

    await uiAdmin(page, url)
    await page.goto(`${url}/admin/events`)
    await expect(page.getByRole('heading', { name: /мероприятия/i }).first()).toBeVisible()
    await expect(page.getByText(event.title, { exact: true }).first()).toBeVisible({ timeout: 20_000 })

    await page.goto(`${url}/admin/events/${event.id}`)
    await expect(page.getByRole('heading', { name: /редактирование|мероприятие/i }).first()).toBeVisible()

    await page.goto(`${url}/admin/orders`)
    await expect(page.getByRole('heading', { name: /заказы/i }).first()).toBeVisible()

    await page.goto(`${url}/admin/qa`)
    await expect(page.locator('#app')).toBeVisible()

    const qaReport = await request.get(`${url}/api/v1/admin/qa/report`, { headers })
    expect(qaReport.ok(), `GET /admin/qa/report: ${qaReport.status()}`).toBeTruthy()
    const report = await qaReport.json() as { version?: { version?: string }; commit_sha?: string }
    expect(report.version?.version ?? report.commit_sha).toBeTruthy()
  })

  test('[staging-functional.storefront] @staging-functional public storefront renders synthetic event and holds a seat', async ({ page, request }, info) => {
    const url = stagingUrl()
    const stamp = `${Date.now()}`
    qaMeta(info, {
      id: 'staging-functional.storefront',
      url: `${url}/`,
      expected: 'синтетическое событие видно гостю, схема зала и бронь места работают, бронь отпускается',
    })

    const headers = await apiAdmin(request, url)
    const org = await createTestOrganization(request, headers, stamp, url)
    const venue = await seedVenueWithSchema(request, headers, org.id, `QA Витрина ${stamp}`, url)
    const event = await seedPublishedEvent(request, headers, org.id, venue, stamp, url)

    await page.goto(`${url}/`)
    await expect(page.getByRole('link', { name: `Открыть событие ${event.title}`, exact: true })).toBeVisible({ timeout: 20_000 })
    await page.getByRole('link', { name: `Открыть событие ${event.title}`, exact: true }).click()

    const seat = page.getByRole('button', { name: /ряд 1, место 1,/ })
    await expect(seat).toHaveAttribute('aria-label', /свободно/)
    const hold = page.waitForResponse((r) => r.request().method() === 'POST' && r.url().includes('/api/v1/cart/items'))
    await seat.click()
    await expect(seat).toHaveAttribute('aria-pressed', 'true')
    const holdJson = await (await hold).json() as { data?: { id?: number } }
    const cartItemId = Number(holdJson.data?.id ?? 0)
    expect(cartItemId).toBeGreaterThan(0)

    const cartToken = await page.evaluate(() => localStorage.getItem('nabilet_cart_token'))
    const released = await page.request.delete(`${url}/api/v1/cart/items/${cartItemId}`, {
      headers: { ...(cartToken ? { 'X-Cart-Token': cartToken } : {}) },
      data: { session_id: String(event.sessionId) },
    })
    expect(released.ok(), `отпуск брони: ${released.status()}`).toBeTruthy()
  })

  test('[staging-functional.frontend-errors] @staging-functional frontend error capture sanitizes secrets and personal data', async ({ page, request }, info) => {
    const url = stagingUrl()
    const stamp = `qa-probe-${Date.now()}`
    qaMeta(info, {
      id: 'staging-functional.frontend-errors',
      url: `${url}/admin/qa`,
      expected: 'window.onerror, unhandledrejection и HTTP-ошибки попадают в QA-журнал без секретов и персональных данных',
    })

    const headers = await apiAdmin(request, url)
    await uiAdmin(page, url)

    // window.onerror + unhandledrejection с секретом и персональными данными.
    await page.evaluate((marker) => {
      window.dispatchEvent(new ErrorEvent('error', {
        message: `${marker} password=topsecret123 user@example.test +7 (999) 123-45-67 Bearer abcdefghijklmnop`,
        filename: `${window.location.origin}/assets/app.js?token=never-send-me`,
        lineno: 42,
      }))
      const rejection = new Event('unhandledrejection') as Event & { reason?: unknown }
      rejection.reason = new Error(`${marker} rejection token=s3cr3tvalue`)
      window.dispatchEvent(rejection)
    }, stamp)

    // Настоящая HTTP-ошибка через api.ts: несуществующее мероприятие в админке.
    await page.goto(`${url}/admin/events/999999999991`)
    const beacon = page.waitForResponse((r) => r.url().includes('/qa/frontend-errors')).catch(() => null)
    await page.evaluate(() => {
      window.dispatchEvent(new ErrorEvent('error', { message: 'qa-http-probe password=topsecret123' }))
    })
    await beacon

    const readEntries = async (): Promise<Array<{ message?: string; type?: string; status?: number }>> => {
      const res = await request.get(`${url}/api/v1/admin/qa/frontend-errors?limit=200`, { headers })
      expect(res.ok()).toBeTruthy()
      const body = await res.json() as { data?: Array<{ message?: string; type?: string; status?: number }> }
      return body.data ?? []
    }
    await expect.poll(async () => (await readEntries()).filter((e) => (e.message ?? '').includes(stamp)).length, { timeout: 20_000 })
      .toBeGreaterThanOrEqual(2)
    await expect.poll(async () => (await readEntries()).filter((e) => e.type === 'http' && e.status === 404).length, { timeout: 20_000 })
      .toBeGreaterThanOrEqual(1)

    const all = JSON.stringify(await (await request.get(`${url}/api/v1/admin/qa/frontend-errors?limit=200`, { headers })).json())
    expect(all).not.toContain('topsecret123')
    expect(all).not.toContain('s3cr3tvalue')
    expect(all).not.toContain('user@example.test')
    expect(all).not.toContain('never-send-me')
    expect(all).not.toContain('abcdefghijklmnop')
    expect(all).toContain('[redacted]')
    expect(all).toContain('[email]')
  })
})
