import { expect, test } from '@playwright/test'
import { createHash, randomBytes } from 'node:crypto'
import { adminCredentials, apiAdmin, qaMeta, stagingUrl } from './helpers'

function base64Url(buffer: Buffer): string {
  return buffer.toString('base64').replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '')
}

function pkce(): { verifier: string; challenge: string } {
  const verifier = base64Url(randomBytes(32))
  const challenge = base64Url(createHash('sha256').update(verifier).digest())
  return { verifier, challenge }
}

/**
 * oauth — проверка MCP/OAuth 2.1 на уже установленном staging.
 *
 * Метаданные и отказ без токена — только чтение. Полный сценарий полного
 * цикла создаёт эфемерного публичного DCR-клиента (method none) и отзывает
 * выданный токен в конце; настройки и существующие данные не меняются.
 */
test.describe('staging oauth / MCP diagnostics', () => {
  test.skip(!stagingUrl(), 'QA_BASE_URL / STAGING_URL не заданы')

  test('[staging-oauth.metadata] @staging-oauth MCP metadata declares CIMD, private_key_jwt, PKCE S256 and protected resource', async ({ request }, info) => {
    const url = stagingUrl()
    qaMeta(info, {
      id: 'staging-oauth.metadata',
      url: `${url}/.well-known/oauth-authorization-server`,
      expected: 'OAuth metadata объявляют CIMD, none/private_key_jwt, PKCE S256 и protected resource',
    })

    const asRes = await request.get(`${url}/.well-known/oauth-authorization-server`)
    expect(asRes.ok(), `OAuth AS metadata: ${asRes.status()}`).toBeTruthy()
    const as = await asRes.json() as Record<string, unknown>
    expect(as.issuer).toBe(url)
    expect(as.authorization_endpoint).toBe(`${url}/oauth/authorize`)
    expect(as.token_endpoint).toBe(`${url}/oauth/token`)
    expect(as.registration_endpoint).toBe(`${url}/oauth/register`)
    expect(as.revocation_endpoint).toBe(`${url}/oauth/revoke`)
    expect(as.code_challenge_methods_supported).toEqual(['S256'])
    expect(as.token_endpoint_auth_methods_supported).toEqual(expect.arrayContaining(['none', 'private_key_jwt']))
    expect(as.client_id_metadata_document_supported, 'CIMD должен быть включён на стенде').toBe(true)
    expect(as.scopes_supported).toEqual(expect.arrayContaining(['mcp:read', 'mcp:system:read', 'offline_access']))

    const prRes = await request.get(`${url}/.well-known/oauth-protected-resource`)
    expect(prRes.ok(), `OAuth PR metadata: ${prRes.status()}`).toBeTruthy()
    const pr = await prRes.json() as Record<string, unknown>
    expect(pr.resource).toBe(`${url}/mcp`)
    expect(pr.authorization_servers).toEqual([url])
  })

  test('[staging-oauth.mcp-diagnostics] @staging-oauth MCP endpoint rejects unauthenticated calls with 401 challenge and QA diagnostics are available', async ({ request }, info) => {
    const url = stagingUrl()
    qaMeta(info, {
      id: 'staging-oauth.mcp-diagnostics',
      url: `${url}/mcp`,
      expected: 'MCP без токена отвечает 401 с WWW-Authenticate на protected resource metadata; QA-отчёт доступен',
    })

    const mcp = await request.post(`${url}/mcp`, {
      headers: { Accept: 'application/json, text/event-stream', 'Content-Type': 'application/json' },
      data: { jsonrpc: '2.0', id: 1, method: 'tools/list', params: {} },
    })
    expect(mcp.status(), `MCP без токена: ${mcp.status()} ${await mcp.text()}`).toBe(401)
    const challenge = mcp.headers()['www-authenticate'] ?? ''
    expect(challenge).toMatch(/^Bearer\s/i)
    expect(challenge).toContain(`${url}/.well-known/oauth-protected-resource`)

    const headers = await apiAdmin(request, url)
    const diag = await request.get(`${url}/api/v1/admin/qa/report`, { headers })
    expect(diag.ok(), `QA report: ${diag.status()}`).toBeTruthy()
    const report = await diag.json() as { version?: unknown; database?: unknown; routes?: unknown }
    expect(report.version).toBeTruthy()
    expect(report.database).toBeTruthy()
    expect(report.routes).toBeTruthy()
  })

  test('[staging-oauth.full-flow] @staging-oauth full OAuth authorization, token exchange and MCP initialize/tools/list/tools/call on installed staging', async ({ page }, info) => {
    const url = stagingUrl()
    const redirectUri = 'https://chatgpt.com/connector_platform_oauth_redirect'
    const state = `staging-qa-${randomBytes(6).toString('hex')}`
    const { email, password } = adminCredentials()
    const mcpAccept = 'application/json, text/event-stream'
    qaMeta(info, {
      id: 'staging-oauth.full-flow',
      url: `${url}/mcp`,
      expected: 'OAuth-код → токен → MCP initialize, tools/list, tools/call (get_application_version, get_system_status) на установленном стенде',
    })

    // 1. DCR публичного клиента (как у ChatGPT), эфемерный.
    const regRes = await page.request.post(`${url}/oauth/register`, {
      data: {
        client_name: 'Staging QA MCP client',
        redirect_uris: [redirectUri],
        grant_types: ['authorization_code', 'refresh_token'],
        response_types: ['code'],
        token_endpoint_auth_method: 'none',
      },
    })
    expect(regRes.ok(), `DCR: ${regRes.status()} ${await regRes.text()}`).toBeTruthy()
    const reg = await regRes.json() as { client_id?: string }
    const clientId = String(reg.client_id ?? '')
    expect(clientId).not.toBe('')

    const { verifier, challenge } = pkce()
    const authorizeUrl = `${url}/oauth/authorize?` + new URLSearchParams({
      client_id: clientId,
      redirect_uri: redirectUri,
      response_type: 'code',
      code_challenge: challenge,
      code_challenge_method: 'S256',
      resource: `${url}/mcp`,
      scope: 'mcp:read mcp:system:read offline_access',
      state,
    }).toString()

    // 2. Вход администратора и экран согласия.
    const loginResponse = await page.goto(authorizeUrl)
    expect(loginResponse?.status()).toBe(200)
    await page.locator('#email').fill(email)
    await page.locator('#password').fill(password)
    await Promise.all([
      page.waitForResponse((r) => /\/oauth\/authorize\?nonce=[a-f0-9]{32}$/.test(r.url()) && r.request().method() === 'GET'),
      page.getByRole('button', { name: 'Войти и продолжить' }).click(),
    ])
    await page.waitForURL(/\/oauth\/authorize\?nonce=[a-f0-9]{32}$/)

    const [approveResponse, callbackRequest] = await Promise.all([
      page.waitForResponse((r) => r.url().endsWith('/oauth/authorize') && r.request().method() === 'POST'),
      page.waitForRequest((r) => r.isNavigationRequest() && r.url().startsWith(`${redirectUri}?`), { timeout: 20_000 }),
      page.getByRole('button', { name: 'Разрешить' }).click(),
    ])
    expect(approveResponse.status()).toBe(303)
    const location = approveResponse.headers()['location'] ?? ''
    const callbackUrl = new URL(location)
    expect(callbackUrl.origin + callbackUrl.pathname).toBe(redirectUri)
    expect(callbackUrl.searchParams.get('state')).toBe(state)
    expect(callbackUrl.searchParams.get('iss')).toBe(url)
    const code = callbackUrl.searchParams.get('code') ?? ''
    expect(code).not.toBe('')
    expect(callbackRequest.url()).toBe(location)

    // 3. Обмен кода на токен (без resource, как ChatGPT).
    const tokenRes = await page.request.post(`${url}/oauth/token`, {
      form: {
        grant_type: 'authorization_code',
        code,
        redirect_uri: redirectUri,
        client_id: clientId,
        code_verifier: verifier,
      },
    })
    expect(tokenRes.ok(), `token: ${tokenRes.status()} ${await tokenRes.text()}`).toBeTruthy()
    const tokenJson = await tokenRes.json() as { access_token?: string; refresh_token?: string; token_type?: string; scope?: string }
    expect(tokenJson.access_token).toBeTruthy()
    expect(tokenJson.refresh_token).toBeTruthy()
    expect(tokenJson.token_type).toBe('Bearer')
    expect(String(tokenJson.scope ?? '')).toContain('mcp:read')
    expect(String(tokenJson.scope ?? '')).toContain('mcp:system:read')
    const accessToken = String(tokenJson.access_token)

    const headers = { Authorization: `Bearer ${accessToken}`, Accept: mcpAccept, 'Content-Type': 'application/json' }

    // 4. MCP initialize, tools/list, tools/call.
    const initRes = await page.request.post(`${url}/mcp`, {
      headers,
      data: { jsonrpc: '2.0', id: 1, method: 'initialize', params: { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 'staging-qa', version: '1' } } },
    })
    expect(initRes.ok(), `initialize: ${initRes.status()} ${await initRes.text()}`).toBeTruthy()
    const initJson = await initRes.json() as { result?: { serverInfo?: { name?: string } } }
    expect(initJson.result?.serverInfo?.name).toBeTruthy()

    const listRes = await page.request.post(`${url}/mcp`, {
      headers,
      data: { jsonrpc: '2.0', id: 2, method: 'tools/list', params: {} },
    })
    expect(listRes.ok(), `tools/list: ${listRes.status()} ${await listRes.text()}`).toBeTruthy()
    const listJson = await listRes.json() as { result?: { tools?: Array<{ name?: string }> } }
    const toolNames = (listJson.result?.tools ?? []).map((t) => String(t.name ?? ''))
    expect(toolNames).toContain('get_application_version')
    expect(toolNames).toContain('get_system_status')

    for (const [id, name] of [[3, 'get_application_version'], [4, 'get_system_status']] as const) {
      const callRes = await page.request.post(`${url}/mcp`, {
        headers,
        data: { jsonrpc: '2.0', id, method: 'tools/call', params: { name, arguments: {} } },
      })
      expect(callRes.ok(), `tools/call ${name}: ${callRes.status()} ${await callRes.text()}`).toBeTruthy()
      const callJson = await callRes.json() as { error?: unknown; result?: { isError?: boolean } }
      expect(callJson.error, `tools/call ${name} error`).toBeUndefined()
      expect(Boolean(callJson.result?.isError), `tools/call ${name} isError`).toBeFalsy()
    }

    // 5. Отзыв токена владельцем; после отзыва MCP отвечает 401.
    const revokeRes = await page.request.post(`${url}/oauth/revoke`, {
      form: { token: accessToken, client_id: clientId },
    })
    expect(revokeRes.status()).toBe(200)
    const revoked = await page.request.post(`${url}/mcp`, {
      headers,
      data: { jsonrpc: '2.0', id: 5, method: 'tools/list', params: {} },
    })
    expect(revoked.status(), 'MCP после отзыва токена').toBe(401)
  })
})
