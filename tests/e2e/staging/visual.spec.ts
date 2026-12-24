import { expect, test, type Page, type TestInfo } from '@playwright/test'
import { mkdirSync, writeFileSync } from 'node:fs'
import path from 'node:path'
import { apiAdmin, createTestOrganization, qaMeta, seedPublishedEvent, seedVenueWithSchema, stagingUrl, uiAdmin } from './helpers'

/**
 * visual — скриншоты интерфейса на desktop (1440×900) и mobile (390×844)
 * уже установленного staging. Сравнения с эталоном нет: задача — зафиксировать
 * фактический вид витрины и админки и приложить файлы к QA-отчёту.
 */
const VIEWPORTS = {
  desktop: { width: 1440, height: 900 },
  mobile: { width: 390, height: 844 },
} as const

interface Shot {
  id: string
  url: string
  viewport: string
  file: string
  commit: string
  ok: boolean
}

const shots: Shot[] = []

async function capture(page: Page, info: TestInfo, id: string, viewport: keyof typeof VIEWPORTS): Promise<void> {
  await page.setViewportSize(VIEWPORTS[viewport])
  const file = path.join('qa-visual', `${id}-${viewport}.png`)
  mkdirSync(path.dirname(file), { recursive: true })
  await page.screenshot({ path: file, fullPage: false })
  await info.attach('screenshot', { path: file, contentType: 'image/png' })
  shots.push({
    id,
    url: page.url(),
    viewport,
    file,
    commit: process.env.QA_COMMIT_SHA || '',
    ok: true,
  })
}

test.describe('staging visual', () => {
  test.skip(!stagingUrl(), 'QA_BASE_URL / STAGING_URL не заданы')

  test('[staging-visual.capture] @staging-visual storefront and admin screenshots on desktop and mobile', async ({ page, request }, info) => {
    const url = stagingUrl()
    qaMeta(info, {
      id: 'staging-visual.capture',
      url: `${url}/`,
      expected: 'получены скриншоты витрины и админки на desktop 1440×900 и mobile 390×844',
    })

    const stamp = `${Date.now()}`
    const headers = await apiAdmin(request, url)
    const org = await createTestOrganization(request, headers, stamp, url)
    const venue = await seedVenueWithSchema(request, headers, org.id, `QA Visual ${stamp}`, url)
    const event = await seedPublishedEvent(request, headers, org.id, venue, stamp, url)

    await page.goto(`${url}/`)
    await expect(page.locator('#app')).toBeVisible()
    await capture(page, info, 'storefront-home', 'desktop')
    await capture(page, info, 'storefront-home', 'mobile')

    await page.goto(`${url}/event/${event.slug}`)
    await expect(page.locator('#app')).toBeVisible()
    await capture(page, info, 'storefront-event', 'desktop')
    await capture(page, info, 'storefront-event', 'mobile')

    await page.goto(`${url}/admin/login`)
    await expect(page.locator('#app')).toBeVisible()
    await capture(page, info, 'admin-login', 'desktop')
    await capture(page, info, 'admin-login', 'mobile')

    await uiAdmin(page, url)
    await page.goto(`${url}/admin/events`)
    await expect(page.locator('#app')).toBeVisible()
    await capture(page, info, 'admin-events', 'desktop')
    await capture(page, info, 'admin-events', 'mobile')

    await page.goto(`${url}/admin/qa`)
    await expect(page.locator('#app')).toBeVisible()
    await capture(page, info, 'admin-qa', 'desktop')
    await capture(page, info, 'admin-qa', 'mobile')

    mkdirSync('qa-visual', { recursive: true })
    writeFileSync('qa-visual/visual-manifest.json', JSON.stringify({
      generated_at: new Date().toISOString(),
      commit: process.env.QA_COMMIT_SHA || '',
      base_url: url,
      shots,
    }, null, 2) + '\n', 'utf8')
    info.attach('visual-manifest', { path: 'qa-visual/visual-manifest.json', contentType: 'application/json' })
  })
})
