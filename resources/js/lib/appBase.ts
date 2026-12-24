/**
 * Базовый путь установки ( temporal dead zone-free ).
 *
 * Сервер подставляет `<base href="/">` при установке в корень домена и
 * `<base href="/sub/">` при установке в подкаталог. От этого значения
 * зависят три вещи: history-роутер, база API и ссылки на файлы из index.html
 * (ссылки на ассеты уже относительные благодаря Vite `base: './'`).
 *
 * Читаем именно атрибут `<base href>`, а не `document.baseURI`: без тега
 * `document.baseURI` был бы равен текущему URL (`/admin/orders`), и база
 * «поехала» бы при каждом переходе. Если тега нет (юнит-тесты, встроенный
 * рендер), возвращаем `/` — поведение корневой установки.
 */
export function detectBasePath(): string {
  if (typeof document === 'undefined') return '/'
  const base = document.querySelector('base[href]')
  const href = base?.getAttribute('href')
  if (!href) return '/'
  try {
    const path = new URL(href, document.location.href).pathname
    return path.endsWith('/') ? path : `${path}/`
  } catch {
    return '/'
  }
}

export const APP_BASE: string = detectBasePath()
