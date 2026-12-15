import { expect, test } from '@playwright/test'
import { createHash, randomBytes } from 'node:crypto'

function base64Url(buffer: Buffer): string {
  return buffer.toString('base64').replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '')
}

function pkce(): { verifier: string; challenge: string } {
  const verifier = base64Url(randomBytes(32))
  const challenge = base64Url(createHash('sha256').update(verifier).digest())
  return { verifier, challenge }
}

test.describe('oauth connection', () => {
  test.skip(!process.env.E2E_BASE_URL, 'Стенд не выбран (E2E_BASE_URL пуст)')

  test('ChatGPT OAuth flow uses cookies, CSRF and redirects', async ({ page, request }) => {
    const baseUrl = process.env.E2E_BASE_URL!
    const email = process.env.E2E_ADMIN_EMAIL ?? 'admin@smoke.local'
    const password = process.env.E2E_ADMIN_PASSWORD ?? 'adminpass123'
    const redirectUri = 'https://chatgpt.com/connector_platform_oauth_redirect'

    const registration = await request.post('/oauth/register', {
      data: {
        client_name: 'Playwright MCP client',
        redirect_uris: [redirectUri],
        grant_types: ['authorization_code', 'refresh_token'],
        token_endpoint_auth_method: 'none',
      },
    })
    expect(registration.ok()).toBeTruthy()
    const client = await registration.json()
    const clientId = String(client.client_id)

    const { verifier, challenge } = pkce()
    const state = 'playwright-' + randomBytes(8).toString('hex')
    const resource = `${baseUrl.replace(/\/$/, '')}/mcp`

    const authorizeUrl =
      `/oauth/authorize?` +
      new URLSearchParams({
        client_id: clientId,
        redirect_uri: redirectUri,
        response_type: 'code',
        code_challenge: challenge,
        code_challenge_method: 'S256',
        resource,
        scope: 'mcp:read offline_access',
        state,
      }).toString()

    await page.goto(authorizeUrl, { timeout: 60_000 })
    await expect(page.locator('input[name="email"]')).toBeVisible({ timeout: 30_000 })

    // CSRF-токен берётся из формы, как в реальном браузере.
    await page.locator('input[name="email"]').fill(email)
    await page.locator('input[name="password"]').fill(password)
    await page.getByRole('button', { name: /войти|login/i }).click({ timeout: 30_000 })

    // Экран согласия или сразу редирект: ждём завершения навигации после входа.
    await page.waitForLoadState('domcontentloaded', { timeout: 60_000 }).catch(() => {})
    const approve = page.getByRole('button', { name: /разрешить|approve|allow/i })
    if (await approve.isVisible({ timeout: 15_000 }).catch(() => false)) {
      await approve.click({ timeout: 30_000 })
      await page.waitForLoadState('domcontentloaded', { timeout: 60_000 }).catch(() => {})
    }

    await page.waitForURL(new RegExp(redirectUri.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')), { timeout: 60_000 })
    const url = new URL(page.url())
    const code = url.searchParams.get('code')
    expect(code).toBeTruthy()
    expect(url.searchParams.get('state')).toBe(state)
    expect(url.searchParams.get('iss')).toBeTruthy()

    const tokenResponse = await request.post('/oauth/token', {
      data: {
        grant_type: 'authorization_code',
        client_id: clientId,
        code,
        code_verifier: verifier,
        redirect_uri: redirectUri,
        resource,
      },
    })
    expect(tokenResponse.ok()).toBeTruthy()
    const tokens = await tokenResponse.json()
    expect(tokens.access_token).toBeTruthy()

    // Повторный обмен того же кода отклоняется.
    const replay = await request.post('/oauth/token', {
      data: {
        grant_type: 'authorization_code',
        client_id: clientId,
        code,
        code_verifier: verifier,
        redirect_uri: redirectUri,
        resource,
      },
    })
    expect(replay.status()).toBe(400)
  })
})