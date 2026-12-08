# Nabilet — итоговая сдача: обновления «в один клик» и подключение ИИ-агентов

Дата: 2026-12-08 · Ветка: `fix/agent-integration-modes` · PR #123 · База: `main` (0330a223)

Статус: **код и тесты готовы; коммерческий релиз заблокирован внешними ограничениями** (нет доверенного приватного ключа подписи, GitHub Releases пусты, нет доступа к Timeweb и реального ChatGPT OAuth). Ниже — честная матрица, без фиктивных подтверждений.

---

## 1. Найденные причины существующих проблем

| Проблема | Причина |
|---|---|
| «Актуальная версия» при ошибке проверки | `available=null` показывался как «актуально»; проверка подписи была после сравнения версий; неподписанный ответ со старой версией выглядел успешным |
| Ручные действия при обновлении | ввод версии/SHA-256, слов UPDATE/ROLLBACK, отдельных миграций/кеша/бэкапа в основном сценарии |
| Нет канала релизов | GitHub Releases пусты; архивы в `releases/` без подписи (`signature` пустое) не образуют опубликованный канал |
| DONE без доказательства | зависел от локального PHP-процесса и версии из config, а не от фактического web runtime |
| Бэкап не гарантирован | достаточно было старой полной копии; `sync`-очередь могла выполнить бэкап в HTTP |
| Потеря OAuth-контекста | POST входа/согласия с потерянной сессией редиректил на `/oauth/authorize` без параметров (`missing_client_id`) |
| SSRF/недоступный DNS в CIMD | запрос допускался при недоступном DNS; IP не закреплялся; размер проверялся после скачивания; клиент кешировался бессрочно |
| Нет страницы обслуживания | SPA полностью зависела от приложения; во время замены кода/недоступной БД статус был недоступен |
| Нет идентичности сборки | версия бралась из config; commit SHA не проверялся пост-фактум |

## 2. Исправленные недостатки

- **Коммит `951b4af4`** — агент: диагностический MCP (`/mcp-test`), REST для GPT Actions, журнал MCP-запросов, вкладки интерфейса, минимальные права, диагностика.
- **Коммит `254dc7c7`** — версия 1.17.6, архивы hosting/update-safe (без подписи — созданы до настройки ключа).
- **Коммит `47c99106`** — идентичность сборки, подписанная ручная загрузка, независимая страница обслуживания, `UpdateHttpVerifier`, `UpdatePreflight`, CIMD-политика, OAuth-фиксы, UI, тесты.

Подробные изменения — в `docs/audit/UPDATE-AGENT-ACCEPTANCE.md`.

## 3. Новая архитектура

- **Источник истины о сборке** — `release.json` внутри архива (version/commit_sha/build_date/channel). Читается `InstalledRelease` (System), отдаётся из `/api/v1/health` (`commit`), сверяется `UpdateHttpVerifier` и пост-проверкой архива с подписанным манифестом. Легас-архив без `release.json` → «неизвестно», не «актуально».
- **Конечный автомат** (`UpdateOrchestrator`) — проверка манифеста → память `release_selected` в журнале → preflight → скачивание по тегу версии → verify размера/SHA → распаковка → сверка `archive_identity` → свежий полный бэкап → maintenance → подмена файлов → миграции → `UpdateHttpVerifier` (до/после maintenance) → DONE только после проверок.
- **Подписанная загрузка** — zip + `manifest.json`; подпись/версия/commit/checksum/совместимость до сохранения; `manifestFor()` повторно сверяет сохранённый манифест.
- **Страница обслуживания** — `public_html/maintenance.php` читает `storage/app/updates/*/state.json` и `tick.marker` без Laravel/vendor/SPA.
- **CIMD** — `CimdNetworkPolicy::addresses()/publicAddress()` (A/AAAA, public-only, запрет multicast/NAT64/6to4), пин IP через `CURLOPT_RESOLVE`, лимиты, TTL, отказ при недоступном DNS.
- **ОAuth** — `expiredRequest()` для потерянной сессии, `session()->regenerate()` после входа.
- **Ротация ключей** — `updates.public_keys` (JSON из `NABILET_UPDATE_PUBLIC_KEYS`) + `public_key` образуют набор доверенных ключей; `ManifestVerifier` принимает подпись при совпадении хотя бы с одним. Безопасное переходное окно при смене ключа подписи.

## 4. Изменённые файлы (коммит 47c99106, 37 файлов)

- `app/Modules/System/Services/InstalledRelease.php` (новый), `app/Modules/System/Http/Controllers/HealthController.php`
- `app/Modules/Updater/Services/UpdateHttpVerifier.php` (новый), `UpdateOrchestrator.php`, `UpdateApplier.php`, `UpdateFeed.php`, `UpdatePreflight.php`, `ArchiveDownloader.php`, `LocalBackupStatus.php`
- `app/Modules/Updater/Domain/ReleaseManifest.php` (+`commit_sha`), `app/Modules/Updater/Models/SystemUpdate.php`
- `app/Modules/Updater/Http/Controllers/Admin/UpdateController.php` (подписанная загрузка)
- `app/Modules/OAuth/Support/CimdNetworkPolicy.php` (новый), `OAuthClientResolver.php`, `OAuthAuthorizeController.php`
- `public_html/maintenance.php` (новый), `scripts/build-hosting-zip.php`, `tools/verify-release-artifact.php`, `.github/workflows/release-hosting.yml`
- `resources/js/pages/admin/AdminUpdatesPage.vue`, `AdminAgentPage.vue`, `components/admin/agent/AdminOAuthPanel.vue`
- `docs/openapi.yaml`, `nabilet_core_spec/openapi.yaml` (commit в HealthResponse)
- Тесты: `InstalledReleaseTest`, `UpdateHttpVerifierTest`, `UpdatePreflightTest`, `CimdNetworkPolicyTest` (новые); дополнены `HealthEndpointTest`, `OAuthFlowTest`, `OAuthAdminTest`, `ManifestVerifierTest`, `UpdateApiTest`, `adminUpdates.test.ts`, `tests/e2e/update-interface.spec.ts`
- `docs/audit/UPDATE-AGENT-ACCEPTANCE.md`

## 5. Скриншоты

Интерфейс в браузере локально не прогонялся (`net::ERR_NETWORK_ACCESS_DENIED`); E2E Playwright не выполнялся. Скриншоты не прикладываются — это не заменяется заявлением о готовности UI.

## 6. Результаты тестирования (фактические логи)

| Прогон | Результат |
|---|---|
| `php vendor/bin/phpunit` | **OK — 1613 тестов, 7233 утверждений, 1 skip** |
| `php tests/run.php` | PASS — 1094 методов, 2806 утверждений, 0 failed |
| `php -d memory_limit=2G vendor/bin/phpstan analyse` | [OK] No errors |
| `npx vue-tsc --noEmit` | без ошибок |
| `npm run test` (vitest) | 58 файлов / 605 тестов passed |
| `npm run build` | Vite build OK, 85 чанков |
| `php tools/verify-openapi.php docs/openapi.yaml` | PASS 11/11 (147 op) |
| `php tools/verify-spec-parity.php` | PASS 6/6 |
| `php tools/verify-migrations.php` | 16 passed, 0 failed |
| `php tools/verify-autoload.php` | PASS |
| Сборка ZIP `--version=1.17.6` и `verify-release-artifact.php --expected-commit=…` | **ARTIFACT OK — 8751 entries, sha256 сверен, release.json+maintenance.php присутствуют** |

Локальная БД: MariaDB 11.4.5 `127.0.0.1:3307`.

## 7. Матрица release gates

| Gate | Статус | Основание |
|---|---|---|
| Полный PHPUnit + PHPStan + typecheck + vitest + build | ✅ Подтверждено | см. §6 |
| Сборка/верификация релизного ZIP (release.json, maintenance.php, commit) | ✅ Подтверждено | ARTIFACT OK |
| Скрипты верификации (openapi, parity, migrations, autoload) | ✅ Подтверждено | все зелёные |
| CIMD-безопасность (SSRF/IP/DNS/лимиты/TTL) | ✅ Подтверждено | юнит + feature + подмена резолвера |
| OAuth-цикл без потери контекста | ✅ Подтверждено | OAuthFlowTest/OAuthAdminTest |
| Опубликованный подписанный stable | ⛔ Заблокировано | GitHub Releases пусты; нет доверенного `NABILET_UPDATE_PRIVATE_KEY_PEM` в CI |
| Обновление предыдущего stable из ZIP (данные/медиа/OAuth/MCP) | ⛔ Заблокировано | нет стенда с предыдущим подписанным релизом и коммерческими данными |
| Timeweb: cron, лимиты PHP, ZipArchive, atomic rename, ресурсы | ⛔ Заблокировано | нет доступа к Timeweb; `cron.php` требует artisan |
| Реальный ChatGPT OAuth + `tools/call` внешним клиентом | ⛔ Заблокировано | нет фактического подключения |
| Сохранность заказов/платежей/медиа при настоящем обновлении | ⛔ Заблокировано | сценарий обновления предыдущего релиза не выполнен |
| Безопасное завершение активных продаж/webhook во время maintenance | ⛔ Не подтверждено | требуется целевая проверка согласованности/доставки |
| Ротация доверенных ключей | ✅ Реализовано | `updates.public_keys` + `public_key` (мультиключи), подпись по любому валидному ключу, тесты ротации/отзыва |
| Браузерные E2E | ⛔ Не подтверждено | Playwright локально невозможен (`ERR_NETWORK_ACCESS_DENIED`) |

## 8. Инструкция разработчика по выпуску stable

1. Убедиться в зелёных gates (§6) на ветке перед мержем.
2. Настроить **доверенный** `NABILET_UPDATE_PRIVATE_KEY_PEM` в секретах GitHub Actions (один на всё время; НЕ генерировать случайный на каждой сборке).
3. Выпустить **новую** версию (не пересобирать 1.17.5/1.17.6 под теми же номерами; не заменять опубликованные артефакты).
4. `release-hosting.yml` сгенерирует `config/update-public.pem`, подпишет манифест, прогонит `verify-release-artifact.php --check-signature --expected-commit=$GITHUB_SHA` и опубликует GitHub Release + тег `v{version}` с архивом и `manifest.json`.
5. Проверить канал: `curl https://github.com/fegerV/nabilet/releases/latest/download/manifest.json` (подписанный), архив по тегу `v{version}`.
6. Отдельно проверить архив на Timeweb (cron, лимиты, ZipArchive, rename) и сценарий обновления предыдущего релиза.

## 9. Инструкция администратора

1. Один раз настроить cron: `* * * * * php /path/to/nabilet/artisan schedule:run >> /dev/null 2>&1`.
2. «Обновления» → «Проверить обновления» → «Обновить сейчас» → подтвердить окно. Вкладку можно закрыть — операции выполняет сервер.
3. Откат доступен только если миграции не начались; при неопределённом состоянии БД система остаётся в режиме обслуживания и показывает инструкцию.
4. При ошибке подписи, недоступности исполнителя или неопределённом состоянии БД — не обходить проверки.

## 10. План перехода действующих установок

1. Доставить **проверенный переходный пакет** с доверенным публичным ключом и постоянным исполнителем (cron). Это последнее обязательное ручное обновление.
2. Существующий `.env` может переопределить новые defaults пустыми значениями — миграция конфигурации `updates.feed_url/public_key/channel` требует отдельной проверки (известный риск).
3. Не отключать проверку подписи, не менять APP_KEY/issuer/регистрации/токены.

## 11. Подписанный релизный пакет

**Не предоставлен**: нет доверенного приватного ключа подписи (`NABILET_UPDATE_PRIVATE_KEY_PEM` только в несуществующем CI-секрете), GitHub Releases пусты. Доступны только неподписанные архивы 1.17.6 из `releases/`. С появлением ключа ротация поддерживается через `updates.public_keys` (§6.1 `docs/ONE_CLICK_UPDATE.md`).

## 12. Внешние блокеры и необходимые однократные настройки

- Доверенный приватный ключ подписи + публикация GitHub Release (централизованно).
- Реальный стенд Timeweb: cron, лимиты PHP, ZipArchive, atomic rename, ресурсы.
- Реальный ChatGPT OAuth + `tools/call`.
- Стенд с предыдущим подписанным релизом и коммерческими данными для интеграционного сценария обновления.
- Миграция конфигурации defaults для существующих `.env` (риск: старый `.env` может явно переопределять `updates.feed_url/public_key/channel` пустыми значениями).
- Браузерный E2E-прогон Playwright (локально невозможен).
