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

    // Callback host is external: Playwright does not run route handlers for
    // the target of a 303 redirect, so observe the real navigation request
    // instead of stubbing chatgpt.com. The callback request itself is what
    // proves Chrome did not block the redirect with form-action CSP.
    const cspErrorsFor = (target: import('@playwright/test').Page): string[] => {
      const errors: string[] = []
      target.on('console', (msg) => {
        if (msg.type() === 'error' && /Content Security Policy|form-action/i.test(msg.text())) {
          errors.push(msg.text())
        }
      })
      return errors
    }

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

    const authorizeQuery = (challenge: string, state: string): string => new URLSearchParams({
      client_id: clientId,
      redirect_uri: redirectUri,
      response_type: 'code',
      code_challenge: challenge,
      code_challenge_method: 'S256',
      resource: `${baseUrl}/mcp`,
      scope: 'mcp:read offline_access',
      state,
    }).toString()

    const exchangeCode = async (request: import('@playwright/test').APIRequestContext, code: string, verifier: string): Promise<string> => {
      const tokenRes = await request.post(`${baseUrl}/oauth/token`, {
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
      expect(tokenJson.refresh_token).toBeTruthy()
      expect(tokenJson.token_type).toBe('Bearer')
      return tokenJson.access_token as string
    }

    // --- First connection: login -> consent screen -> real click on
    // «Разрешить» -> 303 -> ChatGPT callback.
    const firstCspErrors = cspErrorsFor(page)
    const { verifier: firstVerifier, challenge: firstChallenge } = pkce()
    const firstState = `pw-first-${randomBytes(6).toString('hex')}`

    const loginPage = await page.goto(`${baseUrl}/oauth/authorize?${authorizeQuery(firstChallenge, firstState)}`)
    expect(loginPage?.status()).toBe(200)
    const loginCsp = loginPage?.headers()['content-security-policy'] ?? ''
    expect(loginCsp).toContain(`form-action 'self' https://chatgpt.com;`)
    expect(loginCsp).not.toContain('form-action *')
    expect(loginPage?.headers()['cross-origin-opener-policy']).toBe('unsafe-none')

    await page.locator('#email').fill(email)
    await page.locator('#password').fill(password)
    const [firstLoginPost, consentResponse] = await Promise.all([
      page.waitForResponse((r) => r.url().endsWith('/oauth/authorize/login') && r.request().method() === 'POST'),
      page.waitForResponse((r) => /\/oauth\/authorize\?nonce=[a-f0-9]{32}$/.test(r.url()) && r.request().method() === 'GET'),
      page.getByRole('button', { name: 'Войти и продолжить' }).click(),
    ])
    expect(firstLoginPost.status()).toBe(303)
    expect(consentResponse.status()).toBe(200)
    await page.waitForURL(/\/oauth\/authorize\?nonce=[a-f0-9]{32}$/)
    expect(await page.getByRole('button', { name: 'Разрешить' }).isVisible()).toBeTruthy()

    const consentCsp = consentResponse.headers()['content-security-policy'] ?? ''
    expect(consentCsp).toContain(`form-action 'self' https://chatgpt.com;`)
    expect(consentCsp).not.toContain('form-action *')
    expect(consentResponse.headers()['cross-origin-opener-policy']).toBe('unsafe-none')

    const [approveResponse, firstCallback] = await Promise.all([
      page.waitForResponse((r) => r.url().endsWith('/oauth/authorize') && r.request().method() === 'POST'),
      page.waitForRequest((r) => r.isNavigationRequest() && r.url().startsWith(`${redirectUri}?`), { timeout: 15_000 }),
      page.getByRole('button', { name: 'Разрешить' }).click(),
    ])
    expect(approveResponse.status()).toBe(303)
    const approveLocation = approveResponse.headers()['location'] ?? ''
    expect(firstCallback.url()).toBe(approveLocation)
    const firstUrl = new URL(approveLocation)
    expect(firstUrl.origin + firstUrl.pathname).toBe(redirectUri)
    expect(firstUrl.searchParams.get('state')).toBe(firstState)
    expect(firstUrl.searchParams.get('iss')).toBe(baseUrl)
    const firstCode = firstUrl.searchParams.get('code') ?? ''
    expect(firstCode).not.toBe('')
    expect(firstCspErrors).toEqual([])
    await exchangeCode(page.request, firstCode, firstVerifier)

    // --- Repeat connection of the same client in a fresh browser context
    // without the PHP session cookie. The saved consent must be reused: after
    // login POST → 303 → GET nonce → 303 chatgpt.com callback, with no consent
    // screen, and Chrome must follow the redirect under the login page CSP.
    const freshContext = await page.context().browser()!.newContext({
      ignoreHTTPSErrors: /^https:\/\/(127\.0\.0\.1|localhost)(:\d+)?(\/|$)/.test(baseUrl),
    })
    const freshPage = await freshContext.newPage()
    const repeatCspErrors = cspErrorsFor(freshPage)
    try {
      const { verifier: repeatVerifier, challenge: repeatChallenge } = pkce()
      const repeatState = `pw-repeat-${randomBytes(6).toString('hex')}`
      const repeatLogin = await freshPage.goto(`${baseUrl}/oauth/authorize?${authorizeQuery(repeatChallenge, repeatState)}`)
      expect(repeatLogin?.status()).toBe(200)
      const repeatCsp = repeatLogin?.headers()['content-security-policy'] ?? ''
      expect(repeatCsp).toContain(`form-action 'self' https://chatgpt.com;`)
      expect(repeatCsp).not.toContain('form-action *')
      expect(repeatLogin?.headers()['cross-origin-opener-policy']).toBe('unsafe-none')

      await freshPage.locator('#email').fill(email)
      await freshPage.locator('#password').fill(password)
      const [repeatLoginPost, autoApproveResponse, repeatCallback] = await Promise.all([
        freshPage.waitForResponse((r) => r.url().endsWith('/oauth/authorize/login') && r.request().method() === 'POST'),
        freshPage.waitForResponse((r) => /\/oauth\/authorize\?nonce=[a-f0-9]{32}$/.test(r.url()) && r.request().method() === 'GET'),
        freshPage.waitForRequest((r) => r.isNavigationRequest() && r.url().startsWith(`${redirectUri}?`), { timeout: 15_000 }),
        freshPage.getByRole('button', { name: 'Войти и продолжить' }).click(),
      ])
      expect(repeatLoginPost.status()).toBe(303)
      expect(repeatLoginPost.headers()['location']).toMatch(/\/oauth\/authorize\?nonce=[a-f0-9]{32}$/)
      expect(repeatLoginPost.headers()['cross-origin-opener-policy']).toBe('unsafe-none')
      expect(autoApproveResponse.status()).toBe(303)
      expect(autoApproveResponse.headers()['cache-control'] ?? '').toContain('no-store')
      expect(autoApproveResponse.headers()['cross-origin-opener-policy']).toBe('unsafe-none')

      const autoLocation = autoApproveResponse.headers()['location'] ?? ''
      expect(repeatCallback.url()).toBe(autoLocation)
      const repeatUrl = new URL(repeatCallback.url())
      expect(repeatUrl.origin + repeatUrl.pathname).toBe(redirectUri)
      expect(repeatUrl.searchParams.get('state')).toBe(repeatState)
      expect(repeatUrl.searchParams.get('iss')).toBe(baseUrl)
      const repeatCode = repeatUrl.searchParams.get('code') ?? ''
      expect(repeatCode).not.toBe('')
      expect(repeatCspErrors).toEqual([])

      const repeatToken = await exchangeCode(freshPage.request, repeatCode, repeatVerifier)

      // MCP initialize / tools/list / tools/call with the repeat token.
      const headers = { Authorization: `Bearer ${repeatToken}`, Accept: mcpAccept, 'Content-Type': 'application/json' }
      const initRes = await freshPage.request.post(`${baseUrl}/mcp`, {
        headers,
        data: { jsonrpc: '2.0', id: 1, method: 'initialize', params: { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 'playwright-repeat', version: '1' } } },
      })
      expect(initRes.ok()).toBeTruthy()
      expect((await initRes.json()).result?.serverInfo?.name).toBeTruthy()

      const listRes = await freshPage.request.post(`${baseUrl}/mcp`, {
        headers,
        data: { jsonrpc: '2.0', id: 2, method: 'tools/list', params: {} },
      })
      expect(listRes.ok()).toBeTruthy()
      const tools = ((await listRes.json()).result?.tools ?? []) as Array<{ name: string }>
      expect(Array.isArray(tools)).toBeTruthy()
      expect(tools.map((tool) => tool.name)).toContain('get_application_version')

      const callRes = await freshPage.request.post(`${baseUrl}/mcp`, {
        headers,
        data: { jsonrpc: '2.0', id: 3, method: 'tools/call', params: { name: 'get_application_version', arguments: {} } },
      })
      expect(callRes.ok()).toBeTruthy()
      const callJson = await callRes.json()
      expect(callJson.error).toBeUndefined()
      expect(Boolean(callJson.result?.isError)).toBeFalsy()
    } finally {
      await freshContext.close()
    }
  })
})
