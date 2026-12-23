import { expect, type APIRequestContext, type Page, type TestInfo } from '@playwright/test'
import { appendFileSync } from 'node:fs'

/**
 * Общие помощники авторизованного staging-QA.
 *
 * Правила:
 *   - никаких обновлений/переустановок/миграций на staging;
 *   - все записи создаются в ОТДЕЛЬНОЙ тестовой организации с синтетическими
 *     данными (префикс `QA Staging <stamp>`), существующие данные не трогаются;
 *   - секреты приходят только из env секретов GitHub Environment `staging`
 *     и никогда не пишутся в QA-отчёт.

 */
export function stagingUrl(): string {
  return (process.env.QA_BASE_URL || process.env.STAGING_URL || '').replace(/\/+$/, '')
}

export function qaMeta(info: TestInfo, meta: { id: string; url?: string; expected: string; actual?: string }): void {
  info.attach('qa-meta', { body: JSON.stringify(meta), contentType: 'application/json' })
}

export function adminCredentials(): { email: string; password: string } {
  const email = process.env.QA_ADMIN_EMAIL || process.env.STAGING_ADMIN_EMAIL || ''
  const password = process.env.QA_ADMIN_PASSWORD || process.env.STAGING_ADMIN_PASSWORD || ''
  if (!email || !password) {
    throw new Error('QA_ADMIN_EMAIL / QA_ADMIN_PASSWORD не заданы (GitHub Environment staging)')
  }
  return { email, password }
}

/** Вход через API: возвращает Bearer-заголовки, не печатает токен. */
export async function apiAdmin(request: APIRequestContext, url = stagingUrl()): Promise<Record<string, string>> {
  const { email, password } = adminCredentials()
  const res = await request.post(`${url}/api/v1/auth/login`, { data: { email, password } })
  expect(res.ok(), `POST /api/v1/auth/login: ${res.status()} ${(await res.text()).slice(0, 500)}`).toBeTruthy()
  const body = await res.json() as { data?: { token?: string }; token?: string }
  const token = body.data?.token ?? body.token ?? ''
  expect(token).toBeTruthy()
  return { Authorization: `Bearer ${token}` }
}

/** Вход через UI админки (проверяет саму форму и сохранение токена). */
export async function uiAdmin(page: Page, url = stagingUrl()): Promise<Record<string, string>> {
  const { email, password } = adminCredentials()
  await page.goto(`${url}/admin/login`)
  await page.getByRole('textbox', { name: 'Email', exact: true }).fill(email)
  await page.locator('input[type=password]').first().fill(password)
  await page.getByRole('button', { name: /^войти$/i }).click()
  await expect(page.locator('input[type=password]')).toHaveCount(0)
  const token = await page.evaluate(() => localStorage.getItem('nabilet_admin_token'))
  expect(token).toBeTruthy()
  return { Authorization: `Bearer ${token}` }
}

export interface QAOrganization {
  id: number
  public_id: string
  name: string
  slug: string
}

/**
 * Журнал созданных синтетических организаций. Пишется НЕМЕДЛЕННО после
 * создания, до всех остальных шагов: если тест-раннер убит (таймаут, OOM,
 * отмена workflow), шаг очистки в `if: always()` всё равно знает штампы
 * и удалит остатки на сервере командой `nabilet:qa:cleanup-synthetic`.
 */
export function recordSyntheticOrganization(stamp: string, org: QAOrganization): void {
  const logPath = process.env.QA_SYNTHETIC_LOG || 'qa-synthetic-orgs.jsonl'
  try {
    appendFileSync(logPath, JSON.stringify({
      stamp,
      public_id: org.public_id,
      name: org.name,
      created_at: new Date().toISOString(),
    }) + '\n', 'utf8')
  } catch {
    // Отказ записи журнала не должен скрывать ошибку самого теста:
    // серверная очистка дополнительно делает сборку просроченных данных.
  }
}

/** Отдельная тестовая организация для синтетических данных этого прогона. */
export async function createTestOrganization(
  request: APIRequestContext,
  headers: Record<string, string>,
  stamp: string,
  url = stagingUrl(),
): Promise<QAOrganization> {
  const res = await request.post(`${url}/api/v1/organizations`, {
    headers,
    data: {
      name: `QA Staging ${stamp}`,
      description: 'Синтетические данные staging-QA; не является реальным организатором.',
    },
  })
  expect(res.ok(), `POST /api/v1/organizations: ${res.status()} ${(await res.text()).slice(0, 800)}`).toBeTruthy()
  const body = await res.json() as { data?: Record<string, unknown> } & Record<string, unknown>
  const org = (body.data ?? body) as Record<string, unknown>
  const id = Number(org.id)
  expect(id).toBeGreaterThan(0)
  const result: QAOrganization = {
    id,
    public_id: String(org.public_id ?? ''),
    name: String(org.name ?? ''),
    slug: String(org.slug ?? ''),
  }
  recordSyntheticOrganization(stamp, result)
  return result
}

/** Best-effort удаление синтетической организации через API (для локального прогона). */
export async function deleteTestOrganization(
  request: APIRequestContext,
  headers: Record<string, string>,
  org: QAOrganization,
  url = stagingUrl(),
): Promise<boolean> {
  if (!org.public_id) return false
  const res = await request.delete(`${url}/api/v1/organizations/${org.public_id}`, { headers })
  return res.ok()
}

/**
 * Площадка + опубликованная схема зала в тестовой организации.
 * Схема — 4 места в одном ряду, цена 1500 ₽ (150000minor).
 */
export async function seedVenueWithSchema(
  request: APIRequestContext,
  headers: Record<string, string>,
  orgId: number,
  name: string,
  url = stagingUrl(),
): Promise<{ venueId: number; hallPublicId: string; schemaVersionId: number }> {
  const venueRes = await request.post(`${url}/api/v1/venues`, {
    headers,
    data: { organization_id: orgId, name, city: 'Сургут' },
  })
  expect(venueRes.ok(), `POST /venues: ${venueRes.status()} ${await venueRes.text()}`).toBeTruthy()
  const venueJson = await venueRes.json() as { data?: Record<string, unknown>; hall?: { public_id?: string } }
  const venue = (venueJson.data ?? venueJson) as Record<string, unknown>
  const hallPublicId = String(venueJson.hall?.public_id ?? venue.public_id ?? '')
  expect(hallPublicId).not.toBe('')

  const payload = {
    canvas: { width: 900, height: 520 },
    sectors: [{
      name: 'Партер',
      priceMinor: 150000,
      seats: [
        { id: 'seat-1', row: 1, number: 1, x: 40, y: 40 },
        { id: 'seat-2', row: 1, number: 2, x: 70, y: 40 },
        { id: 'seat-3', row: 1, number: 3, x: 100, y: 40 },
        { id: 'seat-4', row: 1, number: 4, x: 130, y: 40 },
      ],
    }],
  }
  const draftRes = await request.post(`${url}/api/v1/halls/${hallPublicId}/schema-versions/draft`, {
    headers, data: { payload },
  })
  expect(draftRes.ok(), `POST schema draft: ${draftRes.status()} ${await draftRes.text()}`).toBeTruthy()
  const versionId = Number(((await draftRes.json()) as { data?: { id?: number } }).data?.id)
  expect(versionId).toBeGreaterThan(0)

  const publishRes = await request.post(`${url}/api/v1/halls/${hallPublicId}/schema-versions/${versionId}/publish`, {
    headers, data: { base_revision: 1 },
  })
  expect(publishRes.ok(), `POST schema publish: ${publishRes.status()} ${await publishRes.text()}`).toBeTruthy()
  return { venueId: Number(venue.id), hallPublicId, schemaVersionId: versionId }
}

export interface QASyntheticEvent {
  id: number
  title: string
  slug: string
  sessionId: number
  orgId: number
}

/**
 * Полный синтетический цикл: черновик → сеанс → цены → публикация → продажи.
 * Всё через админский API тестовой организации; на витрине событие видно
 * гостю, поэтому публичные сценарии работают без реальных платежей.
 */
export async function seedPublishedEvent(
  request: APIRequestContext,
  headers: Record<string, string>,
  orgId: number,
  venue: { venueId: number; hallPublicId: string; schemaVersionId: number },
  stamp: string,
  url = stagingUrl(),
): Promise<QASyntheticEvent> {
  const title = `QA Staging Событие ${stamp}`
  const slug = `qa-staging-${stamp}`
  const startsAt = new Date(Date.now() + 30 * 86_400_000).toISOString().slice(0, 10) + 'T19:00:00Z'

  const createRes = await request.post(`${url}/api/v1/events`, {
    headers,
    data: { organization_id: orgId, title, slug, short_description: 'Синтетическое мероприятие staging-QA' },
  })
  expect(createRes.ok(), `POST /events: ${createRes.status()} ${await createRes.text()}`).toBeTruthy()
  const created = ((await createRes.json()) as { data?: { id?: number } }).data
  const eventId = Number(created?.id)
  expect(eventId).toBeGreaterThan(0)

  const sessionRes = await request.patch(`${url}/api/v1/events/${eventId}`, {
    headers,
    data: {
      venue_id: venue.venueId,
      starts_at: startsAt,
      schema_version_id: venue.schemaVersionId,
    },
  })
  expect(sessionRes.ok(), `PATCH /events/${eventId}: ${sessionRes.status()} ${await sessionRes.text()}`).toBeTruthy()
  const sessionId = Number(((await sessionRes.json()) as { data?: { primary_session_id?: number } }).data?.primary_session_id ?? 0)
  expect(sessionId).toBeGreaterThan(0)

  const inventoryRes = await request.get(`${url}/api/v1/inventory?session_id=${sessionId}&per_page=100`, { headers })
  expect(inventoryRes.ok(), `GET /inventory: ${inventoryRes.status()}`).toBeTruthy()
  const invBody = await inventoryRes.json() as { data?: { data?: Array<{ row_id?: number }> } | Array<{ row_id?: number }> }
  const items = Array.isArray(invBody.data) ? invBody.data : (invBody.data?.data ?? [])
  const rowId = Number(items[0]?.row_id ?? 0)
  if (rowId > 0) {
    const pricesRes = await request.patch(`${url}/api/v1/inventory/sessions/${sessionId}/prices`, {
      headers,
      data: { rows: [{ row_id: rowId, price_amount: 150000 }] },
    })
    expect(pricesRes.ok(), `PATCH /prices: ${pricesRes.status()} ${await pricesRes.text()}`).toBeTruthy()
  }

  const publishRes = await request.post(`${url}/api/v1/events/${eventId}/publish`, { headers })
  expect(publishRes.ok(), `POST /publish: ${publishRes.status()} ${await publishRes.text()}`).toBeTruthy()

  const readyRes = await request.get(`${url}/api/v1/events/${eventId}/sales-readiness`, { headers })
  expect(readyRes.ok(), `GET /sales-readiness: ${readyRes.status()}`).toBeTruthy()
  expect(((await readyRes.json()) as { data?: { ready?: boolean } }).data?.ready).toBe(true)

  const launchRes = await request.post(`${url}/api/v1/events/${eventId}/sales/launch`, { headers })
  expect(launchRes.ok(), `POST /sales/launch: ${launchRes.status()} ${await launchRes.text()}`).toBeTruthy()

  return { id: eventId, title, slug, sessionId, orgId }
}
