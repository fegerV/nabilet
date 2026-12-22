# Отчёт о дефектах (BUG_REPORT)

Дата: 2026-12-22  
База: `main`, релиз 1.17.14 (`e27d010a`)

## Сводка

| ID | Приоритет | Область | Суть | Статус |
|---|---|---|---|---|
| BUG-001 | P1 | Тестовая инфраструктура | `phpunit.xml` не изолировал `NABILET_PLATFORM_ADMINS`: локальный `.env` ломал 76 Feature-тестов | Исправлен |
| BUG-002 | P2 | Тестовые данные | `CheckoutFlowTest` использовал прошедшую дату `2026-12-20` | Исправлен |
| BUG-003 | P0 | Билеты / standing | При покупке N билетов стоячей зоны выпускался 1 билет, а `quantity` позиции заказа перезаписывалось на 1 при оплате N×цены | Исправлен |
| BUG-004 | P0 | Билеты / нумерация | Номер билета из 8 символов ULID заказа сталкивался у заказов в одном ~256-мс окне → `UNIQUE`-ошибка вебхука, оплаченный заказ без билетов | Исправлен |
| BUG-005 | P2 | Восстановление из бэкапа / CI | `BackupRestoreStatus::finish()` читал только `error_message`, а job передаёт `error` → оператор видел «Неизвестная ошибка»; 4 Unit-файла на PHPUnit не запускались ни ядром, ни `phpunit.xml` | Исправлен |
| BUG-006 | P1 | Билеты / суммы позиций | При разбиении позиции standing на N билетов каждая строка `order_items` получала `total_amount` всего заказа (N × цена) вместо цены одного билета | Исправлен |

Открытых P0/P1 после исправлений нет. Непроверенные области (живые платежи,
браузерный E2E, нагрузка) перечислены в `TEST_RESULTS.md` как ограничения, а не
как подтверждённые дефекты.

---

## BUG-001 (P1) — Негерметичный `phpunit.xml`: 76 падений из-за локального `.env`

**Исходное состояние (baseline):** `Tests: 1720, Assertions: 7496, Failures: 77,
Skipped: 4`.

**Причина.** В локальном `.env` задано `NABILET_PLATFORM_ADMINS=admin@nabilet.local`.
`phpunit.xml` включал `NABILET_SINGLE_TENANT_ADMIN=true`, но не очищал список
платформенных администраторов. Из-за непустого списка `single_tenant_admin`
переставал действовать, и тестовый администратор организации получал 403
`PLATFORM_ADMIN_REQUIRED`, 404 при поиске пользователя (нет членства в
организации) или 0 строк в поиске. Это дало 403 в Agent/Backups/Matrix/
PaymentSettings/Updater/QA/System/Privacy/LogViewer/EarlyAccess/Referral/
EmergencyMode/LocalBackup/YandexDownload/AdminBackupDownload и 404/0 в
`PasswordPolicyTest`, `UserSessionRevocationTest`, `LikeFilterEscapingTest`.

**Исправление.** В `phpunit.xml` добавлено
`<env name="NABILET_PLATFORM_ADMINS" value="" force="true"/>` с пояснением.
Тесты больше не зависят от локального `.env`; в CI `.env` берётся из
`.env.example`, где список пуст.

**Проверка.** Подмножество `CheckoutFlowTest|PasswordPolicyTest|
LikeFilterEscapingTest|PaymentSettingsTest|QATest|UserSessionRevocationTest`:
`OK (37 tests, 203 assertions)`. Полный набор — см. `TEST_RESULTS.md`.

---

## BUG-002 (P2) — Зашитая прошедшая дата в `CheckoutFlowTest`

**Симптом.** `readiness` возвращал `event_date_future=false`, запуск продаж
отклонялся.

**Причина.** В фикстуре стояло `'starts_at' => '2026-12-20 19:00:00'`; на дату
прогона (2026-12-22) это уже прошлое.

**Исправление.** `tests/Feature/Checkout/CheckoutFlowTest.php`: дата заменена на
`now()->addDays(10)->format('Y-m-d H:i:s')`.

**Проверка.** `CheckoutFlowTest` в составе подмножества и полного прогона — PASS.

---

## BUG-003 (P0) — Покупка нескольких билетов standing выпускала один билет

**Как обнаружено.** Новый сценарий
`ComplexEventLifecycleTest::test_standing_capacity_is_enforced_and_group_purchase_issues_tickets`:
покупка 3 билетов «Вавилон» (30 000 ₽ × 3 = 90 000 ₽) проходила оплату,
`available_quantity` уменьшалось на 3, но в `tickets` появлялась 1 запись.

**Причина.** В `TicketService::issueTicketsForOrderScoped()`
(`app/Modules/Tickets/Services/TicketService.php`) цикл выпуска был записан как
`for ($i = 0; $i < max(1, (int) $item->quantity); $i++)`. Первая же итерация
выполняла `$orderItem->update([... 'quantity' => 1])`, меняя тот же объект
`$item`, поэтому условие цикла на следующей итерации становилось ложным.
Итог: покупатель платил за N билетов, получал 1, а позиция заказа содержала
`quantity = 1` (искажались возвраты и отчётность).

**Исправление.** Количество считывается до цикла:
`$quantity = max(1, (int) $item->quantity); for ($i = 0; $i < $quantity; $i++)`.
Дополнительно копия позиции для билетов `i > 0` формируется без билетных
полей (`public_id`, `ticket_number`, QR и др.), JSON-касты кодируются в строку,
`created_at` приводится к формату MySQL — иначе вставка копии падала на
`UNIQUE(ticket_number)`/«Array to string conversion»/неверной дате. Сумма
каждой позиции пересчитывается по цене одного билета — см. BUG-006.

**Регрессия.** Тот же тест: 3 билета `issued`, 3 уникальных `qr_payload`,
`available_quantity = 297`, переполнение remaining=2 запросом на 3 → 409 без
списания. Финансовый тест: заказ на 2 стоячих билета даёт 2 билета.

---

## BUG-004 (P0) — Коллизия номеров билетов у быстро созданных заказов

**Как обнаружено.** `ComplexEventLifecycleTest::test_financial_report_reconciles_with_payments_and_refunds`:
три последовательных заказа в одном тесте; на третьем вебхук оплаты ответил
500: `Duplicate entry 'TCK-01MADAZX-001' for key 'order_items.uq_order_items_ticket_number'`.

**Причина.** `TicketService` формировал номер как
`TCK-{strtoupper(substr($order->public_id, 0, 8))}-{seq}`. Первые 8 символов
ULID кодируют время с шагом около 256 мс, поэтому два разных заказа,
оформленных почти одновременно, получают одинаковый префикс и `seq = 1`.
Уникальный индекс отклонял второй INSERT; вебхук падал, заказ мог остаться
оплаченным без выпущенных билетов. В реальном трафике это воспроизводится при
покупках в одном временном окне (акции, открытие продаж).

**Исправление.** Номер строится от полного `public_id` заказа:
`TCK-{ORDER_PUBLIC_ID}-{NNN}` (34 символа ≤ `varchar(100)`, глобально
уникален вместе с последовательностью внутри заказа).

**Регрессия.** Финансовый тест: 3 заказа (включая два, созданных подряд)
оплачиваются без 500, выпускается 4 билета, все номера и QR уникальны;
повторный вебхук не создаёт дублей.

---

## BUG-005 (P2) — Потеря причины сбоя восстановления и неподключённые Unit-тесты

**Как обнаружено.** `php tests/run.php` печатает `NOT RUN` для 4 файлов
`tests/Unit/*` (они используют PHPUnit/`Tests\TestCase`): `AchievementPolicyTest`,
`BackupRestoreGuardTest`, `BackupRestoreStatusTest`, `CimdNetworkPolicyTest`.
`phpunit.xml` содержал только `tests/Feature`, поэтому эти 4 файла не
выполнялись нигде, включая CI. Ручной запуск дал 1 падение:
`BackupRestoreStatusTest::test_finish_failure_records_error_and_state` —
ожидалась строка `MySQL restore failed`, получено «Неизвестная ошибка».

**Причина.** `BackupRestoreStatus::finish()` читал только
`$result['error_message']`, а `RestoreBackupJob` и тест передают
`['error' => $reason]`. Два вызова job использовали `error_message`, четыре -
`error`. При реальном сбое восстановления оператор в статусе видел
«Неизвестная ошибка» вместо причины — терялась диагностика инцидента.

**Исправление.**
- `RestoreBackupJob.php`: оба вызова приведены к ключу `error`.
- `BackupRestoreStatus.php`: `finish()` читает `$result['error']` (без
  дублирующей ветки `error_message`).
- `phpunit.xml`: добавлен testsuite `Unit (framework)` с явным перечнем 4 файлов
  (остальные `tests/Unit` — самодостаточные для `tests/run.php`), чтобы CI-job
  `phpunit` их исполнял.

**Проверка.** `php vendor/bin/phpunit --no-coverage --testsuite "Unit (framework)"`:
`OK (16 tests, 75 assertions)`. Полный Feature-прогон — см. `TEST_RESULTS.md`.

---

## BUG-006 (P1) — При разбиении позиции на билеты искажалась сумма позиций

**Как обнаружено.** При повторном просмотре исправления BUG-003: цикл создаёт
N строк `order_items` с `quantity = 1`, но `total_amount` не пересчитывался.
Для заказа из 3 стоячих билетов по 30 000 ₽ каждая строка сохраняла
`total_amount = 9 000 000`, то есть сумма позиций заказа становилась 27 000 000
при итоге заказа 9 000 000. Ошибка существовала и до исправления BUG-003 (одна
позиция с `quantity=1` и суммой 9 000 000), но размножение копий её усилило.

**Причина.** `TicketService` обновлял `quantity => 1` без пересчёта
`total_amount`; копия позиции наследовала сумму всей строки. Возвраты,
карточка заказа и любой отчёт по `order_items.total_amount` видели завышенные
суммы.

**Исправление.** `TicketService`: для каждого билета
`total_amount = unit_price` (один билет = одна позиция). `unit_price` и
`discount_amount/fee_amount` не меняются: в текущих путях оформления
(корзина, прямой заказ) строка создаётся как `quantity × unit_price`, скидки и
бонусы хранятся на уровне заказа.

**Регрессия.** `ComplexEventLifecycleTest::test_standing_capacity_is_enforced_and_group_purchase_issues_tickets`:
3 позиции, у каждой `total_amount = 3 000 000`, сумма позиций равна
`orders.total_amount = 9 000 000`.

---

## Проверенные негативные сценарии без дефектов

- повторная бронь одного места и переполнение standing → 409, остаток не
  уходит в минус;
- недоплата по вебхуку → заказ не оплачен, билеты не выпущены, создан
  автовозврат;
- повторный вебхук → без второго платежа/capture/билета;
- повторный возврат → 4xx, сумма возвратов не превышает оплату;
- повторное сканирование билета → 409 `already_used`, запись `admitted` одна;
- смена схемы после продаж → 409 `SESSION_SCHEMA_HAS_SALES`, инвентарь не
  изменён;
- чужой арендатор/покупатель → 404 на заказ, возврат, изменение мероприятия;
  покупатель без роли admin → 403 на админские ручки;
- финансовая сверка: `totalSales` отчёта = сумма оплаченных заказов =
  поступления − возвраты; выручка по мероприятиям и по дням сходится.

## Наблюдения (не дефекты этого прогона)

- В `RefundService` после полного возврата строка `payments.status` остаётся
  `succeeded`, а `refunds.status` в тесте с `Queue::fake()` — `processing`;
  сумма возврата хранится в `refunds` и учитывается отчётностью. Финальный
  переход статуса возврата фоновым job'ом в этом прогоне не проверялся
  (очереди замокированы) — требуется отдельная проверка с реальным воркером.
- `EventSalesService::readiness()` уже возвращает `checks`, `labels`, `steps`,
  `messages` и используется в UI; замечания к UX — в `UX_RECOMMENDATIONS.md`.
