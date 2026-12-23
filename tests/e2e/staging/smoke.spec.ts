import { expect, test } from '@playwright/test'
import { qaMeta, stagingUrl, uiAdmin } from './helpers'

/**
 * smoke — быстрые безопасные проверки уже установленного staging.
 * Никаких записей в БД, никаких обновлений, миграций или переустановки.
 */
test.describe('staging smoke', () => {
  test.skip(!stagingUrl(), 'QA_BASE_URL / STAGING_URL не заданы')

  test('[staging-smoke.api] @staging-smoke health, storefront, security and installer closure', async ({ request }, info) => {
    const url = stagingUrl()
    qaMeta(info, {
      id: 'staging-smoke.api',
      url: `${url}/api/v1/health`,
      expected: 'health=ok, витрина JSON, установщик закрыт, системные файлы недоступны',
    })

    const health = await request.get(`${url}/api/v1/health`)
    expect(health.ok(), `health: ${health.status()}`).toBeTruthy()
    const body = await health.json() as { status?: string; version?: string; commit?: string }
    expect(body.status).toBe('ok')
    expect(body.version).toMatch(/^\d+\.\d+\.\d+/)
    expect(body.commit).toMatch(/^[a-f0-9]{7,40}$/)
    info.attach('health', { body: JSON.stringify(body), contentType: 'application/json' })

    const storefront = await request.get(`${url}/api/v1/storefront`)
    expect(storefront.ok(), `storefront: ${storefront.status()}`).toBeTruthy()
    expect((await storefront.json())).toBeTruthy()

    const installer = await request.get(`${url}/install`)
    expect(installer.status(), 'мастер установки должен быть закрыт').toBe(404)

    for (const path of ['/.env.example', '/vendor/autoload.php', '/config/nabilet.php']) {
      const res = await request.get(`${url}${path}`)
      expect(res.status(), `${path} не должен отдаваться`).toBeGreaterThanOrEqual(403)
    }
  })

  test('[staging-smoke.ui] @staging-smoke public storefront and admin login', async ({ page }, info) => {
    const url = stagingUrl()
    qaMeta(info, {
      id: 'staging-smoke.ui',
      url: `${url}/`,
      expected: 'витрина отрисовывается, админ входит в панель без ошибок',
    })

    const home = await page.goto(`${url}/`)
    expect(home?.ok(), `GET /: ${home?.status()}`).toBeTruthy()
    await expect(page.locator('#app')).toBeVisible()
    await expect(page.locator('main, header, nav').first()).toBeVisible()

    await uiAdmin(page, url)
    await expect(page).toHaveURL(/\/admin/)
    await expect(page.locator('input[type=password]')).toHaveCount(0)
  })
})
