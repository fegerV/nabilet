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

  test('ChatGPT OAuth flow uses cookies, CSRF and redirects @oauth', async ({ page }) => {
    const baseUrl = process.env.E2E_BASE_URL!
    const email = process.env.E2E_ADMIN_EMAIL ?? 'admin@smoke.local'
    const password = process.env.E2E_ADMIN_PASSWORD ?? 'adminpass123'
    const redirectUri = 'https://chatgpt.com/connector_platform_oauth_redirect'
    const mcpAccept = 'application/json, text/event-stream'

    // Register client via browser request context.
    const reg = await page.request.post(`${baseUrl}/oauth/register`, {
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

    // Load login page in browser; this stores the session cookie.
    await page.goto(authorizeUrl)
    const loginHtml = await page.content()
    const loginCsrf = extract(loginHtml, '_token')
    const loginNonce = extract(loginHtml, 'nonce')

    const loginRes = await page.request.post(`${baseUrl}/oauth/authorize/login`, {
      form: { _token: loginCsrf, nonce: loginNonce, email, password },
    })
    if (!loginRes.ok()) {
      throw new Error(`login failed: ${loginRes.status()} ${await loginRes.text()}`)
    }
    const consentHtml = await loginRes.text()
    expect(consentHtml).toContain('Разрешить')
    const consentCsrf = extract(consentHtml, '_token')
    const consentNonce = extract(consentHtml, 'nonce')

    const approveRes = await page.request.post(`${baseUrl}/oauth/authorize`, {
      form: { _token: consentCsrf, nonce: consentNonce, decision: 'approve' },
      maxRedirects: 0,
    })
    if (!approveRes.ok() && approveRes.status() !== 302) {
      throw new Error(`approve failed: ${approveRes.status()} ${await approveRes.text()}`)
    }
    const location = approveRes.headers()['location']
    expect(location).toContain(redirectUri)
    const redirectUrl = new URL(location, baseUrl)
    expect(redirectUrl.searchParams.get('code')).toBeTruthy()
    const code = redirectUrl.searchParams.get('code')!

    const tokenRes = await page.request.post(`${baseUrl}/oauth/token`, {
      form: {
        grant_type: 'authorization_code',
        code,
        redirect_uri: redirectUri,
        client_id: clientId,
        code_verifier: verifier,
        resource: `${baseUrl}/mcp`,
      },
    })
    if (!tokenRes.ok()) {
      throw new Error(`token failed: ${tokenRes.status()} ${await tokenRes.text()}`)
    }
    const tokenJson = await tokenRes.json()
    expect(tokenJson.access_token).toBeTruthy()
    expect(tokenJson.refresh_token).toBeTruthy()
    const accessToken = tokenJson.access_token as string

    // MCP handshake over Streamable HTTP.
    const initRes = await page.request.post(`${baseUrl}/mcp`, {
      headers: { Authorization: `Bearer ${accessToken}`, Accept: mcpAccept, 'Content-Type': 'application/json' },
      data: { jsonrpc: '2.0', id: 1, method: 'initialize', params: { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 'playwright', version: '1' } } },
    })
    expect(initRes.ok()).toBeTruthy()
    const initJson = await initRes.json()
    expect(initJson.result.serverInfo.name).toBeTruthy()

    const listRes = await page.request.post(`${baseUrl}/mcp`, {
      headers: { Authorization: `Bearer ${accessToken}`, Accept: mcpAccept, 'Content-Type': 'application/json' },
      data: { jsonrpc: '2.0', id: 2, method: 'tools/list', params: {} },
    })
    expect(listRes.ok()).toBeTruthy()
    const listJson = await listRes.json()
    expect(Array.isArray(listJson.result.tools)).toBeTruthy()
    expect(listJson.result.tools.length).toBeGreaterThan(0)

    const toolName = listJson.result.tools[0].name as string
    const callRes = await page.request.post(`${baseUrl}/mcp`, {
      headers: { Authorization: `Bearer ${accessToken}`, Accept: mcpAccept, 'Content-Type': 'application/json' },
      data: { jsonrpc: '2.0', id: 3, method: 'tools/call', params: { name: toolName, arguments: {} } },
    })
    expect(callRes.ok()).toBeTruthy()
  })
})
