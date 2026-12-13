# Updater 1.17.9 — отчёт о стабилизации

Дата: 2026-12-13. Ветка: `fix/updater-production-ready`.
База: `478a629f` (`origin/main`, PR #123). Механизм обновления не переписывался.

## 1. Что исправлено в откате

| Проблема | Исправление | Тест |
|---|---|---|
| Один путь восстанавливался дважды (`swap_dir` + `backup_dir`) | `UpdateApplier::mergeEntries()` сливает записи по пути, порядок — от глубоких путей к корню | `UpdateRollbackTest::test_rollback_restores_each_path_once_for_swap_and_backup_entries` |
| Нет копии, но цель уже верная → ложный «неполный откат» | Совпадение с `checksum_before` считается выполненной операцией | `test_missing_backup_with_matching_target_counts_as_restored` |
| Копия удалялась до проверки | Сверка хэша копии ДО замены, при расхождении текущий путь не трогается | `test_corrupt_backup_does_not_touch_current_code` |
| Результат удаления не проверялся | Проверка по состоянию диска, причина `delete_failed` в журнале | `test_new_path_is_removed_and_deletion_is_checked` |
| Повторный откат не идемпотентен | Повтор проходит те же правила | `test_repeated_rollback_is_idempotent` |
| Обслуживание снималось без проверки | Applier больше не трогает maintenance; снимает только оркестратор после проверки | `test_rollback_keeps_maintenance_on_until_verified` |
| Проверка шла в старом PHP-процессе | `scripts/verify-installed.php` запускается отдельным процессом; пустая версия — не успех | код + PHPStan (на стенде не прогонялось) |
| Аварийный скрипт расходился с Updater | `scripts/updater-recover.php` повторяет правила и снимает `down` только после проверки | чтение кода, `php -l` |
| Старый журнал без `checksum_before` | Восстанавливается, но с предупреждением `checksum_unknown` в журнале | `UpdaterReliabilityTest` (2 теста) |

## 2. Согласованная точка БД

- `EnforceUpdateQuiesce` (global middleware) останавливает НОВЫЕ операции записи
  на время окна: POST/PUT/PATCH/DELETE получают 503 `UPDATE_IN_PROGRESS`.
  Исключены вебхуки, вход, health, установщик и админка обновления, поэтому
  платежи принимаются и не теряются.
- Отметка живёт в `storage/framework/updates/quiesce.json` и самоистекает
  (`quiesce_max_minutes`, по умолчанию 20 минут). Снимается в терминальном
  статусе и при отмене.
- `UpdateCheckpoint` больше не смотрит на время создания платежа: активные
  платежи и возвраты блокируют обновление независимо от возраста.
- Ожидание завершения фоновых задач: `checkpoint_wait_seconds` (20 с).
- `DbSnapshot` снимает дамп в консистентной транзакции после остановки записей:
  `storage/app/updates/{id}/db-snapshot.sql.gz` + sha256 в журнале, привязано к
  `update_id`. Автоматически НЕ восстанавливается.

## 3. Web-runner

- Шаг не зависит от жизни запроса: `ignore_user_abort(true)` и
  `web_runner_time_limit` (55 с).
- Один шаг на запрос; подмена файлов и миграции — в разных процессах.
- cron (`nabilet:update:tick`) остаётся резервом; блокировки и таймауты
  (`lock_stale_minutes`) без изменений.

## 4. Подпись и релиз

- Ключа нет: `config/update-public.pem` отсутствует, секрет
  `NABILET_UPDATE_PRIVATE_KEY_PEM` не настроен. CI уже требует секрет и
  останавливает сборку без него; случайный ключ не создаётся.
- Подписанный 1.17.9 локально собрать нельзя: нет ключа и нет Composer.
- Инструкция настройки и порядок перехода — `docs/audit/UPDATE-SIGNING.md`.
- Неподписанные артефакты 1.17.8 удалены из рабочего набора.
- **Production-релиз заблокирован до настройки ключа.**

## 5. Проверки на этой машине

Окружение: PHP 8.4.21, Node 24, MySQL 8.4.13 в Docker на `127.0.0.1:3307`,
база `nabilet_test_suite`.

| Проверка | Результат |
|---|---|
| `phpunit tests/Feature/Updater` | 78 тестов, 621 утверждение, 7 incomplete |
| `phpunit` (весь Feature-набор) | 1725 тестов, 7854 утверждения: 1 error, 6 failures, 4 skipped, 7 incomplete |
| PHPStan (весь проект) | без ошибок |
| `vue-tsc --noEmit` | чисто |
| `vitest run` | 607 тестов, 58 файлов — пройдено |
| `npm run build` | успешно |
| `tools/lint.php`, `verify-purity`, `modules --validate`, `verify-migrations`, `verify-state-machines`, `verify-spec-parity`, `verify-contract-schema`, `verify-autoload`, `verify-module-structure`, `verify-route-ownership` | пройдено |
| `verify-models-schema` | FAIL: таблица `oauth_authorization_requests` есть в миграции, но не в spec-схеме |

Оставшиеся 7 падений не связаны с Updater: ни один файл OAuth, Agent,
Installer, Notifications и QA не менялся в этой ветке
(`git diff --name-only origin/main..HEAD` — 62 файла, все про обновление).
`verify-models-schema` падает на том же коммите `origin/main`.

## 6. Что не выполнено

1. Интеграционный сценарий на готовых ZIP (1.17.6 → 1.17.8/1.17.9 с заказом,
   оплатой, билетом, изображениями, OAuth/MCP) — нужен стенд и архив 1.17.6.
2. Подписанный архив 1.17.9 — нужен ключ (см. раздел 4).
3. Замер скорости и реального простоя на Timeweb — нужен стенд. Инструмент
   готов: `stageTimings()` и `down_seconds` в ответе `/status`.
4. Playwright на поднятом стенде — запускается в CI, локально не прогонялся.
5. PR #122 отдельно не сливался: в ветке только база PR #123.
