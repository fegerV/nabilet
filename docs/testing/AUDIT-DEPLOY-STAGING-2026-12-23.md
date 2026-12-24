# Аудит `deploy-staging.yml` и стабилизация после v1.17.17 (2026-12-23)

База: `main` на `d387f6f9` (релиз `v1.17.17`, тег `v1.17.17`, release run
`51324954688`, 7 ассетов с подписанным манифестом). Ветка этой работы:
`feat/staging-qa-hardening`. **Новый релиз не создаётся до проверки staging.**

## 1. Аудит `.github/workflows/deploy-staging.yml`

| Проверка | Было | Стало |
|---|---|---|
| Разрешение Git ref | `inputs.ref` мог разрешаться несколько раз (gates, package, deploy); ветка способна «уехать» между проверкой и выкладкой | Один job `resolve` (`git rev-parse HEAD`), все последующие job'ы чекаутят только `needs.resolve.outputs.sha` и сверяют `git rev-parse HEAD` с ним; `ci.yml` / `hosting-e2e.yml` получили `inputs.sha` |
| Подпись update-safe архива | `NABILET_UPDATE_PRIVATE_KEY_PEM` необязателен; `apply-on-server.sh` принимал 3 аргумента и мог применить архив по `--sha256` без подписи | Ключ обязателен; `verify-release-artifact.php --check-signature`; `apply-on-server.sh` требует 4-й аргумент (подписанный `manifest.json`) и `--require-signature`; `nabilet:update:apply --require-signature` отказывает без манифеста/подписи; `--sha256` в workflow и удалённом скрипте отсутствует |
| Секреты | только `STAGING_*` | без изменений; передача только через `env:`, production не упоминается |
| Деструктивные операции | запрещены гейтом | без изменений (`migrate:fresh`, `db:wipe`, `DROP DATABASE`, `rm -rf` в гейте красные) |
| Бэкап и конечный автомат | `backup:run --local --mode=full`, `nabilet:update:apply` + отдельные `nabilet:update:tick` | без изменений |
| Smoke и отчёт | health/version/commit, QA-отчёт, read-only OAuth smoke, `staging-report.json` | расширено полем `manifest_signed: true`, `requested_ref`, `archive_sha256` |

Гейт: `tools/verify-staging-deploy.php` — **60/60 PASS**.

## 2. Что изменено в ветке

### 2.1. Единый неизменяемый commit SHA (п. 2)
- `.github/workflows/deploy-staging.yml`: job `resolve`, `inputs.sha` в
  `ci.yml`, 3 проверки `git rev-parse HEAD` против `needs.resolve.outputs.sha`.
- `.github/workflows/ci.yml`, `.github/workflows/hosting-e2e.yml`:
  `inputs.sha` → `ref: ${{ inputs.sha || github.sha }}`, `sha: ${{ inputs.sha }}`.

### 2.2. Обязательная подпись (п. 3)
- `scripts/deploy/apply-on-server.sh`: 4 аргумента, проверка поля `signature`
  до применения, `--require-signature`, никакого `--sha256`-фолбэка.
- `app/Modules/Updater/Console/UpdateApplyCommand.php`: опция
  `--require-signature` (отказ без `--manifest` или с пустой подписью до
  постановки в очередь).
- `tests/Feature/Updater/UpdateApplyCommandTest.php`: 3 новых теста
  (нет манифеста → 1, неподписанный → 1, подписанный → 0).

### 2.3. Приём ошибок фронтенда (п. 8)
- `app/Modules/QA/Support/FrontendErrorSanitizer.php`, `FrontendErrorStore.php`,
  `FrontendErrorController.php`; `POST /api/v1/qa/frontend-errors`
  (`throttle:30,1`), `GET /api/v1/admin/qa/frontend-errors`,
  `frontend_errors` в `GET /admin/qa/report`.
- `resources/js/lib/frontendErrors.ts`: `window.onerror`, `unhandledrejection`,
  HTTP-ошибки из `api.ts`; дедупликация, пачки, `sendBeacon`/`fetch keepalive`;
  обезличивание (токены, JWT, приватные ключи, e-mail, телефон, карты, query).
- `resources/js/lib/apiBase.ts`, `resources/js/main.ts`, `resources/js/lib/api.ts`.
- Тесты: `tests/Unit/FrontendErrorSanitizerTest.php` (6),
  `tests/Feature/QA/FrontendErrorTest.php` (3),
  `tests/Unit/frontendErrors.test.ts` (12).

### 2.4. Тестирование уже установленного staging (пп. 5, 6, 7, 9, 10, 11)
- `.github/workflows/staging-qa.yml`: ручной запуск, режимы
  `smoke | functional | regression | oauth | visual | install-subdir | upgrade`,
  один SHA, `environment: staging`, только `STAGING_*`, опциональное создание
  Issues (`create_issues`), без обновления/переустановки/удаления БД staging.
- `playwright.staging.config.ts` + `tests/e2e/staging/*` (`smoke`, `functional`,
  `oauth`, `visual`, `install-subdir`, `qa-reporter.ts`, `helpers.ts`).
- `scripts/qa/staging-qa-smoke.php`, `merge-qa-report.php`,
  `create-github-issues.mjs`, `subdir-router.php`, `subdir-stand.sh`.
- `tools/verify-staging-qa.php` + шаг в `ci.yml` — **55/55 PASS**.

### 2.5. Поддержка установки в подкаталог (п. 11)
- `vite.config.ts`: `base: './'`, относительный `navigateFallback`.
- `resources/js/lib/appBase.ts`, `apiBase.ts`, `router/index.ts`: базовый путь
  из `<base href>` для API и history-роутера.
- `routes/web.php`, `EventPageShell.php`, `EventPageController.php`,
  `install.blade.php`: `<base href="/">` / `<base href="/sub/">`, PWA-манифест,
  пути мастера установки.
- `scripts/smoke/router-smoke.php`, `scripts/qa/subdir-router.php`: эмуляция
  подкаталога; `tests/Unit/appBase.test.ts` (4).

### 2.6. Документация (пп. 4, 13)
- `docs/STAGING-TIMEWEB.md` — пошаговое подключение TimeWeb по SSH, отдельный
  ключ, `known_hosts`, `SITE_ROOT`, Environment `staging`, ключ подписи,
  первое развёртывание и тестирование **daragent.ru**.
- Обновлён `docs/DEPLOY-STAGING.md` (подпись обязательна).

## 3. Фактически выполненные проверки (локально)

| Проверка | Результат |
|---|---|
| `php -l` всех изменённых PHP | без ошибок |
| `php tools/verify-staging-deploy.php` | 60/60 PASS |
| `php tools/verify-staging-qa.php` | 55/55 PASS |
| `php tests/run.php FrontendErrorSanitizerTest` | 6 passed, 47 assertions |
| `php tests/run.php` (ядро) | 1110 passed, 0 failed, 2886 assertions |
| `vitest run` (полный набор) | 62 файла, 633 теста passed |
| `vue-tsc --noEmit` | 0 ошибок |
| `vite build --config vite.config.ts` | успешно, `./assets/...` в `dist/index.html` |
| PHPStan level 5 | `[OK] No errors` |
| `verify-secrets.php` | OK (синтетические фикстуры JWT/PEM собираются из частей) |
| CI PR #136 (`20520bdd`) | 9/9 job success (включая оба clean-run hosting acceptance) |

### Регрессии, пойманные CI и исправленные в этой ветке

1. **`scripts/smoke/router-smoke.php`**: добавленная логика подкаталога выводила
   префикс из `dirname(SCRIPT_NAME)`, но встроенный PHP-сервер кладёт в
   `SCRIPT_NAME` *запрошенный путь* (`/assets/index-*.js`), из-за чего `/assets`
   отрезался и статика уходила в SPA-оболочку (`text/html`) → падали все
   браузерные smoke-тесты. Откачено: для подкаталога есть отдельный
   `scripts/qa/subdir-router.php` с явным `/nabilet`.
2. **`app/Modules/Updater/Services/UpdateHttpVerifier.php`**: проверка после
   swap'а искала только `/assets/...`, а Vite `base: './'` отдаёт `./assets/...`
   → `@upgrade` падал с `UPDATE_HTTP_ASSETS_MISSING`. Приняты обе формы,
   относительные пути раскрываются через `<base href>`; добавлен Feature-тест
   `test_relative_assets_with_base_href_are_verified`.

Локально loopback TCP к БД на этой машине заблокирован, поэтому PHPUnit Feature
и Playwright здесь не выполняются — их покрывают CI-job'ы по этому PR.

## 4. Оставшиеся ограничения

1. **Постоянный staging не проверен**: секреты `STAGING_*` и Environment
   `staging` не заданы в репозитории; первый деплой и прогон QA делаются по
   `docs/STAGING-TIMEWEB.md` на daragent.ru. Workflow `deploy-staging.yml` и
   `staging-qa.yml` не запускались на реальном хостинге.
2. **Подписанный манифест применим только к более новой версии**
   (`ReleaseManifest::appliesTo`): повторное развёртывание того же `version`
   требует бампа версии; обход по SHA-256 намеренно закрыт.
3. **Функциональные Playwright-тесты staging** создают отдельную тестовую
   организацию и синтетические данные, но не проводят реальную оплату
   (бронь места снимается по API) — живые платёжные ключи staging не нужны.
4. **Режимы `install-subdir` и `upgrade`** выполняются на одноразовых
   CI-стендах (БД `subdir_smoke`, `install_smoke`, `upgrade_smoke`), а не на
   постоянном staging: переустанавливать рабочий сайт запрещено.
5. **Создание GitHub Issues** опционально (`create_issues: true`) и требует
   прав `issues: write`; дедупликация по отпечатку не заменяет ручную
   триажку и может пропустить один и тот же дефект под разными формулировками.
6. **Отчёт frontend-ошибок** обезличен, но содержит путь страницы и текст
   сообщения; хранилище ограничено 2000 записями и не является заменой
   полноценного мониторинга (Sentry и т. п.).
