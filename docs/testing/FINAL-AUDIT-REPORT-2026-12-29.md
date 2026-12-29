# Итоговый отчёт аудита NABILET (2026-12-29)

База: `main`, версия **1.17.18**, последний отправленный commit
`6af18750` (`origin/main`). Рабочее дерево дополнительно содержит
незакоммиченное исправление HALL-001 (геометрический валидатор схем зала) и
тест `tests/Feature/HallGeometryValidatorTest.php`.

## 1. Реестр дефектов

| ID | Подсистема | Серьёзность | Описание | Причина | Затронутые файлы | Исправление | Тест | Результат |
|---|---|---|---|---|---|---|---|---|
| BUG-001 | Тестовая инфраструктура | P1 | Локальный `.env` ломал 76 Feature-тестов | `phpunit.xml` не очищал `NABILET_PLATFORM_ADMINS` | `phpunit.xml` | Принудительно пустой список админов в тестах | Полный Feature-набор | PASS (ранее) |
| BUG-002 | Тестовые данные | P2 | Прошедшая дата в `CheckoutFlowTest` | Зашита дата `2026-12-20` | `tests/Feature/Checkout/CheckoutFlowTest.php` | Дата относительно `now()` | `CheckoutFlowTest` | PASS (ранее) |
| BUG-003 | Билеты / standing | P0 | Покупка N стоячих билетов выпускала 1 билет | Цикл выпуска менял `quantity` исходной позиции | `app/Modules/Tickets/Services/TicketService.php` | Количество считывается до цикла | `ComplexEventLifecycleTest` | PASS (ранее) |
| BUG-004 | Билеты / нумерация | P0 | Коллизия `ticket_number` у быстрых заказов → 500 вебхука | Номер строился из 8 символов ULID заказа | `TicketService.php` | Номер из полного `public_id` заказа | `ComplexEventLifecycleTest` | PASS (ранее) |
| BUG-005 | Бэкапы / CI | P2 | Потеря причины сбоя восстановления; 4 Unit-файла не запускались | Разные ключи `error`/`error_message`; отсутствие testsuite | `BackupRestoreStatus.php`, `RestoreBackupJob.php`, `phpunit.xml` | Единый ключ `error`; testsuite Unit | `Unit (framework)` | PASS (ранее) |
| BUG-006 | Билеты / суммы | P1 | Сумма каждой позиции standing равнялась сумме всего заказа | `total_amount` не пересчитывался при разбиении | `TicketService.php` | `total_amount = unit_price` на билет | `ComplexEventLifecycleTest` | PASS (ранее) |
| MCP-001 | MCP / залы | P1 | `search_halls` отдаёт `public_id`, а `get_hall_schema` требовал числовой `hall_id` | Разные контракты идентификаторов | `GetHallSchemaTool.php`, `SearchHallsTool.php`, `AgentContentService.php` | Принимать `public_id`; возвращать оба идентификатора | `McpDefectRegressionTest::test_search_halls_public_id_passes_to_get_hall_schema` | PASS |
| MCP-002 | MCP / мероприятия | P1 | `validate_event` пропускал неверный часовой пояс, чужую площадку/схему; разные ошибки раскрывали существование чужого объекта | Не было fail-closed проверки организации и полной валидации | `AgentContentService.php` | `AgentScope::resolve()` первым; единые ошибки для чужих/несуществующих объектов | `McpDefectRegressionTest` (валидация, чужая площадка, токен без организации) | PASS |
| MCP-003 | MCP / create_event | P1 | `create_event` принимал только числовые ID, хотя цепочка поиска отдаёт `public_id`; конфликт идентификаторов и чужая схема не проверялись | Несогласованные контракты и отсутствие проверки принадлежности | `CreateEventTool.php`, `AgentActionService.php`, `AgentContentService.php` | Поддержка числовых и публичных ID, отказ при конфликте, проверка опубликованной схемы и её площадки в организации | `AgentWriteFlowTest::test_create_event_works_with_public_ids_from_mcp_chain`, `McpDefectRegressionTest` | PASS |
| MCP-004 | MCP / действия агента | P1 | Повторное исполнение могло запустить бизнес-логику дважды; ошибки доступа/валидации переводили действие в `failed` | Нет блокировки и атомарного сохранения результата; флаг исполнения взводился слишком рано | `AgentActionService.php` | `lockForUpdate()` в транзакции, повторная проверка статуса/TTL/прав/организации, идемпотентный повтор, `failed` только после начала бизнес-исполнения и в отдельной транзакции | `AgentWriteFlowTest::test_prepare_approve_execute_is_idempotent`, `test_execute_without_capability_does_not_mark_action_failed` | PASS |
| MCP-005 | MCP / возвраты | P1 | Длинный ключ идемпотентности переполнял `refunds.public_id` (varchar 26) | `public_id` вычислялся из ключа провайдера | `RefundService.php` | `public_id` — SHA-256 хэш; ключ провайдера отдельно | `PaymentWritePathTest::test_refund_idempotency_key_does_not_overflow_public_id` | PASS |
| PAY-001 | Платежи / возвраты | P1 | Повтор после сбоя провайдера возвращал «успех» без вызова провайдера: запись `failed` (включая компенсацию) считалась успешной | Не различались статусы возврата при повторе | `RefundService.php` | Повтор только через `failed → processing`, та же ключ-идемпотентность, пересчёт остатка через `RefundLedger`, отказ при другой сумме, повторный вызов провайдера; ошибка на повторе снова переводит в `failed` | `RefundRetryTest` (5 тестов) | PASS |
| PAY-002 | Платежи / компенсация | P1 | Компенсационная запись при сбое провайдера не создавалась никогда | Стрелочная функция захватывала `$providerCalled` по значению | `RefundService.php` | Обычное замыкание с захватом по ссылке; компенсация в `OrganizationContext::withoutScope()` | `RefundRetryTest::test_provider_failure_writes_failed_compensation_and_retry_transitions_failed_to_processing` | PASS |
| HALL-001 | Схемы залов / геометрия | P1 | Не было серверной проверки пересечения мест с танцполом, выхода объектов за холст, пересечения танцпола со сценой/столом; узкие проходы не выявлялись | В `HallService` проверялось только пересечение мест между собой по центрам | `app/Modules/Venues/Halls/Domain/HallGeometryValidator.php` (новый), `HallService.php`, `config/nabilet.php` | Универсальный валидатор по габаритам: место 16×16 px, объекты с учётом поворота; ошибки блокируют сохранение, узкий проход — предупреждение (`nabilet.hall.min_passage_px`, по умолчанию 24 px) | `HallGeometryValidatorTest` (7 тестов) | PASS |

## 2. Результаты проверок

Локально (Windows, PHP 8.4.21, MySQL 8.4 на `127.0.0.1:3307`):

| Проверка | Результат |
|---|---|
| `php artisan test tests/Feature/HallGeometryValidatorTest.php` | 7 passed, 15 assertions |
| Hall-схемы + площадки + мероприятия + новые тесты | 213 passed, 1217 assertions |
| Agent + Payments + геометрия + конкурентная бронь | 195 passed, 1052 assertions (до добавления HALL-001) |
| `php artisan test tests/Feature/Agent` после HALL-001 | 71 passed, 593 assertions |
| PHPStan по изменённым файлам | 0 ошибок |
| `php -l` изменённых файлов | без ошибок |
| Схема «Вавилона» (`vavilon-hall-schema.json`) | центр танцпола = центру холста (1055 из 2110), пересечений мест с танцполом — 0, выходов за холст — 0, минимальный проход 49,6 px |

## 3. Оставшиеся проблемы и ограничения

1. **Staging не обновлён до `6af18750`.** Workflow `staging-pull-publish.yml` и
   `staging-qa.yml` в этом окружении не запускались: нет `gh` CLI и
   GitHub-токена. Изменения HALL-001 также не задеплоены.
2. **Реальная приёмка MCP через ChatGPT (Nabilet2)** не выполнялась: нет
   безопасного доступа к staging-админке и данным. Нужно создать изолированные
   QA-мероприятия на staging и проверить цепочку `search_venues → search_halls →
   get_hall_schema → validate_event → create_event → approve → confirm_agent_action`.
3. **Конкурентные регрессионные тесты approve/reject/execute** с реальными
   параллельными соединениями не добавлены. Есть последовательные тесты
   идемпотентности и защиты от повторного исполнения.
4. **Предупреждения геометрического валидатора** возвращаются API и MCP
   (`validate_hall_schema`), но редактор залов пока их не отображает — только
   блокирующие ошибки. Нужна доработка UI.
5. **Внешние контуры** (живые ЮKassa, SMTP, OAuth-провайдеры, Yandex Disk,
   Android Checker/киоск, нагрузка k6, браузерный E2E на стенде, чистая
   установка и обновление на хостинге) требуют аккаунтов, оборудования и
   доступа и в этом цикле не проверялись.
6. **Полный CI** на новый коммит не запускался: изменения ещё не закоммичены и
   не отправлены.

## 4. Релиз и commit SHA

- Версия: **1.17.18**.
- `origin/main`: `6af18750` («fix(payments): retry failed refunds only through failed -> processing»).
- Незакоммиченные изменения: `HALL-001` (`HallGeometryValidator`, интеграция в
  `HallService`, конфигурация, тест).
