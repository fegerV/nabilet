import { expect, test } from '@playwright/test'
import { apiAdmin, qaMeta, stagingUrl } from './helpers'

/**
 * oauth — диагностика MCP/OAuth 2.1 на уже установленном staging.
 * Только чтение: не создаёт клиенты, не выдаёт токены, не меняет настройки.
 */
test.describe('staging oauth / MCP diagnostics', () => {
  test.skip(!stagingUrl(), 'QA_BASE_URL / STAGING_URL не заданы')

  test('[staging-oauth.metadata] @staging-oauth MCP metadata and protected resource', async ({ request }, info) => {
    const url = stagingUrl()
    qaMeta(info, {
      id: 'staging-oauth.metadata',
      url: `${url}/.well-known/oauth-authorization-server`,
      expected: 'OAuth metadata и protected resource объявляют HTTPS, PKCE S256 и scopes MCP',
    })

    const asRes = await request.get(`${url}/.well-known/oauth-authorization-server`)
    expect(asRes.ok(), `OAuth AS metadata: ${asRes.status()}`).toBeTruthy()
    const as = await asRes.json() as Record<string, unknown>
    expect(as.issuer).toBe(url)
    expect(as.authorization_endpoint).toBe(`${url}/oauth/authorize`)
    expect(as.token_endpoint).toBe(`${url}/oauth/token`)
    expect(as.code_challenge_methods_supported).toEqual(['S256'])
    expect(as.scopes_supported).toEqual(expect.arrayContaining(['mcp:read', 'offline_access']))

    const prRes = await request.get(`${url}/.well-known/oauth-protected-resource`)
    expect(prRes.ok(), `OAuth PR metadata: ${prRes.status()}`).toBeTruthy()
    const pr = await prRes.json() as Record<string, unknown>
    expect(pr.resource).toBe(`${url}/mcp`)
    expect(pr.authorization_servers).toEqual([url])
  })

  test('[staging-oauth.mcp-diagnostics] @staging-oauth MCP endpoint rejects unauthenticated calls and QA diagnostics are available', async ({ request }, info) => {
    const url = stagingUrl()
    qaMeta(info, {
      id: 'staging-oauth.mcp-diagnostics',
      url: `${url}/mcp`,
      expected: 'MCP без токена не принимает вызовы; административная диагностика доступна',
    })

    const mcp = await request.post(`${url}/mcp`, {
      headers: { Accept: 'application/json, text/event-stream', 'Content-Type': 'application/json' },
      data: { jsonrpc: '2.0', id: 1, method: 'tools/list', params: {} },
    })
    expect([401, 403], `MCP без токена: ${mcp.status()}`).toContain(mcp.status())

    const headers = await apiAdmin(request, url)
    const diag = await request.get(`${url}/api/v1/admin/qa/report`, { headers })
    expect(diag.ok(), `QA report: ${diag.status()}`).toBeTruthy()
    const report = await diag.json() as { version?: unknown; database?: unknown; routes?: unknown }
    expect(report.version).toBeTruthy()
    expect(report.database).toBeTruthy()
    expect(report.routes).toBeTruthy()
  })
})
