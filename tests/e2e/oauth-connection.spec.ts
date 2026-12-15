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

function extract(html: string, name: string): string {
  const m = html.match(new RegExp(`name="${name}" value="([^"]+)"`))
  if (!m) throw new Error(`missing ${name} in HTML`)
  return m[1]
}

test.describe('oauth connection', () => {
  test.skip(!process.env.E2E_BASE_URL, 'Стенд не выбран (E2E_BASE_URL пуст)')

  test('ChatGPT OAuth flow uses cookies, CSRF and redirects', async ({ request }) => {
    const baseUrl = process.env.E2E_BASE_URL!
    const email = process.env.E2E_ADMIN_EMAIL ?? 'admin@smoke.local'
    const password = process.env.E2E_ADMIN_PASSWORD ?? 'adminpass123'
    const redirectUri = 'https://chatgpt.com/connector_platform_oauth_redirect'

    const reg = await request.post(`${baseUrl}/oauth/register`, {
      data: {
        client_name: 'Playwright MCP client',
        redirect_uris: [redirectUri],
        grant_types: ['authorization_code', 'refresh_token'],
        response_types: ['code'],
        token_endpoint_auth_method: 'none',
        scope: 'mcp:read offline_access',
      },
    })
    expect(reg.ok()).toBeTruthy()
    const regJson = await reg.json()
    const clientId = regJson.client_id as string

    const { verifier, challenge } = pkce()
    const authorizeUrl = `${baseUrl}/oauth/authorize?client_id=${clientId}&redirect_uri=${encodeURIComponent(redirectUri)}&response_type=code&code_challenge=${challenge}&code_challenge_method=S256&resource=${encodeURIComponent(`${baseUrl}/mcp`)}&scope=mcp:read+offline_access&state=pw-state`

    // Login page (sets session cookie in the request context).
    const loginPage = await request.get(authorizeUrl)
    expect(loginPage.ok()).toBeTruthy()
    const loginHtml = await loginPage.text()
    const loginCsrf = extract(loginHtml, '_token')
    const loginNonce = extract(loginHtml, 'nonce')

    // Submit credentials.
    const loginRes = await request.post(`${baseUrl}/oauth/authorize/login`, {
      form: { _token: loginCsrf, nonce: loginNonce, email, password },
    })
    if (!loginRes.ok()) {
      throw new Error(`login failed: ${loginRes.status()} ${await loginRes.text()}`)
    }
    const consentHtml = await loginRes.text()
    expect(consentHtml).toContain('Разрешить')
    const consentCsrf = extract(consentHtml, '_token')
    const consentNonce = extract(consentHtml, 'nonce')

    // Approve; capture the redirect without following it.
    const approveRes = await request.post(`${baseUrl}/oauth/authorize`, {
      form: { _token: consentCsrf, nonce: consentNonce, decision: 'approve' },
      maxRedirects: 0,
    })
    expect([302, 303, 307]).toContain(approveRes.status())
    const location = approveRes.headers()['location']
    expect(location).toContain(redirectUri)
    const redirectUrl = new URL(location, baseUrl)
    expect(redirectUrl.searchParams.get('code')).toBeTruthy()
    const code = redirectUrl.searchParams.get('code')!

    // Exchange code for tokens.
    const tokenRes = await request.post(`${baseUrl}/oauth/token`, {
      form: {
        grant_type: 'authorization_code',
        code,
        redirect_uri: redirectUri,
        client_id: clientId,
        code_verifier: verifier,
        resource: `${baseUrl}/mcp`,
      },
    })
    expect(tokenRes.ok()).toBeTruthy()
    const tokenJson = await tokenRes.json()
    expect(tokenJson.access_token).toBeTruthy()
    expect(tokenJson.refresh_token).toBeTruthy()
  })
})