import { defineConfig, devices } from '@playwright/test'

/**
 * Конфигурация тестирования УЖЕ УСТАНОВЛЕННОГО staging (без обновления/переустановки).
 *
 * Отделена от playwright.config.ts намеренно:
 *   - не требует E2E_REQUIRED и одноразовых стендов 8443/8444;
 *   - работает по STAGING_URL / QA_BASE_URL с секретами GitHub Environment staging;
 *   - тесты лежат в tests/e2e/staging и НЕ подхватываются hosting-e2e;
 *   - пишет машиночитаемый qa-report.json (id, commit, url, expected, actual,
 *     screenshot, trace) через собственный репортёр.
 */
const baseURL = process.env.QA_BASE_URL || process.env.STAGING_URL || ''

export default defineConfig({
  testDir: './tests/e2e/staging',
  fullyParallel: false,
  workers: 1,
  retries: 0,
  forbidOnly: Boolean(process.env.GITHUB_ACTIONS),
  reporter: [
    ['./tests/e2e/staging/qa-reporter.ts'],
    ['list'],
    ['html', { open: 'never', outputFolder: 'qa-html-report' }],
  ],
  timeout: 120_000,
  expect: { timeout: 15_000 },
  use: {
    baseURL: baseURL || 'https://127.0.0.1:8443',
    ignoreHTTPSErrors: process.env.QA_IGNORE_HTTPS === '1'
      || /^https:\/\/(127\.0\.0\.1|localhost)(:\d+)?(\/|$)/.test(baseURL),
    channel: process.env.E2E_BROWSER_CHANNEL || undefined,
    actionTimeout: 20_000,
    navigationTimeout: 30_000,
    launchOptions: { args: ['--no-sandbox', '--disable-dev-shm-usage'] },
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
    video: 'off',
    ...devices['Desktop Chrome'],
  },
  outputDir: 'qa-test-results',
})
