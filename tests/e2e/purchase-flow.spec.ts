import { expect, test } from '@playwright/test'
import { admin, assertSale, buy, decodePdf, evidence, fixture, latestSale, site, verify } from './helpers'

/*
 * Порядок тестов важен: на стенде одно продаваемое место. Мобильный сценарий
 * только бронирует место и отпускает его, а сценарий с оплатой покупает и
 * возвращает билет — после возврата место в продажу не возвращается. Поэтому
 * сначала идёт мобильный выбор, затем полная покупка. Отдельного mobile-проекта
 * в playwright.config нет: мобильный сценарий сам задаёт вьюпорт 390×844, и
 * повторный прогон по тому же единственному месту невозможен.
 */

test.describe('mobile purchase flow', () => {
  test.skip(!process.env.E2E_BASE_URL, 'E2E_BASE_URL not set: no disposable stand selected')
  test.use({ viewport: { width: 390, height: 844 } })
  test('@purchase buyer selects a seat and reaches checkout on mobile', async ({ page }, info) => {
    const url = process.env.E2E_BASE_URL!
    const f = fixture()
    await page.goto(`${url}/`)
    await page.evaluate(() => {
      localStorage.removeItem('nabilet_admin_token')
      localStorage.removeItem('nabilet_admin_user')
    })
    await page.getByRole('link', { name: `Открыть событие ${f.title}`, exact: true }).click()
    const seat = page.getByRole('button', { name: new RegExp(`ряд ${f.row}, место ${f.number},`) })
    await expect(seat).toHaveAttribute('aria-label', /свободно/)
    await seat.click()
    await expect(seat).toHaveAttribute('aria-pressed', 'true')
    await page.getByRole('button', { name: 'Далее', exact: true }).click()
    await expect(page.getByRole('heading', { name: /Оформление|Контакты/i })).toBeVisible()
    await info.attach('mobile-checkout', { body: await page.screenshot(), contentType: 'image/png' })
    // Отпускаем место: следующий сценарий должен увидеть его свободным.
    // На мобильной схеме выбранное место имеет pointer-events:none, поэтому
    // холд снимаем кнопкой «Убрать» в сводке выбранных мест.
    await page.getByRole('button', { name: /Изменить места/ }).click()
    const removeBtn = page.getByRole('button', { name: /^Убрать:/ })
    const released = page.waitForResponse((r) => r.request().method() === 'DELETE' && r.url().includes('/api/v1/cart/items/'))
    await removeBtn.click({ force: true })
    expect((await released).ok()).toBeTruthy()
    await expect(seat).toHaveAttribute('aria-label', /свободно/)
  })
})

test.describe('clean install → ticket → refund', () => {
  test.skip(!process.env.E2E_BASE_URL, 'E2E_BASE_URL not set: no disposable stand selected')
  test('@purchase buyer downloads a valid numbered ticket and refunds it', async ({ page, request }, info) => {
    const url = process.env.E2E_BASE_URL!
    const f = fixture()
    expect((await request.get('/install')).status()).toBe(404)
    expect((await request.get('/api/v1/health')).ok()).toBeTruthy()
    const headers = await admin(page, url)
    await buy(page, url, f)
    const before = site('snapshot')
    assertSale(before, f)
    const sale = latestSale(before)
    const download = page.waitForEvent('download')
    await page.getByRole('button', { name: 'Скачать PDF', exact: true }).click()
    const file = info.outputPath('ticket.pdf')
    await (await download).saveAs(file)
    const qr = await decodePdf(file, f, info)
    expect(qr).toBe(sale.tickets[0].qr_payload)
    await verify(request, url, headers, qr, f, true)
    expect(latestSale(site('snapshot')).tickets[0].used_at).toBeNull()
    const refund = await request.post(`/api/v1/admin/orders/${sale.order.public_id}/refund`, {
      headers, data: { reason: 'E2E возврат' },
    })
    expect(refund.ok()).toBeTruthy()
    await verify(request, url, headers, qr, f, false)
    const after = site('snapshot')
    const afterSale = latestSale(after)
    expect(afterSale.tickets[0].used_at).toBeNull()
    expect(afterSale.order.status).toBe('refunded')
    await evidence(info, 'purchase-before-refund', before)
    await evidence(info, 'purchase-after-refund', after)
  })
})
