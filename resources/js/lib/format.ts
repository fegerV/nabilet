/**
 * Форматирование — часть интерфейса, а не утилита «на потом».
 *
 * Деньги в проекте хранятся целыми minor units (ТЗ §3), поэтому форматтер
 * принимает копейки и никогда не работает с float. Русские склонения вынесены
 * сюда же: «3 билета», а не «3 билет(ов)» — это первое, что выдаёт машинный UI.
 *
 * МОДЕЛЬ ВРЕМЕНИ. В БД время мероприятия/сеанса хранится как местное
 * «настенное» время (wall-clock) в своём часовом поясе — см. комментарий у
 * `Session::normalizeDatetime()`: конвертация на записи подменила бы время,
 * которое пользователь ввёл как местное. Часовой пояс (`event.timezone`)
 * хранится отдельно и передаётся сюда для подписи/конвертации истинных
 * UTC-моментов (строк с завершающим `Z`).
 *
 * Поэтому:
 *  - строка без `Z` (в том числе `2026-10-09T19:30:00+03:00` от API) читается
 *    по компонентам даты/времени и показывается как есть — без сдвига в пояс
 *    браузера или сервера;
 *  - строка с `Z` — это UTC-момент: при заданном `timeZone` она переводится в
 *    пояс мероприятия, без `timeZone` — в UTC.
 *
 * Само деление на 100 живёт не здесь, а в `lib/money.ts`: конверсия единиц —
 * одно правило, и `money()` его вызывает, а не повторяет.
 */

import { minorToRub } from './money'

export function money(minor: number, opts: { currency?: string; compact?: boolean } = {}): string {
  const { currency = '₽', compact = false } = opts
  const value = minorToRub(minor)

  if (compact && Math.abs(value) >= 1000) {
    const short = new Intl.NumberFormat('ru-RU', { maximumFractionDigits: 1 }).format(value / 1000)
    return `${short} тыс. ${currency}`
  }

  return `${new Intl.NumberFormat('ru-RU', { maximumFractionDigits: 0 }).format(value)} ${currency}`
}

/**
 * Склонение: plural(3, 'билет', 'билета', 'билетов') → 'билета'.
 *
 * ПРАВИЛО ОДНО НА ДВА ЯЗЫКА. Ровно то же правило живёт на сервере
 * (`Core\Support\RuText::plural()`), потому что часть подписей собирается в
 * письмах и PDF. Таблица проверок в `tests/Unit/format.test.ts` повторяет
 * таблицу `tests/Unit/RuTextTest.php` число-в-число.
 */
export function plural(n: number, one: string, few: string, many: string): string {
  const mod10 = n % 10
  const mod100 = n % 100
  if (mod10 === 1 && mod100 !== 11) return one
  if (mod10 >= 2 && mod10 <= 4 && (mod100 < 10 || mod100 >= 20)) return few
  return many
}

export function seatsLabel(n: number): string {
  return `${n} ${plural(n, 'место', 'места', 'мест')}`
}

export function ticketsLabel(n: number): string {
  return `${n} ${plural(n, 'билет', 'билета', 'билетов')}`
}

/** Ряды в сетке зала: «1 ряд», «3 ряда», «12 рядов». */
export function rowsLabel(n: number): string {
  return `${n} ${plural(n, 'ряд', 'ряда', 'рядов')}`
}

/** Номер страницы в подписях: «страница 2». */
export function pageLabel(n: number): string {
  return `страница ${n}`
}

const MONTHS_GEN = [
  'января', 'февраля', 'марта', 'апреля', 'мая', 'июня',
  'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря',
]
/** Именительный падеж — для автономного «октябрь 2026» (без числа перед ним). */
const MONTHS_NOM = [
  'январь', 'февраль', 'март', 'апрель', 'май', 'июнь',
  'июль', 'август', 'сентябрь', 'октябрь', 'ноябрь', 'декабрь',
]
const WEEKDAYS = ['вс', 'пн', 'вт', 'ср', 'чт', 'пт', 'сб']

/** Компоненты настенного времени из ISO-строки (без пересчёта поясов). */
interface WallParts {
  year: number
  month: number
  day: number
  hour: string
  minute: string
}

function wallParts(iso: string): WallParts | null {
  const m = iso.match(/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2}))?/)
  if (!m) return null
  const year = Number(m[1])
  const month = Number(m[2])
  const day = Number(m[3])
  if (month < 1 || month > 12 || day < 1 || day > 31) return null
  return { year, month, day, hour: m[4] ?? '', minute: m[5] ?? '' }
}

/** Индекс дня недели для даты без влияния локального пояса браузера. */
function weekdayOf(w: WallParts): string {
  return WEEKDAYS[new Date(Date.UTC(w.year, w.month - 1, w.day)).getUTCDay()] ?? ''
}

/** Истинный UTC-момент (строка с завершающим Z) конвертируется в пояс. */
function isUtcInstant(iso: string): boolean {
  return /[zZ]\s*$/.test(iso.trim())
}

function zonedParts(iso: string, timeZone: string | undefined, options: Intl.DateTimeFormatOptions): Record<string, string> {
  const d = new Date(iso)
  if (Number.isNaN(d.getTime())) return {}
  const fmt = new Intl.DateTimeFormat('ru-RU', {
    ...options,
    timeZone: timeZone || 'UTC',
    hourCycle: 'h23',
  })
  const out: Record<string, string> = {}
  for (const part of fmt.formatToParts(d)) out[part.type] = part.value
  return out
}

export function dateLong(iso: string): string {
  const w = wallParts(iso)
  if (w) return `${w.day} ${MONTHS_GEN[w.month - 1]}`
  const d = new Date(iso)
  return Number.isNaN(d.getTime()) ? '' : `${d.getDate()} ${MONTHS_GEN[d.getMonth()]}`
}

/** «пн, 9 октября». Для UTC-момента с `timeZone` переводится в пояс события. */
export function dateFull(iso: string, timeZone?: string): string {
  if (timeZone && isUtcInstant(iso)) {
    const p = zonedParts(iso, timeZone, { weekday: 'short', day: 'numeric', month: 'long' })
    if (!p.day) return ''
    return `${p.weekday ?? ''}, ${p.day} ${p.month ?? ''}`
  }
  const w = wallParts(iso)
  if (!w) return ''
  return `${weekdayOf(w)}, ${w.day} ${MONTHS_GEN[w.month - 1]}`
}

/** «25 декабря, 19:00» — дата + время (для таблиц заказов/сеансов). */
export function dateTime(iso: string, timeZone?: string): string {
  if (!iso) return '—'
  if (timeZone && isUtcInstant(iso)) {
    const p = zonedParts(iso, timeZone, { day: 'numeric', month: 'long', hour: '2-digit', minute: '2-digit' })
    if (!p.day) return '—'
    return `${p.day} ${p.month ?? ''}, ${p.hour ?? ''}:${p.minute ?? ''}`
  }
  const w = wallParts(iso)
  if (!w || w.hour === '') return '—'
  return `${w.day} ${MONTHS_GEN[w.month - 1]}, ${w.hour}:${w.minute}`
}

export function time(iso: string, timeZone?: string): string {
  if (!iso) return ''
  if (timeZone && isUtcInstant(iso)) {
    const p = zonedParts(iso, timeZone, { hour: '2-digit', minute: '2-digit' })
    if (!p.hour) return ''
    return `${p.hour}:${p.minute ?? ''}`
  }
  const w = wallParts(iso)
  if (!w || w.hour === '') return ''
  return `${w.hour}:${w.minute}`
}

/** Число месяца для декоративной карточки билета. */
export function dayOfMonth(iso: string | null | undefined): string {
  if (!iso) return ''
  const w = wallParts(iso)
  if (w) return String(w.day)
  const d = new Date(iso)
  return Number.isNaN(d.getTime()) ? '' : String(d.getDate())
}

/** Название месяца в родительном падеже: «ноября». */
export function monthName(iso: string | null | undefined): string {
  if (!iso) return ''
  const w = wallParts(iso)
  if (w) return MONTHS_GEN[w.month - 1] ?? ''
  const d = new Date(iso)
  return Number.isNaN(d.getTime()) ? '' : (MONTHS_GEN[d.getMonth()] ?? '')
}

/** IANA-имя часового пояса, в котором браузер редактирует локальные даты. */
export function browserTimeZone(): string {
  return Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC'
}

/**
 * Даты с годом и короткие формы — один владелец, а не копии `toLocaleString`.
 *
 * Здесь — единственный владелец; месяцы берутся из того же `MONTHS_GEN`, что у
 * `dateLong`/`dateTime`, поэтому вывод детерминирован и не зависит от локали
 * браузера.
 */
function pad2(n: number): string {
  return String(n).padStart(2, '0')
}

/** «9 октября 2026» — дата с годом (библиотека файлов). Пустая → ''. */
export function formatDate(iso: string | null | undefined, timeZone?: string): string {
  if (!iso) return ''
  if (timeZone && isUtcInstant(iso)) {
    const p = zonedParts(iso, timeZone, { day: 'numeric', month: 'long', year: 'numeric' })
    return p.day ? `${p.day} ${p.month ?? ''} ${p.year ?? ''}`.trim() : ''
  }
  const w = wallParts(iso)
  if (!w) return ''
  return `${w.day} ${MONTHS_GEN[w.month - 1]} ${w.year}`
}

/** «9 октября 2026, 19:30» — дата с годом и временем (карточка мероприятия). */
export function formatDateTimeLong(iso: string | null | undefined, timeZone?: string): string {
  if (!iso) return '—'
  if (timeZone && isUtcInstant(iso)) {
    const p = zonedParts(iso, timeZone, { day: 'numeric', month: 'long', year: 'numeric', hour: '2-digit', minute: '2-digit' })
    if (!p.day) return '—'
    return `${p.day} ${p.month ?? ''} ${p.year ?? ''}, ${p.hour ?? ''}:${p.minute ?? ''}`
  }
  const w = wallParts(iso)
  if (!w || w.hour === '') return '—'
  return `${w.day} ${MONTHS_GEN[w.month - 1]} ${w.year}, ${w.hour}:${w.minute}`
}

/** «октябрь 2026» — подпись периода обзора. */
export function formatMonthYear(iso: string | null | undefined, timeZone?: string): string {
  if (!iso) return '—'
  if (timeZone && isUtcInstant(iso)) {
    const p = zonedParts(iso, timeZone, { month: 'long', year: 'numeric' })
    return p.month ? `${p.month} ${p.year ?? ''}`.trim() : '—'
  }
  const w = wallParts(iso)
  if (!w) return '—'
  return `${MONTHS_NOM[w.month - 1]} ${w.year}`
}

/** «09.10.2026, 19:30» — короткая дата+время (окно розыгрыша). */
export function formatDateTimeShort(iso: string | null | undefined, timeZone?: string): string {
  if (!iso) return '—'
  if (timeZone && isUtcInstant(iso)) {
    const p = zonedParts(iso, timeZone, {
      day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit',
    })
    if (!p.day) return '—'
    return `${p.day}.${p.month}.${p.year}, ${p.hour}:${p.minute}`
  }
  const w = wallParts(iso)
  if (!w || w.hour === '') return '—'
  return `${pad2(w.day)}.${pad2(w.month)}.${w.year}, ${w.hour}:${w.minute}`
}

/** «через 9:41» — для таймера удержания места. */
export function countdown(secondsLeft: number): string {
  const s = Math.max(0, secondsLeft)
  const m = Math.floor(s / 60)
  const sec = s % 60
  return `${m}:${String(sec).padStart(2, '0')}`
}

/** Относительное время для админки: «12 минут назад». */
export function relative(iso: string, now: Date = new Date()): string {
  const diff = Math.round((now.getTime() - new Date(iso).getTime()) / 1000)
  if (diff < 60) return 'только что'
  if (diff < 3600) {
    const m = Math.round(diff / 60)
    return `${m} ${plural(m, 'минуту', 'минуты', 'минут')} назад`
  }
  if (diff < 86400) {
    const h = Math.round(diff / 3600)
    return `${h} ${plural(h, 'час', 'часа', 'часов')} назад`
  }
  const d = Math.round(diff / 86400)
  return `${d} ${plural(d, 'день', 'дня', 'дней')} назад`
}

/**
 * Читаемый размер файла — один владелец, а не копия в каждой странице.
 */
export function humanSize(bytes: number): string {
  if (!Number.isFinite(bytes) || bytes <= 0) return '0 Б'
  if (bytes < 1024) return `${bytes} Б`
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(0)} КБ`
  return `${(bytes / 1024 / 1024).toFixed(1)} МБ`
}
