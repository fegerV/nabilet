import { expect, test } from '@playwright/test'
import { admin, assertSale, buy, decodePdf, evidence, fixture, site, verify } from './helpers'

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
    const download = page.waitForEvent('download')
    await page.getByRole('button', { name: 'Скачать PDF', exact: true }).click()
    const file = info.outputPath('ticket.pdf')
    await (await download).saveAs(file)
    const qr = await decodePdf(file, f, info)
    expect(qr).toBe(before.tickets[0].qr_payload)
    await verify(request, url, headers, qr, f, true)
    expect(site('snapshot').tickets[0].used_at).toBeNull()
    const refund = await request.post(`/api/v1/admin/orders/${before.orders[0].public_id}/refund`, {
      headers, data: { reason: 'E2E возврат' },
    })
    expect(refund.ok()).toBeTruthy()
    await verify(request, url, headers, qr, f, false)
    const after = site('snapshot')
    expect(after.tickets[0].used_at).toBeNull()
    expect(after.orders[0].status).toBe('refunded')
    await evidence(info, 'purchase-before-refund', before)
    await evidence(info, 'purchase-after-refund', after)
  })
})
