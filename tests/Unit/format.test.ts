/**
 * Склонение по-русски — одно правило, один владелец.
 *
 * ПОЧЕМУ ЭТОТ ФАЙЛ ВООБЩЕ ПОЯВИЛСЯ
 *   `plural()` в `lib/format.ts` существовал с самого начала и на витрине
 *   вызывался везде: «3 билета», «5 бонусов», «2 события». А в админке рядом
 *   жили рукописные копии — `n === 1 ? 'мероприятие' : 'мероприятий'`. Копия
 *   верна для 1 и для 5, поэтому и выглядела правильной; для 2, 3 и 4 обзор
 *   писал «2 мероприятий ещё в черновиках», «3 заказов ждут оплаты»,
 *   «2 неудачных платежей». Ни одного теста на `plural()` при этом не было —
 *   ни на фронте, ни на бэке за пределами одной таблицы в `RuTextTest.php`.
 *
 * ЧТО ЗДЕСЬ СТОРОЖИТСЯ
 *   1. Таблица границ 11–14, 21–24, 101–114 — число-в-число как в
 *      `tests/Unit/RuTextTest.php`. Правило живёт на двух языках, и сверка
 *      автоматической быть не может; зато обе таблицы закрепляют ОДИН набор
 *      границ, и правка правила в одном месте не пройдёт молча во втором.
 *   2. Ярлыки (`seatsLabel`, `ticketsLabel`, `rowsLabel`) — не «удобные
 *      обёртки», а единственный способ собрать «N мест»: пока ярлык есть,
 *      склеить строку руками значит скопировать правило.
 *   3. Статический сторож: в `resources/js` нет ни одной подписи, где число
 *      подставлено к существительному в родительном падеже множественного
 *      числа, и ни одного тернарника «1 → слово А, иначе слово Б».
 */
import { readFileSync, readdirSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { plural, rowsLabel, seatsLabel, ticketsLabel, dateFull, dateTime, time, formatDate, formatDateTimeLong, formatMonthYear, formatDateTimeShort, humanSize } from '@/lib/format'

describe('plural', () => {
  /**
   * Таблица-близнец `tests/Unit/RuTextTest.php::testPluralKeepsTheRussianRule`.
   *
   * Продублирована намеренно: PHP и TS не могут позвать друг друга, поэтому
   * общего источника у таблиц нет. Что здесь важно — обе закрепляют ОДНИ
   * границы (11–14 — исключение: оканчиваются на 1–4, а склоняются как «11
   * билетов», поэтому решает `% 100`, а не `% 10`). Если правило поменяют в
   * одном языке, вторая таблица об этом не узнает — но расхождение хотя бы
   * будет видно как расхождение двух таблиц, а не как «на фронте 2 билета».
   */
  const TABLE: Array<[number, string]> = [
    // базовые формы и первая граница
    [0, 'билетов'],
    [1, 'билет'],
    [2, 'билета'],
    [3, 'билета'],
    [4, 'билета'],
    [5, 'билетов'],
    [10, 'билетов'],
    // 11–14: оканчиваются на 1–4, но склоняются как 5
    [11, 'билетов'],
    [12, 'билетов'],
    [13, 'билетов'],
    [14, 'билетов'],
    // 21–24: снова по последней цифре
    [21, 'билет'],
    [22, 'билета'],
    [23, 'билета'],
    [24, 'билета'],
    [25, 'билетов'],
    // 101–114: та же граница на третьей сотне
    [101, 'билет'],
    [102, 'билета'],
    [104, 'билета'],
    [111, 'билетов'],
    [112, 'билетов'],
    [114, 'билетов'],
  ]

  it('склоняет по таблице границ', () => {
    for (const [n, expected] of TABLE) {
      expect(plural(n, 'билет', 'билета', 'билетов'), `plural(${n})`).toBe(expected)
    }
  })

  it('подставляет формы в том порядке, в котором их дали', () => {
    // Порядок аргументов — часть контракта: `one, few, many`, как в PHP-двойнике.
    expect(plural(1, 'заказ', 'заказа', 'заказов')).toBe('заказ')
    expect(plural(2, 'заказ', 'заказа', 'заказов')).toBe('заказа')
    expect(plural(7, 'заказ', 'заказа', 'заказов')).toBe('заказов')
  })
})

describe('ярлыки количества', () => {
  it('места', () => {
    expect(seatsLabel(1)).toBe('1 место')
    expect(seatsLabel(2)).toBe('2 места')
    expect(seatsLabel(5)).toBe('5 мест')
    expect(seatsLabel(11)).toBe('11 мест')
    expect(seatsLabel(21)).toBe('21 место')
  })

  it('билеты', () => {
    expect(ticketsLabel(1)).toBe('1 билет')
    expect(ticketsLabel(3)).toBe('3 билета')
    expect(ticketsLabel(12)).toBe('12 билетов')
  })

  it('ряды', () => {
    expect(rowsLabel(1)).toBe('1 ряд')
    expect(rowsLabel(4)).toBe('4 ряда')
    expect(rowsLabel(14)).toBe('14 рядов')
  })

  it('ноль склоняется как «много»', () => {
    // «0 мест», а не «0 место»: витрина показывает пустой зал именно так.
    expect(seatsLabel(0)).toBe('0 мест')
    expect(ticketsLabel(0)).toBe('0 билетов')
  })
})

describe('один владелец склонения', () => {
  /**
   * Число, подставленное к существительному в родительном падеже множественного
   * числа: `${n} мест`, `{{ n }} билетов`.
   *
   * `\b` здесь не работает: в JS он опирается на `\w`, а тот ASCII-only, и
   * после кириллицы границы слова не находит. Поэтому `(?!\p{L})` с флагом `u`.
   * Фигурные скобки экранированы: в режиме `u` одиночная `}` — синтаксическая
   * ошибка («Lone quantifier brackets»), а не литерал.
   */
  const BARE_PLURAL =
    /(?:\$\{[^\}]*\}|\}\})\s*(?:мест|билетов|рядов|заказов|мероприятий|секторов|платежей|платёжей|позиций|бонусов)(?!\p{L})/u

  /**
   * Тернарник «1 → слово А, иначе слово Б» — вторая форма той же копии.
   *
   * Обе ветви — кириллические строковые литералы: `n === 1 ? 'мероприятие' :
   * 'мероприятий'`. Переключение существительного на ЯРЛЫК (`'Место'` против
   * `seatsLabel(n)`) под правило не попадает: там вторая ветвь — вызов
   * владельца, а не вторая форма слова.
   */
  const BINARY_PLURAL = /==\s*1\s*\?\s*'[^']*[А-Яа-яЁё][^']*'\s*:\s*'[^']*[А-Яа-яЁё][^']*'/

  /** Комментарии выбрасываются: сторож не имеет права матчить пояснение. */
  function codeOnly(source: string): string {
    return source
      .replace(/\/\*[\s\S]*?\*\//g, '')
      .replace(/<!--[\s\S]*?-->/g, '')
      .replace(/\/\/[^\n]*/g, '')
  }

  function sourceFiles(dir: string): string[] {
    const found: string[] = []

    for (const entry of readdirSync(dir, { withFileTypes: true })) {
      const full = join(dir, entry.name)

      if (entry.isDirectory()) {
        found.push(...sourceFiles(full))
        continue
      }

      if (entry.name.endsWith('.ts') || entry.name.endsWith('.vue')) {
        found.push(full)
      }
    }

    return found
  }

  it('нигде не склеивает число с существительным руками', () => {
    // `process.cwd()`, а не `import.meta.url`: под jsdom `fileURLToPath(new
    // URL(...))` падает с «The URL must be of scheme file».
    const root = join(process.cwd(), 'resources', 'js')
    const offenders: string[] = []

    for (const file of sourceFiles(root)) {
      const relative = file.slice(root.length + 1).replace(/\\/g, '/')

      // Сам владелец — единственное место, где существительное стоит рядом с
      // числом: `seatsLabel` и есть `plural(...)`.
      if (relative === 'lib/format.ts') {
        continue
      }

      const lines = codeOnly(readFileSync(file, 'utf8')).split('\n')

      lines.forEach((line, index) => {
        if (BARE_PLURAL.test(line) || BINARY_PLURAL.test(line)) {
          offenders.push(`${relative}:${index + 1}: ${line.trim()}`)
        }
      })
    }

    expect(offenders, offenders.join('\n')).toEqual([])
  })

  describe('даты: один владелец в format.ts', () => {
    /**
     * Строка без `Z` парсится `new Date()` как локальное время, поэтому
     * `getHours()` детерминированно равен 19 независимо от часового пояса
     * раннера — ровно как ведёт себя заменённый `toLocaleString('ru-RU')`.
     */
    const ISO = '2026-10-09T19:30:00'

    it('formatDate — «9 октября 2026», пустая строка на пустом/битом вводе', () => {
      expect(formatDate(ISO)).toBe('9 октября 2026')
      expect(formatDate('')).toBe('')
      expect(formatDate(null)).toBe('')
      expect(formatDate('не дата')).toBe('')
    })

    it('formatDateTimeLong — «9 октября 2026, 19:30»', () => {
      expect(formatDateTimeLong(ISO)).toBe('9 октября 2026, 19:30')
      expect(formatDateTimeLong('')).toBe('—')
      expect(formatDateTimeLong(null)).toBe('—')
    })

    it('formatMonthYear — «октябрь 2026»', () => {
      expect(formatMonthYear(ISO)).toBe('октябрь 2026')
      expect(formatMonthYear('')).toBe('—')
    })

    it('formatDateTimeShort — «09.10.2026, 19:30»', () => {
      expect(formatDateTimeShort(ISO)).toBe('09.10.2026, 19:30')
      expect(formatDateTimeShort('')).toBe('—')
    })

    it('хранит настенное время мероприятия и не сдвигает его в пояс браузера или сервера', () => {
      // API отдаёт местное время с поясом сервера (+03:00), а мероприятие может
      // быть в другом поясе. Показ должен остаться 19:30 в любом случае.
      const stored = '2026-10-09T19:30:00+03:00'
      expect(dateFull(stored, 'Europe/Moscow')).toBe('пт, 9 октября')
      expect(dateFull(stored, 'Asia/Yekaterinburg')).toBe('пт, 9 октября')
      expect(dateTime(stored, 'Asia/Yekaterinburg')).toBe('9 октября, 19:30')
      expect(time(stored, 'Europe/Moscow')).toBe('19:30')
      expect(time(stored, 'Asia/Yekaterinburg')).toBe('19:30')
      expect(formatDate(stored, 'Asia/Yekaterinburg')).toBe('9 октября 2026')
      expect(formatDateTimeLong(stored, 'Europe/Moscow')).toBe('9 октября 2026, 19:30')
      expect(formatDateTimeLong(stored, 'Asia/Yekaterinburg')).toBe('9 октября 2026, 19:30')
      expect(formatMonthYear(stored, 'UTC')).toBe('октябрь 2026')
      expect(formatDateTimeShort(stored, 'Asia/Yekaterinburg')).toBe('09.10.2026, 19:30')
    })

    it('истинный UTC-момент переводится в часовой пояс мероприятия', () => {
      // Строка с Z — UTC-момент; пояс мероприятия определяет показ.
      const instant = '2026-10-09T16:30:00Z'
      expect(time(instant, 'UTC')).toBe('16:30')
      expect(time(instant, 'Europe/Moscow')).toBe('19:30')
      expect(time(instant, 'Asia/Yekaterinburg')).toBe('21:30')
      expect(formatDateTimeLong(instant, 'Europe/Moscow')).toBe('9 октября 2026, 19:30')
      expect(formatDateTimeLong(instant, 'Asia/Yekaterinburg')).toBe('9 октября 2026, 21:30')
      expect(formatDate(instant, 'UTC')).toBe('9 октября 2026')
      expect(formatMonthYear(instant, 'Asia/Yekaterinburg')).toBe('октябрь 2026')
      expect(formatDateTimeShort(instant, 'Europe/Moscow')).toBe('09.10.2026, 19:30')
      expect(dateTime(instant, 'Asia/Yekaterinburg')).toBe('9 октября, 21:30')
      // Без пояса момент остаётся UTC, а не поясом браузера.
      expect(time(instant)).toBe('16:30')
      expect(formatDateTimeLong(instant)).toBe('9 октября 2026, 16:30')
    })

    it('пояс мероприятия по умолчанию не зависит от локального пояса раннера', () => {
      // Полночь по UTC в Якутске — уже следующие сутки; граница суток важна.
      expect(dateFull('2026-12-31T20:00:00Z', 'Asia/Yakutsk')).toBe('пт, 1 января')
      expect(formatDate('2026-12-31T20:00:00Z', 'Asia/Yakutsk')).toBe('1 января 2027')
      expect(formatDateTimeShort('2026-12-31T20:00:00Z', 'Europe/Moscow')).toBe('31.12.2026, 23:00')
    })

    it('нигде больше нет разбросанных форматтеров дат', () => {
      // Вернуть копию (свой `formatDate`, `toLocaleDateString`, `Intl.DateTimeFormat`)
      // — упадёт по имени файла: правило дат живёт только в `lib/format.ts`.
      const root = join(process.cwd(), 'resources', 'js')
      const offenders: string[] = []
      const DATE_API = /toLocaleDateString|Intl\.DateTimeFormat|function formatDate\b/

      for (const file of sourceFiles(root)) {
        const relative = file.slice(root.length + 1).replace(/\\/g, '/')
        if (relative === 'lib/format.ts') continue
        if (DATE_API.test(codeOnly(readFileSync(file, 'utf8')))) {
          offenders.push(relative)
        }
      }

      expect(offenders, offenders.join('\n')).toEqual([])
    })
  })

  describe('размер файла: один владелец в format.ts', () => {
    it('humanSize — «0 Б» / «512 Б» / «2 КБ» / «3.0 МБ»', () => {
      expect(humanSize(0)).toBe('0 Б')
      expect(humanSize(512)).toBe('512 Б')
      expect(humanSize(2048)).toBe('2 КБ')
      expect(humanSize(3 * 1024 * 1024)).toBe('3.0 МБ')
      expect(humanSize(-5)).toBe('0 Б')
      expect(humanSize(Number.NaN)).toBe('0 Б')
      expect(humanSize(Number.POSITIVE_INFINITY)).toBe('0 Б')
    })

    it('нигде больше нет второго форматтера размера', () => {
      // Вернуть копию (`formatSize`, свой `humanSize`) или ручную математику
      // `bytes / 1024 / 1024` / `bytes / (1024 * 1024)` — упадёт по имени файла.
      const root = join(process.cwd(), 'resources', 'js')
      const offenders: string[] = []
      const SIZE_FN = /function\s+(?:humanSize|formatSize)\b|const\s+(?:humanSize|formatSize)\s*=/
      const SIZE_MATH = /\/\s*1024\s*\/\s*1024|\(\s*1024\s*\*\s*1024\s*\)/

      for (const file of sourceFiles(root)) {
        const relative = file.slice(root.length + 1).replace(/\\/g, '/')
        if (relative === 'lib/format.ts' || relative === 'lib/mediaLibrary.ts') continue
        const src = codeOnly(readFileSync(file, 'utf8'))
        if (SIZE_FN.test(src) || SIZE_MATH.test(src)) offenders.push(relative)
      }

      expect(offenders, offenders.join('\n')).toEqual([])
    })
  })
})
