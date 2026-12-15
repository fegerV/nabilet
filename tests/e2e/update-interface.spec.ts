import { expect, test } from '@playwright/test'
import { readFile } from 'node:fs/promises'
import { resolve, sep } from 'node:path'

// UI contract only: intercepted API responses are not proof of a real ZIP upgrade.
test.describe('update interface contract', () => {
  test.skip(!process.env.E2E_BASE_URL, 'Requires an explicitly selected disposable UI server')
  test('confirmation, restored progress and feed failure on desktop and mobile', async ({ page }) => {
    test.setTimeout(30_000)
    // Optional static fixture transport for runners where browser loopback is blocked.
    if (process.env.E2E_STATIC_DIST) {
      const root = resolve(process.env.E2E_STATIC_DIST)
      await page.route('**/*', async route => {
        const path = new URL(route.request().url()).pathname
        const file = resolve(root, path.startsWith('/assets/') ? path.slice(1) : 'index.html')
        if (!file.startsWith(root + sep)) throw new Error('Invalid fixture path')
        await route.fulfill({ body: await readFile(file), contentType: file.endsWith('.js') ? 'application/javascript' : file.endsWith('.css') ? 'text/css' : 'text/html' })
      })
    }
    let running = false
    let unavailable = false
    await page.addInitScript(() => {
      localStorage.setItem('nabilet_admin_token', 'ui-fixture-only')
      localStorage.setItem('nabilet_admin_user', JSON.stringify({ id: 'ui-admin', email: 'admin@example.test', roles: ['admin'] }))
    })
    await page.route('**/api/v1/**', async route => {
      const path = new URL(route.request().url()).pathname
      let data: unknown = null
      if (path.endsWith('/update/check')) data = {
        current_version: '1.17.6', feed_configured: true, executor_ready: true,
        check_status: unavailable ? 'error' : 'available',
        reason: unavailable ? 'Invalid signature' : null,
        available: unavailable ? null : { version: '1.18.0', channel: 'stable', released_at: '2026-12-08T00:00:00Z', size_bytes: 1000, changelog: 'Изменения 1.18.0', from_versions: ['1.17.6', '1.17.7'] },
      }
      if (path.endsWith('/update/status')) data = { status: running ? 'preparing' : 'idle', step: 'download', update_id: running ? 1 : null }
      if (path.endsWith('/update/history')) data = []
      if (path.endsWith('/update/start')) {
        expect(route.request().postDataJSON()).toMatchObject({ version: '1.18.0', source: 'feed', confirm_phrase: 'UPDATE' })
        running = true
        data = { update_id: 1, status: 'preparing', message: 'Queued' }
      }
      await route.fulfill({ json: { data } })
    })
    await page.goto('/admin/updates')
    await page.getByRole('button', { name: 'Обновить сейчас', exact: true }).click()
    await expect(page.getByText('Для подтверждения введите UPDATE')).toHaveCount(0)
    await page.getByRole('button', { name: 'Обновить', exact: true }).click()
    await page.reload()
    await expect(page.getByText('Подготовка обновления: скачивание архива')).toBeVisible()
    await page.screenshot({ path: 'outputs/update-agent-review/updates-desktop.png', fullPage: true })
    await page.setViewportSize({ width: 390, height: 844 })
    await page.screenshot({ path: 'outputs/update-agent-review/updates-mobile.png', fullPage: true })
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
    running = false
    unavailable = true
    await page.reload()
    await expect(page.getByText('Invalid signature')).toBeVisible()
    await expect(page.getByText('Актуальная версия', { exact: true })).toHaveCount(0)
    await expect(page.getByRole('button', { name: 'Обновить сейчас', exact: true })).toBeDisabled()
  })
})
