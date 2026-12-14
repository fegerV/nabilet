import { expect, test } from '@playwright/test'
import { createHash } from 'node:crypto'
import { readFileSync, writeFileSync } from 'node:fs'
import { execFileSync } from 'node:child_process'
import { admin, assertSale, buy, decodePdf, evidence, fixture, site, verify } from './helpers'

test.describe('previous release → backup → update-safe upgrade', () => {
  test.skip(!process.env.E2E_BASE_URL, 'E2E_BASE_URL not set: no disposable stand selected')
  test('@upgrade preserves sold tickets through the normal updater', async ({ page, request }, info) => {
    test.setTimeout(600_000)
    const url = process.env.E2E_UPGRADE_URL
    const root = process.env.E2E_UPGRADE_ROOT
    const archive = process.env.E2E_ARCHIVE
    if (!url || !root || !archive || !process.env.E2E_PREVIOUS_RELEASE) throw new Error('Missing upgrade stand, previous release or update-safe ZIP')
    const f = fixture(true)
    const healthBefore = await (await request.get(`${url}/api/v1/health`)).json()
    expect(healthBefore.version).toBe(process.env.E2E_PREVIOUS_RELEASE)
    const headers = await admin(page, url)
    await buy(page, url, f)
    const before = site('snapshot', true)
    assertSale(before, f)
    // Previous release has no buyer PDF button; use its existing authorized download.
    const pdf = await request.get(`${url}/api/v1/tickets/${before.tickets[0].id}/pdf`, { headers })
    expect(pdf.status()).toBe(200)
    const file = info.outputPath('previous-ticket.pdf')
    writeFileSync(file, await pdf.body())
    const qr = await decodePdf(file, f, info)
    expect(qr).toBe(before.tickets[0].qr_payload)
    await verify(request, url, headers, qr, f, true)
    // The previous release issues the ticket and sends its email inside the
    // confirmation request, so the update-start backup can snapshot the DB in
    // the same second. Let the sale settle before the updater dumps the DB;
    // otherwise mysqldump sees the order but not the just-created ticket.
    await new Promise((resolve) => setTimeout(resolve, 1500))
    const bytes = readFileSync(archive)
    const checksum = createHash('sha256').update(bytes).digest('hex')
    const upload = await request.post(`${url}/api/v1/admin/system/update/upload`, {
      headers, multipart: { checksum, file: { name: 'update.zip', mimeType: 'application/zip', buffer: bytes } },
    })
    expect(upload.ok()).toBeTruthy()
    const uploaded = (await upload.json()).data
    const start = await request.post(`${url}/api/v1/admin/system/update/start`, {
      headers, data: { source: 'upload', file: uploaded.file, checksum, version: process.env.E2E_CURRENT_VERSION, confirm_phrase: 'UPDATE' },
    })
    expect(start.status()).toBe(202)
    execFileSync('php', ['artisan', 'queue:work', '--stop-when-empty', '--tries=1', '--timeout=180'], { cwd: root, timeout: 240_000 })
    let status = site('update-status', true)
    const backup = site('backup', true)
    expect(backup.update_id).toBe(status.id)
    expect(backup.size).toBeGreaterThan(0)
    await evidence(info, 'full-backup', backup)
    for (let i = 0; i < 12 && status.status !== 'done'; i++) {
      execFileSync('php', ['artisan', 'nabilet:update:tick'], { cwd: root, timeout: 120_000 })
      status = site('update-status', true)
      expect(['failed', 'failed_after_swap', 'cancelled', 'rolled_back'], JSON.stringify(status)).not.toContain(status.status)
    }
    expect(status.status).toBe('done')
    expect(status.artifact_sha256).toBe(checksum)
    const after = site('snapshot', true)
    expect(after).toEqual(before)
    const health = await request.get(`${url}/api/v1/health`)
    expect(health.ok()).toBeTruthy()
    expect((await health.json()).version).toBe(process.env.E2E_CURRENT_VERSION)
    await page.goto(`${url}/`)
    await expect(page.getByText(f.title, { exact: true }).first()).toBeVisible()
    await admin(page, url)
    await page.goto(`${url}/admin/orders`)
    await expect(page.getByRole('heading', { name: 'Заказы', exact: true })).toBeVisible()
    await expect(page.locator('input[type=password]')).toHaveCount(0)
    expect((await request.get(`${url}/api/v1/orders`, { headers })).ok()).toBeTruthy()
    await verify(request, url, headers, qr, f, true)
    await evidence(info, 'upgrade-before', before)
    await evidence(info, 'upgrade-after', after)
    await evidence(info, 'update-result', status)
  })
})
