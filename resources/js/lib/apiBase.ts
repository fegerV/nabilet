/**
 * База REST API — один владелец правила.
 *
 * Живёт отдельным модулем, чтобы `api.ts` и `frontendErrors.ts` (отправка
 * ошибок в QA) брали один и тот же адрес и не импортировали друг друга
 * циклически. `api.ts` реэкспортирует `BASE_URL` для существующих вызовов.
 *
 * При установке в подкаталог `<base href="/sub/">` даёт `/sub/api/v1`;
 * при корневой установке — `/api/v1`. Явный `VITE_API_BASE_URL` побеждает.
 */
import { APP_BASE } from './appBase'

export const BASE_URL: string = (import.meta.env.VITE_API_BASE_URL as string | undefined)
  ?? `${APP_BASE}api/v1`
