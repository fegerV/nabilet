import { defineConfig, devices } from '@playwright/test'
import { existsSync } from 'node:fs'

/**
 * Playwright E2E для NABILET.
 *
 * Тесты НЕ запускаются без явно заданного E2E_BASE_URL: это защита от
 * случайного прогона по рабочей базе/платежным ключам. Локальный запуск:
 *
 *   E2E_BASE_URL=http://127.0.0.1:8080 npm run e2e
 *
 * Стенд должен быть поднят на отдельной БД с demo-платежами (см.
 * docs/PLAYWRIGHT-E2E-PLAN.md).
 */
const baseURL = process.env.E2E_BASE_URL || ''
if (process.env.E2E_REQUIRED) {
  for (const key of ['E2E_BASE_URL', 'E2E_UPGRADE_URL', 'E2E_PREVIOUS_RELEASE', 'E2E_CURRENT_VERSION', 'E2E_SITE_ROOT', 'E2E_UPGRADE_ROOT', 'E2E_ARCHIVE', 'E2E_FIXTURE', 'E2E_UPGRADE_FIXTURE']) {
    if (!process.env[key]) throw new Error(`Required hosting acceptance: missing ${key}`)
  }
  for (const key of ['E2E_BASE_URL', 'E2E_UPGRADE_URL']) {
    if (new URL(process.env[key]!).hostname !== '127.0.0.1') throw new Error(`${key} must be loopback`)
  }
  for (const key of ['E2E_ARCHIVE', 'E2E_FIXTURE', 'E2E_UPGRADE_FIXTURE']) {
    if (!existsSync(process.env[key]!)) throw new Error(`Required hosting acceptance: missing file ${key}`)
  }
}

export default defineConfig({
  testDir: './tests/e2e',
  // Спеки уже установленного staging живут в tests/e2e/staging и запускаются
  // отдельным playwright.staging.config.ts (workflow staging-qa.yml). Их
  // нельзя подхватывать hosting-e2e: там одноразовый стенд, а не staging.
  testIgnore: ['**/staging/**'],
  fullyParallel: false,
  workers: Number(process.env.E2E_WORKERS || 1),
  retries: Number(process.env.E2E_RETRIES || 0),
  forbidOnly: Boolean(process.env.E2E_REQUIRED),
  reporter: [['./tests/e2e/required-reporter.ts'], ['json', { outputFile: 'test-results/results.json' }], ['list'], ['html', { open: 'never', outputFolder: 'playwright-report' }]],
  timeout: 120_000,
  expect: { timeout: 15_000 },
  use: {
    // A one-day self-signed certificate, only on the explicit loopback stand.
    ignoreHTTPSErrors: process.env.E2E_REQUIRED === '1'
      || process.env.E2E_IGNORE_HTTPS === '1'
      || /^https:\/\/(127\.0\.0\.1|localhost)(:\d+)?(\/|$)/.test(baseURL),
    // Optional local browser channel (e.g. chrome) when bundled Chromium cannot reach the network.
    channel: process.env.E2E_BROWSER_CHANNEL || undefined,
    baseURL: baseURL || 'http://127.0.0.1:8080',
    actionTimeout: 20_000,
    navigationTimeout: 30_000,
    // Loopback may be blocked by the browser sandbox in restricted runners.
    launchOptions: { args: ['--no-sandbox', '--disable-dev-shm-usage'] },
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
    video: 'retain-on-failure',
    ...devices['Desktop Chrome'],
  },
  // Мобильный сценарий выбирает место в том же единственном продаваемом
  // месте стенда, что и сценарий покупки; отдельный mobile-проект запускал бы
  // purchase-flow.spec.ts повторно и после возврата билета место уже занято.
  // Мобильный вьюпорт задан внутри самого теста (test.use).
  outputDir: 'test-results',
})
