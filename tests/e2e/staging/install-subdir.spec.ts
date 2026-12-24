import { expect, test } from '@playwright/test'
import { qaMeta, stagingUrl, uiAdmin } from './helpers'

/**
 * Отдельный тест установки в подкаталог (/nabilet/).
 *
 * Запускается на одноразовом CI-стенде, НЕ на постоянном staging:
 * QA_BASE_URL=https://127.0.0.1:8445/nabilet/ (см. staging-qa.yml, job
 * `install-subdir`). Проверяет, что базовый путь единообразен для HTML,
 * ассетов, API и SPA-роутера — главный риск при установке не в корень домена.
 */
test.describe('subdirectory install', () => {
  test.skip(!stagingUrl() || !stagingUrl().includes('/nabilet'), 'Требуется QA_BASE_URL с подкаталогом /nabilet/')

  test('[staging-subdir.install] @staging-subdir app, assets, API and admin work under /nabilet/', async ({ page, request }, info) => {
    const url = stagingUrl()
    qaMeta(info, {
      id: 'staging-subdir.install',
      url,
      expected: '<base href="/nabilet/">, ассеты и API из /nabilet/, витрина и админка работают',
    })

    const health = await request.get(`${url}/api/v1/health`)
    expect(health.ok(), `health: ${health.status()}`).toBeTruthy()
    expect((await health.json())).toMatchObject({ status: 'ok' })

    const installer = await request.get(`${url}/install`)
    expect(installer.status(), 'мастер закрыт после установки').toBe(404)

    const shell = await request.get(`${url}/`)
    expect(shell.ok()).toBeTruthy()
    const html = await shell.text()
    expect(html).toContain('<base href="/nabilet/"')
    expect(html).toMatch(/src="\.\/assets\/[^"]+\.js"/)
    expect(html).not.toContain('src="/assets/')

    const assetMatch = html.match(/src="(\.\/assets\/[^"]+\.js)"/)
    expect(assetMatch).toBeTruthy()
    const asset = await request.get(new URL(assetMatch![1], `${url}/`).toString())
    expect(asset.ok(), `ассет ${assetMatch![1]}: ${asset.status()}`).toBeTruthy()

    const manifest = await request.get(`${url}/manifest.webmanifest`)
    expect(manifest.ok(), `manifest: ${manifest.status()}`).toBeTruthy()
    const manifestJson = await manifest.json() as { start_url?: string; icons?: Array<{ src?: string }> }
    expect(manifestJson.start_url).toBe('/nabilet/')
    expect(manifestJson.icons?.[0]?.src?.startsWith('/nabilet/')).toBe(true)

    await page.goto(`${url}/`)
    await expect(page.locator('#app')).toBeVisible()
    await expect(page.locator('main, header, nav').first()).toBeVisible()

    await uiAdmin(page, url)
    await expect(page).toHaveURL(/\/nabilet\/admin/)
    await page.goto(`${url}/admin/events`)
    await expect(page.getByRole('heading', { name: /мероприятия/i }).first()).toBeVisible()
  })
})
