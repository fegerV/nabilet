/**
 * Нагрузочный сценарий k6 для Набилет (витрина + конкурентная бронь).
 *
 * ВАЖНО: запускать ТОЛЬКО против тестового стенда с demo-платежами
 * (`NABILET_PAYMENT_DEMO_MODE=true`) и отдельной БД. Скрипт не вызывает
 * платёжные вебхуки и не проводит реальных списаний.
 *
 * Переменные окружения:
 *   BASE_URL         адрес стенда, по умолчанию http://127.0.0.1:8080
 *   SESSION_ID       id тестового сеанса (обязателен для сценариев записи)
 *   INVENTORY_ID     id места/стоячей зоны для гонки брони (обязателен для hold_race)
 *   SCENARIO         browse (по умолчанию) | hold_race
 *
 * Примеры:
 *   k6 run scripts/load/k6-booking-load.js
 *   SCENARIO=hold_race SESSION_ID=1 INVENTORY_ID=1 k6 run scripts/load/k6-booking-load.js
 */
import http from 'k6/http'
import { check, sleep } from 'k6'
import { Counter, Rate, Trend } from 'k6/metrics'

const BASE_URL = (__ENV.BASE_URL || 'http://127.0.0.1:8080').replace(/\/$/, '')
const SCENARIO = __ENV.SCENARIO || 'browse'
const SESSION_ID = Number(__ENV.SESSION_ID || 0)
const INVENTORY_ID = Number(__ENV.INVENTORY_ID || 0)

const readLatency = new Trend('nabilet_read_ms', true)
const holdConflict = new Counter('nabilet_hold_conflicts')
const holdSuccess = new Counter('nabilet_hold_success')
const unexpectedHoldStatus = new Rate('nabilet_hold_unexpected_status')

export const options = {
  scenarios: SCENARIO === 'hold_race'
    ? {
        // 50 одновременных покупателей пытаются взять одно и то же место:
        // успешным может быть ровно один запрос, остальные обязаны получить 409.
        hold_race: {
          executor: 'shared-iterations',
          vus: 50,
          iterations: 50,
          maxDuration: '30s',
        },
      }
    : {
        // Чтение витрины: публичный каталог и карточка мероприятия.
        browse: {
          executor: 'constant-vus',
          vus: 10,
          duration: '30s',
        },
      },
  thresholds: SCENARIO === 'hold_race'
    ? {
        http_req_failed: ['rate<0.01'],
        nabilet_hold_unexpected_status: ['rate==0'],
        checks: ['rate==1'],
      }
    : {
        http_req_failed: ['rate<0.01'],
        nabilet_read_ms: ['p(95)<500'],
        checks: ['rate>0.99'],
      },
}

function authlessHeaders(token) {
  return {
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      ...(token ? { 'X-Cart-Token': token } : {}),
    },
  }
}

function uniqueToken() {
  return `k6-${__VU}-${__ITER}-${Date.now()}-${Math.random().toString(16).slice(2)}`.slice(0, 64)
}

export default function () {
  if (SCENARIO === 'hold_race') {
    if (!SESSION_ID || !INVENTORY_ID) {
      throw new Error('SCENARIO=hold_race требует SESSION_ID и INVENTORY_ID')
    }

    const token = uniqueToken()
    const cart = http.post(
      `${BASE_URL}/api/v1/carts`,
      JSON.stringify({ session_id: SESSION_ID }),
      authlessHeaders(token),
    )
    const cartOk = check(cart, { 'корзина создана (201)': (r) => r.status === 201 })
    if (!cartOk) return
    const cartId = cart.json('data.id')

    const add = http.post(
      `${BASE_URL}/api/v1/carts/${cartId}/items`,
      JSON.stringify({ inventory_item_id: INVENTORY_ID, quantity: 1 }),
      authlessHeaders(token),
    )
    const status = add.status
    if (status === 201) holdSuccess.add(1)
    else if (status === 409) holdConflict.add(1)
    else unexpectedHoldStatus.add(1)

    check(add, {
      'одно место: 201 или 409, без 5xx': (r) => r.status === 201 || r.status === 409,
    })
    return
  }

  const events = http.get(`${BASE_URL}/api/v1/events?per_page=20`, authlessHeaders())
  readLatency.add(events.timings.duration)
  const eventsOk = check(events, {
    'список мероприятий 200': (r) => r.status === 200,
  })
  if (!eventsOk) return

  const items = Array.isArray(events.json('data.data')) ? events.json('data.data') : []
  if (items.length > 0) {
    const id = items[Math.floor(Math.random() * items.length)].id
    const card = http.get(`${BASE_URL}/api/v1/events/${id}`, authlessHeaders())
    readLatency.add(card.timings.duration)
    check(card, { 'карточка мероприятия 200 или 404': (r) => r.status === 200 || r.status === 404 })
  }

  sleep(0.2)
}
