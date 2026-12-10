# Тестирование через MCP (Testing Center)

Дата: 2026-12-10 · Версия: 1.17.6

## 1. Два режима

| Режим | Что делает | Где можно | Полномочия |
|---|---|---|
| `diagnostics` | read-only проверки | production | `agent:tests:read` (чтение), `agent:tests:run` (запуск) |
| `sandbox` | функциональные тесты с изменением данных | только изолированное окружение | `agent:tests:run` + `NABILET_QA_SANDBOX=true` и отдельная БД `qa_sandbox` |

Sandbox **технически изолирован**: default-соединение переключается на
отдельную БД `qa_sandbox` (переменные `QA_SANDBOX_DB_*`), которая перед каждым
запуском пересоздаётся (`migrate:fresh`). В production-установке без sandbox
сценарии с изменением данных возвращают код `SANDBOX_NOT_CONFIGURED` и не
трогают данные.

## 2. Сценарии

`list_test_scenarios` возвращает реестр. Кратко:

- `diagnostics.homepage` — витрина отдаёт `#app`;
- `diagnostics.api_health` — `/api/v1/health`;
- `diagnostics.database_invariants` — таблицы, миграции, триггеры;
- `diagnostics.scheduler_heartbeat` — cron;
- `diagnostics.backup_recent` — свежая копия;
- `diagnostics.frontend_assets` — собранные JS/CSS;
- `diagnostics.storage_writable` — права записи;
- `sandbox.ticket_purchase` — мероприятие → заказ → оплата → билет → QR →
  проход → повторный скан (запрет);
- `sandbox.event_crud` — создание/чтение мероприятия;
- `sandbox.queue_roundtrip` — задача через очередь;
- `sandbox.backup_create_verify` — создание и проверка копии.

Тесты используют реальные сервисы приложения (`OrderService`, `TicketService`,
`TicketScanService`, `BackupVerifier`), а не заглушки. Реальные списания,
возвраты денег, письма покупателям и внешние операции не выполняются.

## 3. Инструменты MCP

| Инструмент | Полномочие | Описание |
|---|---|---|
| `list_test_scenarios` | read | реестр сценариев |
| `get_test_environment_status` | read | состояние sandbox |
| `run_test_scenario {scenario}` | run | постановка в очередь |
| `run_test_suite {scenarios[]}` | run | набор сценариев |
| `get_test_run_status {run_id}` | read | состояние, прогресс, heartbeat |
| `get_test_run_result {run_id}` | read | итог и шаги |
| `get_test_run_logs {run_id}` | read | журнал шагов |
| `get_test_artifacts {run_id}` | read | артефакты (пока пусто) |
| `list_test_runs {limit}` | read | последние запуски |
| `cancel_test_run {run_id}` | run | отмена |
| `cleanup_test_run {run_id}` | run | удаление записи запуска (sandbox) |
| `compare_test_runs {run_a, run_b}` | read | сравнение запусков |

Запуски хранятся в `storage/framework/qa/runs/*.json`, переживают перезапуск
воркера. Длительные сценарии выполняются в очереди (джобы
`RunTestScenarioJob`/`RunTestSuiteJob`) с heartbeat; отмена проверяется между
шагами. Параметры типизированы: произвольный PHP/SQL/shell/пути агент
передать не может.

## 4. Центр тестирования в админке

`/api/v1/admin/qa/*` (только системный администратор):
`GET /environment`, `GET /scenarios`, `GET /runs`, `POST /runs` (сценарий),
`POST /runs/suite`, `GET /runs/{id}`, `POST /runs/{id}/cancel`,
`POST /cleanup`. Сценарии с изменением данных требуют подтверждения `confirm=TEST`.

## 5. Ограничения

- Playwright и браузерные тесты выполняются в CI, а не на шаред-хостинге.
- Артефакты (скриншоты/console) пока не создаются — список пуст.
- Приёмка «тест выполнен» = сценарий из реестра, завершившийся со статусом
  `done` и шагами `done`; статус `failed` содержит код и причину.
