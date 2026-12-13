# NABILET 1.17.9 — отчёт о стабилизации

Дата: 2026-12-13. Ветка: `fix/updater-production-ready`.
Коммит сборки: `7477937f2ed83805a62c7687178bf18d869fd92a`.
База: `478a629f` (`origin/main`) + PR #122 (`ci/hosting-acceptance`).

## 1. Падение CI «Eloquent models name real columns»

Источник: `tools/verify-models-schema.php` не знал таблицу
`oauth_authorization_requests`. Её создаёт миграция приложения
`2026_12_11_000100`, и в `tools/verify-migrations.php` она уже была в списке
таблиц приложения, а в списке моделей — нет. Списки разъехались при слиянии
OAuth-работы (PR #123).

Исправление: таблица добавлена в `APPLICATION_ONLY_TABLES` — тот же приём,
что для остальных `oauth_*` таблиц. Колонки не выдуманы, проверки не отключены.

`RaffleWinner`, `CartItem`, `OrderItem`: расхождений нет. Гейт проверяет все
`$fillable` и `$casts` этих моделей против DDL и не находит ни одного поля,
которого нет в таблице. Ранее перечисленные для них поля были приведены к
схеме в прошлых коммитах.

## 2. CI и полный PHPUnit

| Проверка | Результат |
|---|---|
| PHPUnit (весь набор) | 1729 тестов, 7877 утверждений, 0 падений, 4 skipped, 7 incomplete |
| PHPStan (весь проект) | 0 ошибок |
| `tools/lint.php` | PASS |
| `verify-purity`, `modules --validate`, `verify-migrations` | PASS |
| `verify-state-machines`, `verify-spec-parity`, `verify-contract-schema` | PASS |
| `verify-models-schema` | PASS (был FAIL) |
| `verify-autoload`, `verify-module-structure`, `verify-route-ownership` | PASS |
| `verify-error-envelope` | PASS (был FAIL) |
| `verify-release-version --version=1.17.9` | PASS |
| `vue-tsc --noEmit` | чисто |
| `vitest run` | 612 тестов, 58 файлов — пройдено |
| `npm run build` | успешно |

Исправленные падения (были на `main`):

1. `OAuthFlowTest::test_ordinary_org_admin_cannot_get_test_scopes` — тест
   запрашивал только платформенные scopes, поэтому сервер отказывал целиком.
   Теперь запрос содержит `mcp:read`, и проверяется именно отбрасывание
   `mcp:tests:*`.
2. `OAuthChatGptCycleTest::test_full_chatgpt_cycle_without_resource_on_exchange`
   — инструмент `list_test_scenarios` требует `agent:tests:read`, а тест
   запрашивал `mcp:system:read`. Запрошен нужный scope.
3. `AgentDiagnosticsToolsTest` — жёсткое число 18 разошлось с реестром (27).
   Теперь число берётся из реестра сервера.
4. `InstallerFinalizationTest` — `.env` писался с CRLF на Windows-checkout.
   Запись нормализуется к LF.
5. `NotificationStatusVocabularyTest` — состояния запусков QA (`queued`)
   принимались за копию словаря уведомлений. Модуль QA исключён из скана.
6. `QATest::test_run_store_counts_created_within_window` — отрицательное окно
   превращалось в одну секунду. Теперь отрицательное окно даёт 0.
7. `QATest::test_store_sanitize_removes_nested_secrets` — не маскировались
   `KEY=value` в тексте и значения секретных ключей. Оба случая закрыты.

## 3. PR #122

Ветка `ci/hosting-acceptance` слита в ветку стабилизации без конфликтов
(`git merge-tree` — чисто). Она добавляет: workflow `hosting-e2e.yml`,
Playwright-сценарии покупки и обновления, smoke-установку, тест повторной
отправки билета. Локально прогонялись PHPUnit и vitest; Playwright и стенд
хостинга требуют окружения CI.

## 4. Заказы, платежи и билеты в окне обновления

- `EnforceUpdateQuiesce` (global middleware) отклоняет новые POST/PUT/PATCH/DELETE
  на время окна: 503 `UPDATE_IN_PROGRESS`. Чтение, вход, health, админка
  обновления и платёжные вебхуки остаются доступны.
- Отметка `storage/framework/updates/quiesce.json` самоистекает
  (`quiesce_max_minutes`, 20 минут) и снимается в терминальном статусе.
- `UpdateCheckpoint` считает активные платежи и возвраты без окна по времени.
- `DbSnapshot` снимает дамп в `REPEATABLE READ` после остановки записей,
  пишет `storage/app/updates/{id}/db-snapshot.sql.gz` + sha256, привязан к
  `update_id`. Автоматически не восстанавливается.
- Новый тест `UpdateQuiesceTest` (3 теста): запись получает 503, чтение и
  вебхук проходят, просроченная отметка не блокирует и удаляется.

## 5. Ручное обновление одним ZIP

- Один самодостаточный архив: `manifest.json` внутри, карта SHA-256 всех
  файлов, `release.json`, `vendor`, `dist`.
- Версия, commit и метаданные читаются из архива; клиент их не передаёт.
- Подпись — RSA/SHA-256 над каноническим манифестом, а не над хэшем архива,
  поэтому циклической зависимости нет.
- Сценарий: выбрать ZIP → проверка (подпись, хэши, платформа, применимость) →
  «Обновить» → прогресс по шагам → подтверждённый результат.

## 6. Собранные артефакты (коммит `7477937f`)

Каталог вне репозитория: `C:\Project\nabilet-release-1.17.9`.

| Файл | Размер | SHA-256 |
|---|---|---|
| `hosting/nabilet-hosting-v1.17.9-20261213-210610.zip` | 15 373 079 | `ec7767b9d00e40f4e97ec0cdfc4ab34d5d665c6feeb789ce4101d58e1deefc55` |
| `update/nabilet-update-1.17.9.zip` | 14 812 491 | `fd2e011ba2b338c88ac1829f3186b59554ad6341e8370c3d8f423e3d7fc93f5c` |

Проверка пакета обновления:

```
UPDATE PACKAGE OK version=1.17.9 commit=7477937f… signed=true files=8779
entries=8780 migrations=76 php=8.3.0…9.0.0
```

Оба манифеста подписаны ключом, публичная часть которого лежит в
`config/update-public.pem`. Приватный ключ — вне репозитория:
`~/nabilet-release-keys/update-private-key.pem`.

## 7. Блокировка публикации

Публикация не выполнена. Причина: секрет `NABILET_UPDATE_PRIVATE_KEY_PEM` в
GitHub не задан, а без него CI-сборка релиза останавливается на шаге подписи.
Владельцу нужно добавить содержимое приватного ключа в секрет, затем поставить
тег `v1.17.9`. Артефакты в основную ветку не коммитятся — только GitHub Releases.

## 8. Что не проверено

1. Playwright-сценарии и стенд хостинга (чистая установка, обновление с
   предыдущей версии, покупка, PDF/QR, возврат, восстановление из копии) —
   запускаются в CI, локально стенда нет.
2. Реальное подключение ChatGPT к MCP. Локально проверены три режима на
   уровне тестов: MCP OAuth, диагностический MCP и REST API агента. Это не
   доказательство подключения внешнего клиента.
3. Замер простоя на Timeweb. Инструмент есть (`stageTimings()`, `down_seconds`),
   стенда нет.
4. Восстановление из резервной копии на реальных данных — только тесты.
