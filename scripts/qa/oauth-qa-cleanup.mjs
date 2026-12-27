#!/usr/bin/env node
/**
 * Очистка тестовых OAuth-клиентов staging-QA через административный API.
 *
 * Запускается в workflow шагом `if: always()`, в том числе после прерванного
 * или упавшего прогона. Удаляет ТОЛЬКО клиентов с префиксом имени
 * `QA Staging OAuth ` (их создают только QA-процедуры) и фикстуры из журнала
 * `qa-oauth-clients.jsonl`. Реальные клиенты, согласия и токены не трогаются:
 * удаление клиента через админский API отзывает его токены и удаляет его
 * согласия. Значения секретов не печатаются.
 *
 * Usage:
 *   QA_BASE_URL=... QA_ADMIN_EMAIL=... QA_ADMIN_PASSWORD=... \
 *     node scripts/qa/oauth-qa-cleanup.mjs
 */
import { existsSync, readFileSync, writeFileSync } from 'node:fs'

const PREFIX = 'QA Staging OAuth '
const base = (process.env.QA_BASE_URL || process.env.STAGING_URL || '').replace(/\/+$/, '')
const email = process.env.QA_ADMIN_EMAIL || process.env.STAGING_ADMIN_EMAIL || ''
const password = process.env.QA_ADMIN_PASSWORD || process.env.STAGING_ADMIN_PASSWORD || ''
const logPath = process.env.QA_OAUTH_LOG || 'qa-oauth-clients.jsonl'
const outPath = process.env.QA_OAUTH_CLEANUP_OUTPUT || 'qa-oauth-cleanup.json'
const mode = process.argv[2] || 'recovery'

const summary = {
  format: 'nabilet-oauth-cleanup-v1',
  mode,
  base_url: base,
  ok: false,
  logged_clients: 0,
  targets: 0,
  deleted_clients: 0,
  deleted_fixtures: 0,
  failures: [],
  leftovers: [],
  finished_at: new Date().toISOString(),
}

function finish(code) {
  writeFileSync(outPath, JSON.stringify(summary, null, 2) + '\n', 'utf8')
  process.stdout.write(JSON.stringify({ ok: summary.ok, mode: summary.mode, targets: summary.targets, deleted_clients: summary.deleted_clients, deleted_fixtures: summary.deleted_fixtures, failures: summary.failures.length, leftovers: summary.leftovers.length }) + '\n')
  process.exit(code)
}

function safeReason(error) {
  // Только имя этапа/код, без URL с query и без тела ответа.
  const value = String(error?.message || error || 'unknown')
  return value.replace(/\s+/g, ' ').slice(0, 160)
}

async function jsonRequest(url, options = {}) {
  const res = await fetch(url, options)
  const text = await res.text()
  let body = null
  try { body = text ? JSON.parse(text) : null } catch { body = null }
  return { status: res.status, ok: res.ok, body }
}

async function main() {
  if (!base || !email || !password) {
    summary.failures.push('missing staging URL or admin credentials')
    return finish(1)
  }

  // Журнал созданных клиентов/фикстур — пишется тестами сразу после создания.
  const entries = []
  if (existsSync(logPath)) {
    for (const line of readFileSync(logPath, 'utf8').split(/\r?\n/)) {
      if (!line.trim()) continue
      try {
        const row = JSON.parse(line)
        if (row && typeof row.client_id === 'string') entries.push(row)
      } catch { /* битая строка журнала пропускается */ }
    }
  }
  summary.logged_clients = entries.length

  const login = await jsonRequest(`${base}/api/v1/auth/login`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify({ email, password }),
  })
  const token = login.body?.data?.token ?? login.body?.token ?? ''
  if (!login.ok || !token) {
    summary.failures.push(`admin login failed: HTTP ${login.status}`)
    return finish(1)
  }
  const headers = { Authorization: `Bearer ${token}`, Accept: 'application/json', 'Content-Type': 'application/json' }

  // Список клиентов: удаляем только помеченные QA-префиксом (восстановление
  // после прерванного workflow) плюс точные client_id из журнала этого прогона.
  const listed = await jsonRequest(`${base}/api/v1/admin/oauth/clients`, { headers })
  if (!listed.ok || !Array.isArray(listed.body?.data)) {
    summary.failures.push(`list clients failed: HTTP ${listed.status}`)
    return finish(1)
  }
  const clients = listed.body.data
  const loggedIds = new Set(entries.map((e) => String(e.client_id)))
  // Удаляем только клиентов с QA-префиксом (их создают только QA-процедуры).
  // Журнал помогает привязать прогон, но не расширяет право на удаление.
  const targets = clients.filter((c) => String(c?.name ?? '').startsWith(PREFIX))
  void loggedIds
  summary.targets = targets.length

  for (const client of targets) {
    try {
      const del = await jsonRequest(`${base}/api/v1/admin/oauth/clients/${Number(client.id)}`, { method: 'DELETE', headers })
      if (del.ok) {
        summary.deleted_clients++
      } else {
        summary.failures.push(`delete client failed: HTTP ${del.status}`)
      }
    } catch (error) {
      summary.failures.push(`delete client error: ${safeReason(error)}`)
    }
  }

  // Удалить эфемерные QA-фикстуры CIMD из журнала.
  const fixtureIds = [...new Set(entries.map((e) => String(e.fixture_id ?? '')).filter((v) => /^[a-f0-9]{32}$/.test(v)))]
  for (const fixtureId of fixtureIds) {
    try {
      const del = await jsonRequest(`${base}/api/v1/admin/oauth/qa-fixture/${fixtureId}`, { method: 'DELETE', headers })
      if (del.ok) summary.deleted_fixtures++
      else summary.failures.push(`delete fixture failed: HTTP ${del.status}`)
    } catch (error) {
      summary.failures.push(`delete fixture error: ${safeReason(error)}`)
    }
  }

  // Проверка: QA-клиентов с префиксом не осталось.
  const after = await jsonRequest(`${base}/api/v1/admin/oauth/clients`, { headers })
  if (!after.ok || !Array.isArray(after.body?.data)) {
    summary.failures.push(`verify clients failed: HTTP ${after.status}`)
  } else {
    summary.leftovers = after.body.data
      .filter((c) => String(c?.name ?? '').startsWith(PREFIX) || loggedIds.has(String(c?.client_id ?? '')))
      .map((c) => ({ id: Number(c.id), name: String(c.name ?? '').slice(0, 80) }))
    if (summary.leftovers.length > 0) summary.failures.push('QA OAuth clients remain after cleanup')
  }

  summary.ok = summary.failures.length === 0 && summary.leftovers.length === 0
  finish(summary.ok ? 0 : 1)
}

main().catch((error) => {
  summary.failures.push(`unexpected error: ${safeReason(error)}`)
  finish(1)
})
