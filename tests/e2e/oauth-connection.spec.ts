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

  test('OAuth metadata advertises HTTPS endpoints, public clients and PKCE S256 @oauth', async ({ request }) => {
    const baseUrl = process.env.E2E_BASE_URL!.replace(/\/+$/, '')

    const asRes = await request.get(`${baseUrl}/.well-known/oauth-authorization-server`)
    expect(asRes.ok()).toBeTruthy()
    const as = await asRes.json()
    expect(as.issuer).toBe(baseUrl)
    expect(as.authorization_endpoint).toBe(`${baseUrl}/oauth/authorize`)
    expect(as.token_endpoint).toBe(`${baseUrl}/oauth/token`)
    expect(as.registration_endpoint).toBe(`${baseUrl}/oauth/register`)
    expect(as.revocation_endpoint).toBe(`${baseUrl}/oauth/revoke`)
    expect(as.response_types_supported).toContain('code')
    expect(as.grant_types_supported).toEqual(expect.arrayContaining(['authorization_code', 'refresh_token']))
    expect(as.token_endpoint_auth_methods_supported).toEqual(expect.arrayContaining(['none', 'private_key_jwt']))
    expect(as.code_challenge_methods_supported).toEqual(['S256'])
    expect(as.scopes_supported).toEqual(expect.arrayContaining(['mcp:read', 'offline_access']))

    const prRes = await request.get(`${baseUrl}/.well-known/oauth-protected-resource`)
    expect(prRes.ok()).toBeTruthy()
    const pr = await prRes.json()
    expect(pr.resource).toBe(`${baseUrl}/mcp`)
    expect(pr.authorization_servers).toEqual([baseUrl])
    expect(pr.bearer_methods_supported).toContain('header')
    expect(pr.scopes_supported).toEqual(expect.arrayContaining(['mcp:read', 'offline_access']))
  })

  test('ChatGPT OAuth flow in real browser: form consent redirects to callback and MCP read tool works @oauth', async ({ page }) => {
    const baseUrl = process.env.E2E_BASE_URL!.replace(/\/+$/, '')
    const email = process.env.E2E_ADMIN_EMAIL ?? 'admin@smoke.local'
    const password = process.env.E2E_ADMIN_PASSWORD ?? 'adminpass123'
    const redirectUri = 'https://chatgpt.com/connector_platform_oauth_redirect'
    const mcpAccept = 'application/json, text/event-stream'
    const nonceState = `pw-${randomBytes(6).toString('hex')}`

    // Client registration happens server-to-server, as ChatGPT does via DCR.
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
    const authorizeUrl = `${baseUrl}/oauth/authorize?client_id=${clientId}&redirect_uri=${encodeURIComponent(redirectUri)}&response_type=code&code_challenge=${challenge}&code_challenge_method=S256&resource=${encodeURIComponent(`${baseUrl}/mcp`)}&scope=mcp:read+offline_access&state=${encodeURIComponent(nonceState)}`

    const cspErrors: string[] = []
    page.on('console', (msg) => {
      if (msg.type() === 'error' && /Content Security Policy|form-action/i.test(msg.text())) {
        cspErrors.push(msg.text())
      }
    })

    // 1. Login page.
    const loginResponse = await page.goto(authorizeUrl)
    expect(loginResponse?.status()).toBe(200)
    expect(loginResponse?.headers()['cross-origin-opener-policy']).toBe('unsafe-none')
    await page.locator('#email').fill(email)
    await page.locator('#password').fill(password)
    const [consentResponse] = await Promise.all([
      page.waitForResponse((r) => /\/oauth\/authorize\?nonce=[a-f0-9]{32}$/.test(r.url()) && r.request().method() === 'GET'),
      page.getByRole('button', { name: 'Войти и продолжить' }).click(),
    ])
    await page.waitForURL(/\/oauth\/authorize\?nonce=[a-f0-9]{32}$/)
    expect(consentResponse.status()).toBe(200)

    // 2. Consent screen: CSP must allow exactly the verified callback origin,
    // and COOP must not sever window.opener for the MCP popup flow.
    const consentCsp = consentResponse.headers()['content-security-policy'] ?? ''
    expect(consentCsp).toContain(`form-action 'self' https://chatgpt.com;`)
    expect(consentCsp).not.toContain('form-action *')
    expect(consentResponse.headers()['cross-origin-opener-policy']).toBe('unsafe-none')
    expect(consentResponse.headers()['cache-control']).toContain('no-store')

    // 3. Real click in Chrome on the HTML consent form. The browser must
    // follow the 303 redirect to the ChatGPT callback (this is the regression
    // that used to fail silently under CSP `form-action 'self'`).
    //
    // Playwright does not run route handlers for the target of a redirect
    // (redirected requests are continued without a route), so listen to the
    // real network events: the 303 response with Location, then the browser
    // navigation to that exact callback URL.
    const [approveResponse, callbackRequest] = await Promise.all([
      page.waitForResponse((r) => r.url().endsWith('/oauth/authorize') && r.request().method() === 'POST'),
      page.waitForRequest((r) => r.isNavigationRequest() && r.url().startsWith(`${redirectUri}?`), { timeout: 15_000 }),
      page.getByRole('button', { name: 'Разрешить' }).click(),
    ])
    expect(approveResponse.status()).toBe(303)
    const location = approveResponse.headers()['location'] ?? ''
    const redirectUrl = new URL(location)
    expect(redirectUrl.origin + redirectUrl.pathname).toBe(redirectUri)
    expect(redirectUrl.searchParams.get('state')).toBe(nonceState)
    expect(redirectUrl.searchParams.get('iss')).toBe(baseUrl)
    const code = redirectUrl.searchParams.get('code')
    expect(code).toBeTruthy()

    // The browser really followed the 303 to the callback and CSP did not block it.
    expect(callbackRequest.url()).toBe(location)
    expect(cspErrors).toEqual([])

    // 4. Code exchange. ChatGPT omits `resource` on exchange; audience comes
    // from the authorization code.
    const tokenRes = await page.request.post(`${baseUrl}/oauth/token`, {
      form: {
        grant_type: 'authorization_code',
        code: code!,
        redirect_uri: redirectUri,
        client_id: clientId,
        code_verifier: verifier,
      },
    })
    if (!tokenRes.ok()) {
      throw new Error(`token failed: ${tokenRes.status()} ${await tokenRes.text()}`)
    }
    const tokenJson = await tokenRes.json()
    expect(tokenJson.access_token).toBeTruthy()
    expect(tokenJson.refresh_token).toBeTruthy()
    expect(tokenJson.token_type).toBe('Bearer')
    const accessToken = tokenJson.access_token as string

    // 5. Replayed code must be rejected.
    const replay = await page.request.post(`${baseUrl}/oauth/token`, {
      form: {
        grant_type: 'authorization_code',
        code: code!,
        redirect_uri: redirectUri,
        client_id: clientId,
        code_verifier: verifier,
      },
    })
    expect(replay.status()).toBe(400)

    const headers = { Authorization: `Bearer ${accessToken}`, Accept: mcpAccept, 'Content-Type': 'application/json' }

    // 6. MCP initialize.
    const initRes = await page.request.post(`${baseUrl}/mcp`, {
      headers,
      data: { jsonrpc: '2.0', id: 1, method: 'initialize', params: { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 'playwright', version: '1' } } },
    })
    expect(initRes.ok()).toBeTruthy()
    const initJson = await initRes.json()
    expect(initJson.result.serverInfo.name).toBeTruthy()

    // 7. tools/list.
    const listRes = await page.request.post(`${baseUrl}/mcp`, {
      headers,
      data: { jsonrpc: '2.0', id: 2, method: 'tools/list', params: {} },
    })
    expect(listRes.ok()).toBeTruthy()
    const listJson = await listRes.json()
    expect(Array.isArray(listJson.result.tools)).toBeTruthy()
    expect(listJson.result.tools.length).toBeGreaterThan(0)
    const toolNames = (listJson.result.tools as Array<{ name: string }>).map((t) => t.name)
    expect(toolNames).toContain('get_application_version')

    // 8. Safe read-only tool call.
    const callRes = await page.request.post(`${baseUrl}/mcp`, {
      headers,
      data: { jsonrpc: '2.0', id: 3, method: 'tools/call', params: { name: 'get_application_version', arguments: {} } },
    })
    expect(callRes.ok()).toBeTruthy()
    const callJson = await callRes.json()
    expect(callJson.error).toBeUndefined()
    expect(Boolean(callJson.result?.isError)).toBeFalsy()
  })

  test('ChatGPT OAuth first and repeat connection of one client reuse saved consent without CSP block @oauth', async ({ page }) => {
    const baseUrl = process.env.E2E_BASE_URL!.replace(/\/+$/, '')
    const email = process.env.E2E_ADMIN_EMAIL ?? 'admin@smoke.local'
    const password = process.env.E2E_ADMIN_PASSWORD ?? 'adminpass123'
    const redirectUri = 'https://chatgpt.com/connector_platform_oauth_redirect'
    const mcpAccept = 'application/json, text/event-stream'

    // The callback host is external: do not depend on the real chatgpt.com
    // network. Playwright still emits the navigation request event, which is
    // what proves Chrome did not block the redirect with form-action CSP.
    await page.route('https://chatgpt.com/**', (route) => route.fulfill({ status: 200, contentType: 'text/html', body: '<html><body>chatgpt callback stub</body></html>' }))

    const reg = await page.request.post(`${baseUrl}/oauth/register`, {
      data: {
        client_name: `Playwright repeat MCP client ${Date.now()}`,
        redirect_uris: [redirectUri],
        grant_types: ['authorization_code', 'refresh_token'],
        response_types: ['code'],
        token_endpoint_auth_method: 'none',
        scope: 'mcp:read offline_access',
      },
    })
    expect(reg.ok()).toBeTruthy()
    const clientId = (await reg.json()).client_id as string

    const cspErrors: string[] = []
    page.on('console', (msg) => {
      if (msg.type() === 'error' && /Content Security Policy|form-action/i.test(msg.text())) {
        cspErrors.push(msg.text())
      }
    })

    const connect = async (state: string): Promise<string> => {
      const { verifier, challenge } = pkce()
      const authorizeUrl = `${baseUrl}/oauth/authorize?` + new URLSearchParams({
        client_id: clientId,
        redirect_uri: redirectUri,
        response_type: 'code',
        code_challenge: challenge,
        code_challenge_method: 'S256',
        resource: `${baseUrl}/mcp`,
        scope: 'mcp:read offline_access',
        state,
      }).toString()

      const loginResponse = await page.goto(authorizeUrl)
      expect(loginResponse?.status()).toBe(200)
      const loginCsp = loginResponse?.headers()['content-security-policy'] ?? ''
      expect(loginCsp).toContain(`form-action 'self' https://chatgpt.com;`)
      expect(loginCsp).not.toContain('form-action *')
      expect(loginResponse?.headers()['cross-origin-opener-policy']).toBe('unsafe-none')

      await page.locator('#email').fill(email)
      await page.locator('#password').fill(password)

      const [callbackRequest] = await Promise.all([
        page.waitForRequest((r) => r.isNavigationRequest() && r.url().startsWith(`${redirectUri}?`), { timeout: 15_000 }),
        page.getByRole('button', { name: 'Войти и продолжить' }).click(),
      ])
      const callbackUrl = new URL(callbackRequest.url())
      const code = callbackUrl.searchParams.get('code') ?? ''
      expect(code).not.toBe('')
      expect(callbackUrl.searchParams.get('state')).toBe(state)
      expect(cspErrors).toEqual([])

      const tokenRes = await page.request.post(`${baseUrl}/oauth/token`, {
        form: {
          grant_type: 'authorization_code',
          code,
          redirect_uri: redirectUri,
          client_id: clientId,
          code_verifier: verifier,
        },
      })
      if (!tokenRes.ok()) {
        throw new Error(`token failed: ${tokenRes.status()} ${await tokenRes.text()}`)
      }
      const tokenJson = await tokenRes.json()
      expect(tokenJson.access_token).toBeTruthy()
      return tokenJson.access_token as string
    }

    // First connection: login page opens, the consent screen is shown and a
    // real click on «Разрешить» redirects the browser to the ChatGPT callback.
    const state1 = `pw-first-${randomBytes(6).toString('hex')}`
    const loginPage = await page.goto(`${baseUrl}/oauth/authorize` + '?' + new URLSearchParams({
      client_id: clientId,
      redirect_uri: redirectUri,
      response_type: 'code',
      code_challenge: pkce().challenge,
      code_challenge_method: 'S256',
      resource: `${baseUrl}/mcp`,
      scope: 'mcp:read offline_access',
      state: state1,
    }).toString())
    expect(loginPage?.status()).toBe(200)
    expect(loginPage?.headers()['content-security-policy'] ?? '').toContain(`form-action 'self' https://chatgpt.com;`)
    await page.locator('#email').fill(email)
    await page.locator('#password').fill(password)
    const [consentResponse] = await Promise.all([
      page.waitForResponse((r) => /\/oauth\/authorize\?nonce=[a-f0-9]{32}$/.test(r.url()) && r.request().method() === 'GET'),
      page.getByRole('button', { name: 'Войти и продолжить' }).click(),
    ])
    await page.waitForURL(/\/oauth\/authorize\?nonce=[a-f0-9]{32}$/)
    expect(consentResponse.status()).toBe(200)
    expect(await page.getByRole('button', { name: 'Разрешить' }).isVisible()).toBeTruthy()
    const firstCallback = page.waitForRequest((r) => r.isNavigationRequest() && r.url().startsWith(`${redirectUri}?`), { timeout: 15_000 })
    await page.getByRole('button', { name: 'Разрешить' }).click()
    const firstUrl = new URL((await firstCallback).url())
    expect(firstUrl.searchParams.get('code')).toBeTruthy()
    expect(firstUrl.searchParams.get('state')).toBe(state1)
    expect(cspErrors).toEqual([])

    // Second connection of the same client: fresh browser context without the
    // PHP session cookie. Login must directly redirect to the callback using
    // the saved consent (no consent screen), and Chrome must not block it.
    const freshContext = await page.context().browser()!.newContext({
      ignoreHTTPSErrors: /^https:\/\/(127\.0\.0\.1|localhost)(:\d+)?(\/|$)/.test(baseUrl),
    })
    const freshPage = await freshContext.newPage()
    await freshPage.route('https://chatgpt.com/**', (route) => route.fulfill({ status: 200, contentType: 'text/html', body: '<html><body>chatgpt callback stub</body></html>' }))
    const freshCspErrors: string[] = []
    freshPage.on('console', (msg) => {
      if (msg.type() === 'error' && /Content Security Policy|form-action/i.test(msg.text())) {
        freshCspErrors.push(msg.text())
      }
    })
    try {
      const state2 = `pw-repeat-${randomBytes(6).toString('hex')}`
      const { verifier, challenge } = pkce()
      const authorizeUrl2 = `${baseUrl}/oauth/authorize?` + new URLSearchParams({
        client_id: clientId,
        redirect_uri: redirectUri,
        response_type: 'code',
        code_challenge: challenge,
        code_challenge_method: 'S256',
        resource: `${baseUrl}/mcp`,
        scope: 'mcp:read offline_access',
        state: state2,
      }).toString()
      const repeatLogin = await freshPage.goto(authorizeUrl2)
      expect(repeatLogin?.status()).toBe(200)
      const repeatCsp = repeatLogin?.headers()['content-security-policy'] ?? ''
      expect(repeatCsp).toContain(`form-action 'self' https://chatgpt.com;`)
      expect(repeatCsp).not.toContain('form-action *')
      await freshPage.locator('#email').fill(email)
      await freshPage.locator('#password').fill(password)
      const [repeatCallback] = await Promise.all([
        freshPage.waitForRequest((r) => r.isNavigationRequest() && r.url().startsWith(`${redirectUri}?`), { timeout: 15_000 }),
        freshPage.getByRole('button', { name: 'Войти и продолжить' }).click(),
      ])
      const repeatUrl = new URL(repeatCallback.url())
      const repeatCode = repeatUrl.searchParams.get('code') ?? ''
      expect(repeatCode).not.toBe('')
      expect(repeatUrl.searchParams.get('state')).toBe(state2)
      expect(freshCspErrors).toEqual([])

      const repeatTokenRes = await freshPage.request.post(`${baseUrl}/oauth/token`, {
        form: {
          grant_type: 'authorization_code',
          code: repeatCode,
          redirect_uri: redirectUri,
          client_id: clientId,
          code_verifier: verifier,
        },
      })
      expect(repeatTokenRes.ok()).toBeTruthy()
      const repeatToken = (await repeatTokenRes.json()).access_token as string
      expect(repeatToken).toBeTruthy()

      const headers = { Authorization: `Bearer ${repeatToken}`, Accept: mcpAccept, 'Content-Type': 'application/json' }
      const init = await freshPage.request.post(`${baseUrl}/mcp`, {
        headers,
        data: { jsonrpc: '2.0', id: 1, method: 'initialize', params: { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 'playwright-repeat', version: '1' } } },
      })
      expect(init.ok()).toBeTruthy()
      const list = await freshPage.request.post(`${baseUrl}/mcp`, {
        headers,
        data: { jsonrpc: '2.0', id: 2, method: 'tools/list', params: {} },
      })
      expect(list.ok()).toBeTruthy()
      const call = await freshPage.request.post(`${baseUrl}/mcp`, {
        headers,
        data: { jsonrpc: '2.0', id: 3, method: 'tools/call', params: { name: 'get_application_version', arguments: {} } },
      })
      expect(call.ok()).toBeTruthy()
      expect(Boolean((await call.json()).result?.isError)).toBeFalsy()

      // Sanity: connect() helper must also reuse the saved consent directly.
      const thirdToken = await connect(`pw-third-${randomBytes(6).toString('hex')}`)
      expect(thirdToken).toBeTruthy()
    } finally {
      await freshContext.close()
    }
  })
})
