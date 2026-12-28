import { expect, test, type APIRequestContext } from '@playwright/test'
import { createHash, generateKeyPairSync, randomBytes, sign as signData, type KeyObject } from 'node:crypto'
import { appendFileSync } from 'node:fs'
import { adminCredentials, apiAdmin, qaMeta, stagingUrl } from './helpers'

const QA_PREFIX = 'QA Staging OAuth'
const MCP_ACCEPT = 'application/json, text/event-stream'
const REDIRECT_URI = 'https://chatgpt.com/connector_platform_oauth_redirect'
const REVOKE_ASSERTION_TYPE = 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer'

function base64Url(buffer: Buffer | string): string {
  return Buffer.from(buffer).toString('base64').replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '')
}

function pkce(): { verifier: string; challenge: string } {
  const verifier = base64Url(randomBytes(32))
  const challenge = base64Url(createHash('sha256').update(verifier).digest())
  return { verifier, challenge }
}

function newStamp(kind: string): string {
  return `${kind}-${Date.now()}-${randomBytes(4).toString('hex')}`
}

/** Безопасная причина для отчёта: только этап и HTTP-статус, без тел и секретов. */
function safeStatus(stage: string, status: number): string {
  return `${stage}: HTTP ${status}`
}

async function safeOAuthError(res: { json: () => Promise<unknown> }): Promise<string> {
  try {
    const body = await res.json() as { error?: unknown }
    const code = typeof body?.error === 'string' ? body.error : ''
    return /^[a-z_]{1,40}$/.test(code) ? code : 'unknown'
  } catch {
    return 'unknown'
  }
}

interface OAuthClientLogEntry {
  kind: 'dcr' | 'cimd'
  client_id: string
  name: string
  stamp: string
  fixture_id?: string
  created_at: string
}

/** Журнал для восстановительной очистки после прерванного workflow. */
function logOAuthClient(entry: OAuthClientLogEntry): void {
  const logPath = process.env.QA_OAUTH_LOG || 'qa-oauth-clients.jsonl'
  try {
    appendFileSync(logPath, JSON.stringify(entry) + '\n', 'utf8')
  } catch {
    // Ошибка журнала не скрывает исход теста: клиент всё равно удаляется в finally.
  }
}

async function adminHeaders(request: APIRequestContext, url: string): Promise<Record<string, string>> {
  return apiAdmin(request, url)
}

async function findAdminClient(
  request: APIRequestContext,
  url: string,
  headers: Record<string, string>,
  clientId: string,
): Promise<{ id: number; name: string } | null> {
  const res = await request.get(`${url}/api/v1/admin/oauth/clients`, { headers })
  if (!res.ok()) return null
  const body = await res.json() as { data?: Array<{ id?: number; name?: string; client_id?: string }> }
  const row = (body.data ?? []).find((c) => String(c.client_id ?? '') === clientId)
  if (!row) return null
  return { id: Number(row.id), name: String(row.name ?? '') }
}

/**
 * Удалить ТОЛЬКО созданного этим тестом QA-клиента через админский API.
 * Админский deleteClient отзывает все его токены, удаляет согласия, коды и
 * клиента. Чужой/реальный клиент не удаляется: имя обязано начинаться с QA_PREFIX.
 */
async function deleteQaClient(
  request: APIRequestContext,
  url: string,
  clientId: string,
  headers: Record<string, string>,
): Promise<string[]> {
  const failures: string[] = []
  const found = await findAdminClient(request, url, headers, clientId)
  if (!found) return failures
  if (!found.name.startsWith(QA_PREFIX)) {
    failures.push('refuse to delete non-QA client')
    return failures
  }
  const del = await request.delete(`${url}/api/v1/admin/oauth/clients/${found.id}`, { headers })
  if (!del.ok()) failures.push(`delete client ${safeStatus('cleanup', del.status())}`)
  const after = await findAdminClient(request, url, headers, clientId)
  if (after) failures.push('client still present after delete')
  return failures
}

async function deleteQaFixture(
  request: APIRequestContext,
  url: string,
  fixtureId: string,
  headers: Record<string, string>,
): Promise<string[]> {
  if (!/^[a-f0-9]{32}$/.test(fixtureId)) return ['invalid fixture id']
  const del = await request.delete(`${url}/api/v1/admin/oauth/qa-fixture/${fixtureId}`, { headers })
  return del.ok() ? [] : [`delete fixture ${safeStatus('cleanup', del.status())}`]
}

async function revokeWithNone(
  request: APIRequestContext,
  url: string,
  clientId: string,
  token: string,
): Promise<string | null> {
  const res = await request.post(`${url}/oauth/revoke`, { form: { token, client_id: clientId } })
  return res.status() === 200 ? null : `revoke ${safeStatus('cleanup', res.status())}`
}

function clientAssertion(
  clientId: string,
  kid: string,
  privateKey: KeyObject,
  issuer: string,
): string {
  const now = Math.floor(Date.now() / 1000)
  const header = base64Url(JSON.stringify({ alg: 'RS256', kid, typ: 'JWT' }))
  const payload = base64Url(JSON.stringify({
    iss: clientId,
    sub: clientId,
    aud: issuer,
    jti: `qa-${randomBytes(16).toString('hex')}`,
    iat: now,
    exp: now + 300,
  }))
  const signature = signData('RSA-SHA256', Buffer.from(`${header}.${payload}`), privateKey)
  return `${header}.${payload}.${base64Url(signature)}`
}

async function revokeWithAssertion(
  request: APIRequestContext,
  url: string,
  clientId: string,
  kid: string,
  privateKey: KeyObject,
  token: string,
): Promise<string | null> {
  const res = await request.post(`${url}/oauth/revoke`, {
    form: {
      token,
      client_id: clientId,
      client_assertion_type: REVOKE_ASSERTION_TYPE,
      client_assertion: clientAssertion(clientId, kid, privateKey, url),
    },
  })
  return res.status() === 200 ? null : `revoke ${safeStatus('cleanup', res.status())}`
}

async function browserLoginAndApprove(
  page: import('@playwright/test').Page,
  authorizeUrl: string,
  email: string,
  password: string,
  state: string,
  redirectUri: string,
): Promise<{ code: string; approveStatus: number }> {
  const loginResponse = await page.goto(authorizeUrl)
  expect(loginResponse?.status(), 'authorize page').toBe(200)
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
  expect(approveResponse.status(), 'approve redirect status').toBe(303)
  const location = approveResponse.headers()['location'] ?? ''
  expect(location !== '', 'callback location present').toBe(true)
  const callbackUrl = new URL(location)
  const expectedRedirect = new URL(redirectUri)
  expect(
    callbackUrl.origin === expectedRedirect.origin && callbackUrl.pathname === expectedRedirect.pathname,
    'callback redirect_uri mismatch',
  ).toBe(true)
  expect(callbackUrl.searchParams.get('state') === state, 'callback state mismatch').toBe(true)
  expect(callbackUrl.searchParams.get('iss') === stagingUrl(), 'callback iss mismatch').toBe(true)
  const code = callbackUrl.searchParams.get('code') ?? ''
  expect(code !== '', 'callback code present').toBe(true)
  expect(callbackRequest.url() === location, 'browser navigated to callback').toBe(true)
  return { code, approveStatus: approveResponse.status() }
}

async function mcpPost(
  request: APIRequestContext,
  url: string,
  accessToken: string,
  payload: Record<string, unknown>,
): Promise<{ status: number; json: Record<string, unknown> }> {
  const res = await request.post(`${url}/mcp`, {
    headers: { Authorization: `Bearer ${accessToken}`, Accept: MCP_ACCEPT, 'Content-Type': 'application/json' },
    data: payload,
  })
  let json: Record<string, unknown> = {}
  try { json = await res.json() as Record<string, unknown> } catch { json = {} }
  return { status: res.status(), json }
}

/**
 * oauth — проверка MCP/OAuth 2.1 на уже установленном staging.
 *
 * Каждый тест независим. Полные сценарии используют уникальные метки, пишут
 * журнал для восстановительной очистки и удаляют созданные клиентов/токены в
 * try/finally через административный API. Trace и скриншоты при падении
 * отключены (см. playwright.staging.config.ts); отчёт содержит только этап,
 * HTTP-статус и безопасную причину, без секретов.
 */
test.describe('staging oauth / MCP diagnostics', () => {
  test.skip(!stagingUrl(), 'QA_BASE_URL / STAGING_URL не заданы')

  test('[staging-oauth.metadata] @staging-oauth MCP metadata declares CIMD, private_key_jwt, PKCE S256 and protected resource', async ({ request }, info) => {
    const url = stagingUrl()
    qaMeta(info, {
      id: 'staging-oauth.metadata',
      url: `${url}/.well-known/oauth-authorization-server`,
      expected: 'OAuth metadata объявляют CIMD, none/private_key_jwt, PKCE S256, signing alg RS256 и protected resource',
    })

    const asRes = await request.get(`${url}/.well-known/oauth-authorization-server`)
    expect(asRes.ok(), `OAuth AS metadata: ${safeStatus('metadata', asRes.status())}`).toBeTruthy()
    const as = await asRes.json() as Record<string, unknown>
    expect(as.issuer).toBe(url)
    expect(as.authorization_endpoint).toBe(`${url}/oauth/authorize`)
    expect(as.token_endpoint).toBe(`${url}/oauth/token`)
    expect(as.registration_endpoint).toBe(`${url}/oauth/register`)
    expect(as.revocation_endpoint).toBe(`${url}/oauth/revoke`)
    expect(as.code_challenge_methods_supported).toEqual(['S256'])
    expect(as.token_endpoint_auth_methods_supported).toEqual(expect.arrayContaining(['none', 'private_key_jwt']))
    expect(as.token_endpoint_auth_signing_alg_values_supported).toEqual(['RS256'])
    expect(as.revocation_endpoint_auth_methods_supported).toEqual(expect.arrayContaining(['none', 'private_key_jwt']))
    expect(as.revocation_endpoint_auth_signing_alg_values_supported).toEqual(['RS256'])
    expect(as.client_id_metadata_document_supported, 'CIMD должен быть включён на стенде').toBe(true)
    expect(as.scopes_supported).toEqual(expect.arrayContaining(['mcp:read', 'mcp:system:read', 'offline_access']))

    const prRes = await request.get(`${url}/.well-known/oauth-protected-resource`)
    expect(prRes.ok(), `OAuth PR metadata: ${safeStatus('metadata', prRes.status())}`).toBeTruthy()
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
      headers: { Accept: MCP_ACCEPT, 'Content-Type': 'application/json' },
      data: { jsonrpc: '2.0', id: 1, method: 'tools/list', params: {} },
    })
    expect(mcp.status(), safeStatus('mcp-unauthenticated', mcp.status())).toBe(401)
    const challenge = mcp.headers()['www-authenticate'] ?? ''
    expect(/^Bearer\s/i.test(challenge)).toBe(true)
    expect(challenge.includes(`${url}/.well-known/oauth-protected-resource`)).toBe(true)

    const headers = await apiAdmin(request, url)
    const diag = await request.get(`${url}/api/v1/admin/qa/report`, { headers })
    expect(diag.ok(), safeStatus('qa-report', diag.status())).toBeTruthy()
    const report = await diag.json() as { version?: unknown; database?: unknown; routes?: unknown }
    expect(report.version).toBeTruthy()
    expect(report.database).toBeTruthy()
    expect(report.routes).toBeTruthy()
  })

  test('[staging-oauth.full-flow] @staging-oauth full OAuth authorization, token exchange and MCP initialize/tools/list/tools/call on installed staging', async ({ page, request }, info) => {
    const url = stagingUrl()
    const state = `staging-qa-${randomBytes(6).toString('hex')}`
    const { email, password } = adminCredentials()
    const stamp = newStamp('dcr')
    const clientName = `${QA_PREFIX} DCR ${stamp}`
    let clientId = ''
    let headers: Record<string, string> = {}
    const issuedTokens: string[] = []
    let stage = 'register'
    qaMeta(info, {
      id: 'staging-oauth.full-flow',
      url: `${url}/mcp`,
      expected: 'DCR → authorize/consent 303 → token → MCP initialize, tools/list, tools/call → revoke → 401; тестовые данные очищены',
    })

    try {
      // 1. DCR публичного клиента (как у ChatGPT), эфемерный и с уникальной меткой.
      const regRes = await request.post(`${url}/oauth/register`, {
        data: {
          client_name: clientName,
          redirect_uris: [REDIRECT_URI],
          grant_types: ['authorization_code', 'refresh_token'],
          response_types: ['code'],
          token_endpoint_auth_method: 'none',
        },
      })
      expect(regRes.status(), safeStatus('register', regRes.status())).toBe(201)
      const reg = await regRes.json() as { client_id?: string }
      clientId = String(reg.client_id ?? '')
      expect(clientId !== '', 'register client_id present').toBe(true)
      logOAuthClient({ kind: 'dcr', client_id: clientId, name: clientName, stamp, created_at: new Date().toISOString() })

      const { verifier, challenge } = pkce()
      const authorizeUrl = `${url}/oauth/authorize?` + new URLSearchParams({
        client_id: clientId,
        redirect_uri: REDIRECT_URI,
        response_type: 'code',
        code_challenge: challenge,
        code_challenge_method: 'S256',
        resource: `${url}/mcp`,
        scope: 'mcp:read mcp:system:read offline_access',
        state,
      }).toString()

      // 2. Вход администратора и экран согласия (браузерный поток).
      stage = 'authorize'
      const { code } = await browserLoginAndApprove(page, authorizeUrl, email, password, state, REDIRECT_URI)

      // 3. Обмен кода на токен (без resource, как ChatGPT).
      stage = 'token'
      const tokenRes = await request.post(`${url}/oauth/token`, {
        form: {
          grant_type: 'authorization_code',
          code,
          redirect_uri: REDIRECT_URI,
          client_id: clientId,
          code_verifier: verifier,
        },
      })
      expect(tokenRes.status(), safeStatus('token', tokenRes.status())).toBe(200)
      const tokenJson = await tokenRes.json() as { access_token?: string; refresh_token?: string; token_type?: string; scope?: string }
      const accessToken = String(tokenJson.access_token ?? '')
      const refreshToken = String(tokenJson.refresh_token ?? '')
      expect(accessToken !== '', 'access_token present').toBe(true)
      expect(refreshToken !== '', 'refresh_token present').toBe(true)
      issuedTokens.push(accessToken, refreshToken)
      expect(tokenJson.token_type).toBe('Bearer')
      expect(String(tokenJson.scope ?? '').includes('mcp:read')).toBe(true)
      expect(String(tokenJson.scope ?? '').includes('mcp:system:read')).toBe(true)

      // 4. MCP initialize, tools/list, tools/call.
      stage = 'mcp-initialize'
      const init = await mcpPost(request, url, accessToken, {
        jsonrpc: '2.0', id: 1, method: 'initialize',
        params: { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 'staging-qa', version: '1' } },
      })
      expect(init.status, safeStatus('initialize', init.status)).toBe(200)
      const initResult = init.json.result as { serverInfo?: { name?: string } } | undefined
      expect(Boolean(initResult?.serverInfo?.name), 'initialize serverInfo').toBe(true)

      stage = 'mcp-tools-list'
      const list = await mcpPost(request, url, accessToken, { jsonrpc: '2.0', id: 2, method: 'tools/list', params: {} })
      expect(list.status, safeStatus('tools/list', list.status)).toBe(200)
      const tools = ((list.json.result as { tools?: Array<{ name?: string }> } | undefined)?.tools ?? [])
      const names = tools.map((t) => String(t.name ?? ''))
      expect(names.includes('get_application_version'), 'tool get_application_version').toBe(true)
      expect(names.includes('get_system_status'), 'tool get_system_status').toBe(true)

      for (const [id, name] of [[3, 'get_application_version'], [4, 'get_system_status']] as const) {
        stage = `mcp-tools-call-${name}`
        const call = await mcpPost(request, url, accessToken, {
          jsonrpc: '2.0', id, method: 'tools/call', params: { name, arguments: {} },
        })
        expect(call.status, safeStatus(`tools/call ${name}`, call.status)).toBe(200)
        expect(call.json.error, `tools/call ${name} JSON-RPC error`).toBeUndefined()
        expect(Boolean((call.json.result as { isError?: boolean } | undefined)?.isError), `tools/call ${name} isError`).toBe(false)
      }

      // 5. Отзыв токена владельцем; после отзыва MCP отвечает 401.
      stage = 'revoke'
      const revokeRes = await request.post(`${url}/oauth/revoke`, { form: { token: accessToken, client_id: clientId } })
      expect(revokeRes.status(), safeStatus('revoke', revokeRes.status())).toBe(200)
      stage = 'mcp-after-revoke'
      const revoked = await mcpPost(request, url, accessToken, { jsonrpc: '2.0', id: 5, method: 'tools/list', params: {} })
      expect(revoked.status, safeStatus('mcp-after-revoke', revoked.status)).toBe(401)
      stage = 'done'
    } finally {
      const failures: string[] = []
      if (clientId !== '') {
        try { headers = headers.Authorization ? headers : await adminHeaders(request, url) } catch { failures.push('admin login for cleanup failed') }
        // Явный отзыв выданных access/refresh токенов.
        for (const token of issuedTokens) {
          try {
            const failure = await revokeWithNone(request, url, clientId, token)
            if (failure) failures.push(failure)
          } catch { failures.push('revoke request failed') }
        }
        if (headers.Authorization) {
          try { failures.push(...await deleteQaClient(request, url, clientId, headers)) } catch { failures.push('client cleanup failed') }
        }
      }
      if (failures.length > 0) {
        throw new Error(`OAuth QA cleanup failed after stage ${stage}: ${failures.join('; ')}`)
      }
    }
  })

  test('[staging-oauth.repeat-consent] @staging-oauth repeat authorization of one client reuses saved consent without consent screen and with MCP tools', async ({ page, request }, info) => {
    const url = stagingUrl()
    const { email, password } = adminCredentials()
    const stamp = newStamp('consent')
    const clientName = `${QA_PREFIX} Consent ${stamp}`
    let clientId = ''
    let headers: Record<string, string> = {}
    const issuedTokens: string[] = []
    let stage = 'register'
    qaMeta(info, {
      id: 'staging-oauth.repeat-consent',
      url: `${url}/mcp`,
      expected: 'Первый вход: consent 303 → token → MCP. Повторный вход того же клиента в чистом контексте: login POST 303 → GET nonce 303 сразу на callback без экрана согласия → token → MCP initialize/tools/list/tools/call; очистка',
    })

    const authorizeUrlFor = (challenge: string, state: string): string => `${url}/oauth/authorize?` + new URLSearchParams({
      client_id: clientId,
      redirect_uri: REDIRECT_URI,
      response_type: 'code',
      code_challenge: challenge,
      code_challenge_method: 'S256',
      resource: `${url}/mcp`,
      scope: 'mcp:read offline_access',
      state,
    }).toString()

    const exchangeCode = async (code: string, verifier: string): Promise<{ accessToken: string; refreshToken: string }> => {
      const tokenRes = await request.post(`${url}/oauth/token`, {
        form: {
          grant_type: 'authorization_code',
          code,
          redirect_uri: REDIRECT_URI,
          client_id: clientId,
          code_verifier: verifier,
        },
      })
      if (tokenRes.status() !== 200) {
        expect(tokenRes.status(), `${safeStatus('token', tokenRes.status())} ${await safeOAuthError(tokenRes)}`).toBe(200)
      }
      const tokenJson = await tokenRes.json() as { access_token?: string; refresh_token?: string; token_type?: string }
      const accessToken = String(tokenJson.access_token ?? '')
      const refreshToken = String(tokenJson.refresh_token ?? '')
      expect(accessToken !== '', 'access_token present').toBe(true)
      expect(refreshToken !== '', 'refresh_token present').toBe(true)
      expect(tokenJson.token_type).toBe('Bearer')
      issuedTokens.push(accessToken, refreshToken)
      return { accessToken, refreshToken }
    }

    try {
      stage = 'register'
      const regRes = await request.post(`${url}/oauth/register`, {
        data: {
          client_name: clientName,
          redirect_uris: [REDIRECT_URI],
          grant_types: ['authorization_code', 'refresh_token'],
          response_types: ['code'],
          token_endpoint_auth_method: 'none',
          scope: 'mcp:read offline_access',
        },
      })
      expect(regRes.status(), safeStatus('register', regRes.status())).toBe(201)
      clientId = String(((await regRes.json()) as { client_id?: string }).client_id ?? '')
      expect(clientId !== '', 'register client_id present').toBe(true)
      logOAuthClient({ kind: 'dcr', client_id: clientId, name: clientName, stamp, created_at: new Date().toISOString() })

      // 1. Первое подключение: экран согласия, реальный клик «Разрешить», 303 на callback.
      stage = 'first-authorize'
      const firstState = `staging-first-${randomBytes(6).toString('hex')}`
      const first = pkce()
      const { code: firstCode } = await browserLoginAndApprove(
        page, authorizeUrlFor(first.challenge, firstState), email, password, firstState, REDIRECT_URI,
      )
      stage = 'first-token'
      const firstTokens = await exchangeCode(firstCode, first.verifier)
      stage = 'first-mcp-initialize'
      const init = await mcpPost(request, url, firstTokens.accessToken, {
        jsonrpc: '2.0', id: 1, method: 'initialize',
        params: { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 'staging-qa-repeat', version: '1' } },
      })
      expect(init.status, safeStatus('initialize', init.status)).toBe(200)
      expect(Boolean((init.json.result as { serverInfo?: { name?: string } } | undefined)?.serverInfo?.name), 'initialize serverInfo').toBe(true)

      // 2. Повторное подключение того же клиента в чистом браузерном контексте
      // без cookie сессии: после входа сохранённое согласие используется
      // автоматически, GET nonce отвечает 303 сразу на callback без экрана согласия.
      const freshContext = await page.context().browser()!.newContext({
        ignoreHTTPSErrors: /^https:\/\/(127\.0\.0\.1|localhost)(:\d+)?(\/|$)/.test(url),
      })
      const freshPage = await freshContext.newPage()
      try {
        stage = 'repeat-login-page'
        const repeatState = `staging-repeat-${randomBytes(6).toString('hex')}`
        const repeat = pkce()
        const repeatPage = await freshPage.goto(authorizeUrlFor(repeat.challenge, repeatState))
        expect(repeatPage?.status(), safeStatus('repeat-login-page', repeatPage?.status() ?? 0)).toBe(200)
        const repeatCsp = repeatPage?.headers()['content-security-policy'] ?? ''
        expect(repeatCsp.includes("form-action 'self' https://chatgpt.com;"), 'login CSP allows verified callback origin').toBe(true)
        expect(repeatCsp.includes('form-action *'), 'login CSP has no wildcard').toBe(false)
        expect(repeatPage?.headers()['cross-origin-opener-policy']).toBe('unsafe-none')

        await freshPage.locator('#email').fill(email)
        await freshPage.locator('#password').fill(password)
        const [loginPost, autoApprove, callbackRequest] = await Promise.all([
          freshPage.waitForResponse((r) => r.url().endsWith('/oauth/authorize/login') && r.request().method() === 'POST'),
          freshPage.waitForResponse((r) => /\/oauth\/authorize\?nonce=[a-f0-9]{32}$/.test(r.url()) && r.request().method() === 'GET'),
          freshPage.waitForRequest((r) => r.isNavigationRequest() && r.url().startsWith(`${REDIRECT_URI}?`), { timeout: 20_000 }),
          freshPage.getByRole('button', { name: 'Войти и продолжить' }).click(),
        ])
        expect(loginPost.status(), safeStatus('repeat-login', loginPost.status())).toBe(303)
        expect(loginPost.headers()['location'] ?? '').toMatch(/\/oauth\/authorize\?nonce=[a-f0-9]{32}$/)
        expect(autoApprove.status(), safeStatus('repeat-auto-approve', autoApprove.status())).toBe(303)
        expect(autoApprove.headers()['cache-control'] ?? '').toContain('no-store')
        expect(autoApprove.headers()['cross-origin-opener-policy']).toBe('unsafe-none')
        const autoLocation = autoApprove.headers()['location'] ?? ''
        expect(callbackRequest.url(), 'browser navigated to auto-approved callback').toBe(autoLocation)
        const callbackUrl = new URL(autoLocation)
        const expectedRedirect = new URL(REDIRECT_URI)
        expect(
          callbackUrl.origin === expectedRedirect.origin && callbackUrl.pathname === expectedRedirect.pathname,
          'repeat callback redirect_uri mismatch',
        ).toBe(true)
        expect(callbackUrl.searchParams.get('state'), 'repeat callback state mismatch').toBe(repeatState)
        expect(callbackUrl.searchParams.get('iss'), 'repeat callback iss mismatch').toBe(url)
        const repeatCode = callbackUrl.searchParams.get('code') ?? ''
        expect(repeatCode !== '', 'repeat callback code present').toBe(true)

        stage = 'repeat-token'
        const repeatTokens = await exchangeCode(repeatCode, repeat.verifier)

        stage = 'repeat-mcp-tools-list'
        const list = await mcpPost(request, url, repeatTokens.accessToken, { jsonrpc: '2.0', id: 2, method: 'tools/list', params: {} })
        expect(list.status, safeStatus('tools/list', list.status)).toBe(200)
        const names = (((list.json.result as { tools?: Array<{ name?: string }> } | undefined)?.tools ?? [])).map((t) => String(t.name ?? ''))
        expect(names.includes('get_application_version'), 'tool get_application_version').toBe(true)

        stage = 'repeat-mcp-tools-call'
        const call = await mcpPost(request, url, repeatTokens.accessToken, {
          jsonrpc: '2.0', id: 3, method: 'tools/call', params: { name: 'get_application_version', arguments: {} },
        })
        expect(call.status, safeStatus('tools/call', call.status)).toBe(200)
        expect(call.json.error, 'tools/call JSON-RPC error').toBeUndefined()
        expect(Boolean((call.json.result as { isError?: boolean } | undefined)?.isError), 'tools/call isError').toBe(false)
        stage = 'done'
      } finally {
        await freshContext.close()
      }
    } finally {
      const failures: string[] = []
      if (clientId !== '') {
        try { headers = await adminHeaders(request, url) } catch { failures.push('admin login for cleanup failed') }
        for (const token of issuedTokens) {
          try {
            const failure = await revokeWithNone(request, url, clientId, token)
            if (failure) failures.push(failure)
          } catch { failures.push('revoke request failed') }
        }
        if (headers.Authorization) {
          try { failures.push(...await deleteQaClient(request, url, clientId, headers)) } catch { failures.push('client cleanup failed') }
        }
      }
      if (failures.length > 0) {
        throw new Error(`OAuth QA cleanup failed after stage ${stage}: ${failures.join('; ')}`)
      }
    }
  })

  test('[staging-oauth.cimd-private-key-jwt] @staging-oauth CIMD + private_key_jwt full flow with ephemeral QA keys, JWKS rotation and cleanup', async ({ page, request }, info) => {
    const url = stagingUrl()
    const { email, password } = adminCredentials()
    const stamp = newStamp('cimd')
    const clientName = `${QA_PREFIX} CIMD ${stamp}`
    const kid = `qa-${randomBytes(6).toString('hex')}`
    let clientId = ''
    let jwksUri = ''
    let fixtureId = ''
    let admin: Record<string, string> = {}
    const issuedTokens: string[] = []
    const allTokens: string[] = []
    let stage = 'admin-login'
    qaMeta(info, {
      id: 'staging-oauth.cimd-private-key-jwt',
      url: `${url}/mcp`,
      expected: 'CIMD + private_key_jwt: discovery, загрузка CIMD/JWKS, consent 303, PKCE, token, MCP initialize/tools/list/tools/call, ротация refresh, отзыв, 401, очистка',
    })

    const { publicKey, privateKey } = generateKeyPairSync('rsa', { modulusLength: 2048 })
    const publicJwk = publicKey.export({ format: 'jwk' }) as { kty?: string; n?: string; e?: string }
    expect(publicJwk.kty === 'RSA' && Boolean(publicJwk.n) && Boolean(publicJwk.e), 'ephemeral RSA JWK generated').toBe(true)

    try {
      admin = await adminHeaders(request, url)

      // 1-5. Эфемерный тестовый CIMD-документ и JWKS на самом стенде.
      stage = 'qa-fixture'
      const fixtureRes = await request.post(`${url}/api/v1/admin/oauth/qa-fixture`, {
        headers: admin,
        data: {
          stamp,
          redirect_uris: [REDIRECT_URI],
          jwks: [{ kty: 'RSA', kid, n: publicJwk.n, e: publicJwk.e }],
        },
      })
      expect(fixtureRes.status(), safeStatus('qa-fixture', fixtureRes.status())).toBe(201)
      const fixture = await fixtureRes.json() as { data?: { id?: string; client_id?: string; jwks_uri?: string } }
      fixtureId = String(fixture.data?.id ?? '')
      clientId = String(fixture.data?.client_id ?? '')
      jwksUri = String(fixture.data?.jwks_uri ?? '')
      expect(/^[a-f0-9]{32}$/.test(fixtureId), 'fixture id present').toBe(true)
      expect(clientId.startsWith(`${url}/oauth/qa-fixtures/`), 'fixture client_id URL').toBe(true)
      expect(jwksUri.startsWith(`${url}/oauth/qa-fixtures/`), 'fixture jwks_uri URL').toBe(true)
      logOAuthClient({ kind: 'cimd', client_id: clientId, fixture_id: fixtureId, name: clientName, stamp, created_at: new Date().toISOString() })

      // 1-2. Protected Resource Metadata и Authorization Server Metadata.
      stage = 'discovery'
      const prRes = await request.get(`${url}/.well-known/oauth-protected-resource`)
      expect(prRes.ok(), safeStatus('protected-resource-metadata', prRes.status())).toBeTruthy()
      const pr = await prRes.json() as { resource?: string; authorization_servers?: string[] }
      expect(pr.resource).toBe(`${url}/mcp`)
      expect(pr.authorization_servers).toEqual([url])

      const asRes = await request.get(`${url}/.well-known/oauth-authorization-server`)
      expect(asRes.ok(), safeStatus('authorization-server-metadata', asRes.status())).toBeTruthy()
      const as = await asRes.json() as Record<string, unknown>
      expect(as.issuer).toBe(url)
      // 3. Объявление поддержки CIMD и private_key_jwt.
      expect(as.client_id_metadata_document_supported, 'CIMD advertised').toBe(true)
      expect(as.token_endpoint_auth_methods_supported).toEqual(expect.arrayContaining(['private_key_jwt']))
      expect(as.token_endpoint_auth_signing_alg_values_supported).toEqual(['RS256'])
      expect(as.revocation_endpoint_auth_methods_supported).toEqual(expect.arrayContaining(['private_key_jwt']))
      expect(as.revocation_endpoint_auth_signing_alg_values_supported).toEqual(['RS256'])

      // 4-5. Загрузка и проверка CIMD-документа защищённым загрузчиком.
      stage = 'cimd-probe'
      const probeRes = await request.post(`${url}/api/v1/admin/oauth/cimd/probe`, { headers: admin, data: { url: clientId } })
      expect(probeRes.status(), safeStatus('cimd-probe', probeRes.status())).toBe(200)
      const probe = (await probeRes.json() as { data?: { loaded?: boolean; document_valid?: boolean; auth_method?: string; jwks_uri_present?: boolean; stage?: string; error?: string } }).data ?? {}
      expect(probe.loaded === true && probe.document_valid === true, `CIMD probe stage ${String(probe.stage ?? probe.error ?? 'unknown')}`).toBe(true)
      expect(probe.auth_method).toBe('private_key_jwt')
      expect(probe.jwks_uri_present).toBe(true)

      // 6-8. Вход, согласие, HTTP 303, callback, PKCE S256.
      const { verifier, challenge } = pkce()
      const state = `staging-cimd-${randomBytes(6).toString('hex')}`
      const authorizeUrl = `${url}/oauth/authorize?` + new URLSearchParams({
        client_id: clientId,
        redirect_uri: REDIRECT_URI,
        response_type: 'code',
        code_challenge: challenge,
        code_challenge_method: 'S256',
        resource: `${url}/mcp`,
        scope: 'mcp:read mcp:system:read offline_access',
        state,
      }).toString()
      stage = 'authorize'
      const { code } = await browserLoginAndApprove(page, authorizeUrl, email, password, state, REDIRECT_URI)

      // 9-10. private_key_jwt и обмен кода на токен.
      stage = 'token'
      const tokenRes = await request.post(`${url}/oauth/token`, {
        form: {
          grant_type: 'authorization_code',
          code,
          redirect_uri: REDIRECT_URI,
          client_id: clientId,
          code_verifier: verifier,
          client_assertion_type: REVOKE_ASSERTION_TYPE,
          client_assertion: clientAssertion(clientId, kid, privateKey, url),
        },
      })
      if (tokenRes.status() !== 200) {
        expect(tokenRes.status(), `${safeStatus('token', tokenRes.status())} ${await safeOAuthError(tokenRes)}`).toBe(200)
      }
      const tokenJson = await tokenRes.json() as { access_token?: string; refresh_token?: string; token_type?: string; scope?: string }
      let accessToken = String(tokenJson.access_token ?? '')
      const firstRefresh = String(tokenJson.refresh_token ?? '')
      expect(accessToken !== '', 'access_token present').toBe(true)
      expect(firstRefresh !== '', 'refresh_token present').toBe(true)
      expect(tokenJson.token_type).toBe('Bearer')
      expect(String(tokenJson.scope ?? '').includes('mcp:system:read')).toBe(true)
      issuedTokens.push(accessToken, firstRefresh)
      allTokens.push(accessToken, firstRefresh)

      // 11-13. MCP initialize, tools/list, tools/call (безопасный инструмент чтения).
      stage = 'mcp-initialize'
      const init = await mcpPost(request, url, accessToken, {
        jsonrpc: '2.0', id: 1, method: 'initialize',
        params: { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 'staging-qa-cimd', version: '1' } },
      })
      expect(init.status, safeStatus('initialize', init.status)).toBe(200)
      expect(Boolean((init.json.result as { serverInfo?: { name?: string } } | undefined)?.serverInfo?.name), 'initialize serverInfo').toBe(true)

      stage = 'mcp-tools-list'
      const list = await mcpPost(request, url, accessToken, { jsonrpc: '2.0', id: 2, method: 'tools/list', params: {} })
      expect(list.status, safeStatus('tools/list', list.status)).toBe(200)
      const names = (((list.json.result as { tools?: Array<{ name?: string }> } | undefined)?.tools ?? [])).map((t) => String(t.name ?? ''))
      expect(names.includes('get_application_version'), 'safe read tool present').toBe(true)

      stage = 'mcp-tools-call'
      const call = await mcpPost(request, url, accessToken, {
        jsonrpc: '2.0', id: 3, method: 'tools/call', params: { name: 'get_application_version', arguments: {} },
      })
      expect(call.status, safeStatus('tools/call', call.status)).toBe(200)
      expect(call.json.error, 'tools/call JSON-RPC error').toBeUndefined()
      expect(Boolean((call.json.result as { isError?: boolean } | undefined)?.isError), 'tools/call isError').toBe(false)

      // 14-15. Ротация refresh token; старый refresh отклоняется.
      stage = 'refresh-rotate'
      const refreshRes = await request.post(`${url}/oauth/token`, {
        form: {
          grant_type: 'refresh_token',
          client_id: clientId,
          refresh_token: firstRefresh,
          client_assertion_type: REVOKE_ASSERTION_TYPE,
          client_assertion: clientAssertion(clientId, kid, privateKey, url),
        },
      })
      if (refreshRes.status() !== 200) {
        expect(refreshRes.status(), `${safeStatus('refresh-rotate', refreshRes.status())} ${await safeOAuthError(refreshRes)}`).toBe(200)
      }
      const rotated = await refreshRes.json() as { access_token?: string; refresh_token?: string }
      accessToken = String(rotated.access_token ?? '')
      const rotatedRefresh = String(rotated.refresh_token ?? '')
      expect(accessToken !== '', 'rotated access_token present').toBe(true)
      expect(rotatedRefresh !== '', 'rotated refresh_token present').toBe(true)
      expect(rotatedRefresh !== firstRefresh, 'refresh token rotated').toBe(true)
      issuedTokens.push(accessToken, rotatedRefresh)
      allTokens.push(accessToken, rotatedRefresh)

      stage = 'refresh-reuse'
      const reuseRes = await request.post(`${url}/oauth/token`, {
        form: {
          grant_type: 'refresh_token',
          client_id: clientId,
          refresh_token: firstRefresh,
          client_assertion_type: REVOKE_ASSERTION_TYPE,
          client_assertion: clientAssertion(clientId, kid, privateKey, url),
        },
      })
      expect(reuseRes.status(), safeStatus('refresh-reuse', reuseRes.status())).toBe(400)
      expect(await safeOAuthError(reuseRes), 'old refresh rejected as invalid_grant').toBe('invalid_grant')

      // 16-17. Отзыв токена; MCP после отзыва отвечает 401.
      stage = 'revoke'
      const revokeFailure = await revokeWithAssertion(request, url, clientId, kid, privateKey, accessToken)
      expect(revokeFailure, 'revoke access token').toBeNull()
      stage = 'mcp-after-revoke'
      const afterRevoke = await mcpPost(request, url, accessToken, { jsonrpc: '2.0', id: 4, method: 'tools/list', params: {} })
      expect(afterRevoke.status, safeStatus('mcp-after-revoke', afterRevoke.status)).toBe(401)
      stage = 'done'
    } finally {
      const failures: string[] = []
      if (!admin.Authorization) {
        try { admin = await adminHeaders(request, url) } catch { failures.push('admin login for cleanup failed') }
      }
      if (clientId !== '') {
        // 18. Гарантированное удаление токенов, согласий, клиента и фикстуры.
        for (const token of allTokens) {
          try {
            const failure = await revokeWithAssertion(request, url, clientId, kid, privateKey, token)
            if (failure) failures.push(failure)
          } catch { failures.push('revoke request failed') }
        }
        if (admin.Authorization) {
          try { failures.push(...await deleteQaClient(request, url, clientId, admin)) } catch { failures.push('client cleanup failed') }
        }
      }
      if (fixtureId !== '' && admin.Authorization) {
        try { failures.push(...await deleteQaFixture(request, url, fixtureId, admin)) } catch { failures.push('fixture cleanup failed') }
      }
      if (failures.length > 0) {
        throw new Error(`OAuth QA cleanup failed after stage ${stage}: ${failures.join('; ')}`)
      }
    }
  })
})
