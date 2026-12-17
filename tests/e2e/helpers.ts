import { expect, type Page, type APIRequestContext, type TestInfo } from '@playwright/test'
import { readFileSync, writeFileSync } from 'node:fs'
import { execFileSync } from 'node:child_process'
import path from 'node:path'

export interface Fixture {
  event: number; title: string; slug: string; session: number; starts_at: string; timezone: string
  venue: number; seat: number; row: number; number: number; inventory: number; price: number
}
export function fixture(upgrade = false): Fixture {
  const file = process.env[upgrade ? 'E2E_UPGRADE_FIXTURE' : 'E2E_FIXTURE']
  if (!file) throw new Error('Missing E2E fixture path')
  return JSON.parse(readFileSync(file, 'utf8'))
}
export function site(action: string, upgrade = false): any {
  const raw = execFileSync('php', [path.resolve('scripts/e2e/site.php'), action], {
    env: { ...process.env, E2E_SITE_ROOT: process.env[upgrade ? 'E2E_UPGRADE_ROOT' : 'E2E_SITE_ROOT'] },
    encoding: 'utf8', timeout: 60_000,
  })
  try {
    return JSON.parse(raw)
  } catch {
    // Surface the script's real message; a bare JSON.parse SyntaxError hid
    // whether site.php 404'd the backup or failed its content check.
    throw new Error(`site.php ${action} (${upgrade ? 'upgrade' : 'current'}) returned non-JSON: ${raw.slice(0, 4000)}`)
  }
}
export async function admin(page: Page, url: string) {
  await page.goto(`${url}/admin/login`)
  await page.getByRole('textbox', { name: 'Email', exact: true }).fill('admin@smoke.local')
  await page.locator('input[type=password]').first().fill('adminpass123')
  await page.getByRole('button', { name: /^войти$/i }).click()
  await expect(page.locator('input[type=password]')).toHaveCount(0)
  const token = await page.evaluate(() => localStorage.getItem('nabilet_admin_token'))
  expect(token).toBeTruthy()
  return { Authorization: `Bearer ${token}` }
}
export async function buy(page: Page, url: string, f: Fixture) {
  // The buyer is a guest, independent of the administrator used for control.
  await page.goto(`${url}/`)
  await page.evaluate(() => {
    localStorage.removeItem('nabilet_admin_token')
    localStorage.removeItem('nabilet_admin_user')
  })
  await page.getByRole('link', { name: `Открыть событие ${f.title}`, exact: true }).click()
  const seat = page.getByRole('button', { name: new RegExp(`ряд ${f.row}, место ${f.number},`) })
  await expect(seat).toHaveAttribute('aria-label', /свободно/)
  await seat.click()
  await expect(seat).toHaveAttribute('aria-pressed', 'true')
  await page.getByRole('button', { name: 'Далее', exact: true }).click()
  await page.getByRole('textbox', { name: 'Имя и фамилия', exact: true }).fill('Покупатель E2E')
  await page.getByRole('textbox', { name: 'Телефон', exact: true }).fill('+7 900 123-45-67')
  await page.getByRole('textbox', { name: 'E-mail', exact: true }).fill('buyer@example.test')
  await page.getByRole('textbox', { name: 'E-mail ещё раз', exact: true }).fill('buyer@example.test')
  await page.getByLabel('Согласен с офертой и правилами посещения').check()
  const payment = page.waitForResponse(r => r.request().method() === 'POST'
    && new URL(r.url()).pathname.endsWith('/api/v1/payments')).catch(() => null)
  const demo = page.waitForResponse(r => r.url().includes('/api/v1/payments/demo-pay'))
  await page.getByRole('button', { name: /^Оплатить/ }).click()
  // Surface the real HTTP status and body instead of a bare `.ok()` failure:
  // an opaque assertion hid why the demo simulator refused the payment.
  const demoResponse = await demo
  if (!demoResponse.ok()) {
    const paymentResponse = await payment
    const paymentBody = paymentResponse ? (await paymentResponse.text()).slice(0, 1500) : 'нет ответа /payments'
    throw new Error(`demo-pay failed: ${demoResponse.status()} ${demoResponse.statusText()} body=${(await demoResponse.text()).slice(0, 2000)}; /payments=${paymentResponse?.status() ?? 'n/a'} ${paymentBody}`)
  }
  const done = page.getByRole('heading', { name: 'Оплата прошла', exact: true })
  await expect(done).toBeVisible()
  await done.locator('..').getByRole('link', { name: 'Мои билеты', exact: true }).click()
  await expect(page.getByRole('heading', { name: f.title })).toBeVisible()
}
/**
 * Последний заказ и связанные с ним строки снимка.
 *
 * Стенд общий для всех сценариев: предыдущие тесты оставляют свои заказы
 * (в том числе возвращённые), поэтому проверять надо последний заказ, а не
 * ожидать, что он единственный в базе.
 */
export function latestSale(snapshot: any) {
  const orders = [...(snapshot.orders ?? [])].sort((a, b) => Number(b.id) - Number(a.id))
  const order = orders[0]
  if (!order) throw new Error('В снимке стенда нет заказов')
  const byOrder = (key: string) =>
    (snapshot[key] ?? []).filter((row: any) => Number(row.order_id) === Number(order.id))
  return {
    order,
    items: byOrder('order_items'),
    payments: byOrder('payments'),
    tickets: byOrder('tickets'),
  }
}

export function assertSale(snapshot: any, f: Fixture) {
  const { order, items, payments, tickets } = latestSale(snapshot)
  expect(tickets).toHaveLength(1)
  expect(payments).toHaveLength(1)
  expect(order).toMatchObject({ status: 'paid', total_amount: f.price })
  expect(payments[0]).toMatchObject({ status: 'succeeded', amount: f.price })
  expect(tickets[0]).toMatchObject({ event_id: f.event, session_id: f.session, seat_id: f.seat, status: 'issued', used_at: null })
  expect(items[0]).toMatchObject({ unit_price: f.price })
}
export async function decodePdf(file: string, f: Fixture, info: TestInfo) {
  expect(readFileSync(file).subarray(0, 5).toString()).toBe('%PDF-')
  const qr = execFileSync('python', ['tests/Support/decode_qr_pdf.py', file], { encoding: 'utf8', timeout: 60_000 }).trim()
  expect(qr).toMatch(/^NB1\./)
  const text = execFileSync('python', ['-c', 'import pymupdf,sys; print("".join(p.get_text() for p in pymupdf.open(sys.argv[1])))', file], { encoding: 'utf8' })
  // Длинный заголовок на билете переносится на две строки; пробелы и маркеры
  // переноса при извлечении текста из PDF не обязаны совпадать с исходными.
  const flat = text.replace(/\s+/g, ' ').replace(/[·•]/g, ' ').replace(/\s+/g, ' ')
  expect(flat).toContain(f.title)
  expect(text).toMatch(new RegExp(`Ряд\\s*${f.row}`, 'i'))
  expect(text).toMatch(new RegExp(`Место\\s*${f.number}`, 'i'))
  const [date, time] = f.starts_at.split(' ')
  const day = date.split('-').reverse().join('.')
  expect(text).toContain(day)
  expect(text).toContain(time.slice(0, 5))
  await info.attach('issued-ticket.pdf', { path: file, contentType: 'application/pdf' })
  return qr
}
export async function verify(request: APIRequestContext, url: string, headers: Record<string, string>, qr: string, f: Fixture, valid: boolean) {
  const response = await request.post(`${url}/api/v1/tickets/checkin/verify`, { headers, data: { qr_payload: qr, session_id: f.session } })
  expect(response.status()).toBe(200)
  const result = (await response.json()).data
  expect(result.is_valid).toBe(valid)
  expect(result.status).toBe(valid ? 'issued' : 'refunded')
}
export function evidence(info: TestInfo, name: string, value: unknown) {
  const file = info.outputPath(`${name}.json`)
  writeFileSync(file, JSON.stringify(value, null, 2))
  return info.attach(name, { path: file, contentType: 'application/json' })
}
