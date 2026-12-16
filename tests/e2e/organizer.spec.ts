import { expect, test } from '@playwright/test'
import { admin, assertSale, buy, decodePdf, evidence, fixture, site, verify } from './helpers'

test.describe('organizer flow', () => {
  test.skip(!process.env.E2E_BASE_URL, 'E2E_BASE_URL not set: no disposable stand selected')
  test('@organizer organizer creates event end-to-end and a buyer purchases a ticket', async ({ page, request }, info) => {
    const url = process.env.E2E_BASE_URL!
    const f = fixture()
    expect((await request.get('/install')).status()).toBe(404)
    expect((await request.get('/api/v1/health')).ok()).toBeTruthy()
    const headers = await admin(page, url)
    await buy(page, url, f)
    const before = site('snapshot')
    assertSale(before, f)
    const download = page.waitForEvent('download')
    await page.getByRole('button', { name: 'Скачать PDF', exact: true }).click()
    const file = info.outputPath('organizer-ticket.pdf')
    await (await download).saveAs(file)
    const qr = await decodePdf(file, f, info)
    expect(qr).toBe(before.tickets[0].qr_payload)
    await verify(request, url, headers, qr, f, true)
    const refund = await request.post(`/api/v1/admin/orders/${before.orders[0].public_id}/refund`, {
      headers, data: { reason: 'E2E возврат организатора' },
    })
    expect(refund.ok()).toBeTruthy()
    await evidence(info, 'organizer-after-refund', site('snapshot'))
  })
})