import { expect, test } from '@playwright/test'

/**
 * Сценарий 1 из docs/PLAYWRIGHT-E2E-PLAN.md — полный цикл покупки.
 *
 * НЕ входит в обычный CI-прогон: требует подготовленного стенда с чистой БД и
 * проверенных селекторов карты мест/кассы. Включается явно:
 *
 *   E2E_BASE_URL=http://127.0.0.1:8099 E2E_FULL_FLOW=1 \
 *   E2E_ADMIN_EMAIL=admin@nabilet.local E2E_ADMIN_PASSWORD=admin123 \
 *   npx playwright test tests/e2e/purchase-flow.spec.ts
 *
 * Рабочая БД и реальные платёжные ключи никогда не используются.
 */
test.describe('clean install → ticket → refund', () => {
  test.skip(!process.env.E2E_BASE_URL || process.env.E2E_FULL_FLOW !== '1', 'Нужен явный E2E_FULL_FLOW=1 и изолированный стенд')

  test('administrator publishes a hall, buyer purchases and refunds a ticket', async ({ page, request }) => {
    const adminEmail = process.env.E2E_ADMIN_EMAIL || 'admin@nabilet.local'
    const adminPassword = process.env.E2E_ADMIN_PASSWORD || 'admin123'

    // 1. Чистая установка: health и закрытый мастер. После install.lock
    // маршруты инсталлятора удаляются, поэтому корректный ответ — 404, не 403.
    const health = await request.get('/api/v1/health')
    expect(health.ok()).toBeTruthy()
    expect((await request.get('/install')).status()).toBe(404)

    // 2. Вход администратора.
    await page.goto('/admin/login')
    await page.getByLabel('Email').fill(adminEmail)
    await page.locator('input[type=password]').first().fill(adminPassword)
    await page.getByRole('button', { name: /войти/i }).click()
    await expect(page).toHaveURL(/\/admin/)

    // 3. Площадка: кнопка и.submit-кнопка в модалке сверены с разметкой
    // AdminVenuesPage.vue. Зал создаётся вместе с площадкой.
    await page.goto('/admin/venues')
    await page.getByRole('button', { name: /новая площадка/i }).click()
    await page.getByLabel('Название').fill('E2E Площадка')
    await page.getByRole('button', { name: /^создать$/i }).click()
    await expect(page.getByText('E2E Площадка')).toBeVisible()

    // 4–6. Схема зала импортируется в конструкторе (клик по строке зала),
    // а не кнопкой «Импорт с Яндекс.Афиши» — тот путь требует внешней сети.
    await page.goto('/admin/halls')
    await page.getByText('Основной зал').first().click()
    await page.getByRole('button', { name: /^импорт$/i }).click()
    await page.locator('input[type=file][accept*="json"]').setInputFiles('tests/Fixtures/hallplans/surgu.json')
    await expect(page.getByText(/схема импортирована/i)).toBeVisible()
    await page.getByRole('button', { name: /^опубликовать$/i }).click()
    await expect(page.getByText(/опубликована/i)).toBeVisible()

    // 7. Мероприятие и сеанс: метки сверены с AdminEventFormPage.vue.
    await page.goto('/admin/events/create')
    await page.getByLabel('Название *').fill('E2E Концерт')
    await page.getByLabel('Slug (URL) *').fill('e2e-koncert')
    await page.getByLabel('Площадка').selectOption({ label: 'E2E Площадка' })
    await page.getByRole('button', { name: /создать концерт/i }).click()
    await expect(page.getByText('E2E Концерт')).toBeVisible()

    // 8–13. Дальнейшие шаги (выбор мест, касса в demo-режиме, PDF, возврат)
    // Downstream purchase-widget selectors are not yet proven on a real stand.
    // ещё не зафиксированы и намеренно не выдаются за проверенные.
  })
})
