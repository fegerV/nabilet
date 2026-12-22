# План тестирования NABILET (QA-аудит)

Дата: 2026-12-22  
Версия продукта: 1.17.14 (`main`, commit `e27d010a`)  
Роль: Senior QA Automation Engineer / системный аналитик

## 1. Цель и границы

Цель — подтвердить исполнением, что система сохраняет целостность продаж,
денежных операций, билетов и прав доступа на полном жизненном цикле
мероприятия: площадка → зал → схема → мероприятие → сеанс → инвентарь →
корзина/бронь → заказ → платёж/вебхук → билет → вход → возврат → отчётность.

В границах аудита:

- серверная бизнес-логика, БД (MySQL 8.4), транзакции, конкурентный доступ,
  HTTP API, права и мультитенантность, финансовые отчёты;
- три тестовых мероприятия, тестовые аккаунты и изолированная БД;
- автоматические Feature-тесты, проверки критических сценариев, UX-аудит
  административной части, CI/CD.

Вне границ этого прогона (указано честно, см. §9):

- боевые платёжные ключи YooKassa, реальный SMTP, реальные OAuth-приложения;
- браузерный E2E на поднятом стенде (в среде нет стенда и разрешённого
  loopback-браузера; сценарии Playwright есть в репозитории и запускаются в
  релизном workflow);
- нагрузочный прогон k6 (бинарник k6 не установлен, HTTP-стенд не поднимался);
- эксплуатация резервного копирования на хостинге и живой импорт из Афиши.

## 2. Аудит проекта

Стек: Laravel 13, PHP 8.4, Vue 3 + TypeScript, MySQL 8.4 (минимум 8.0+ для
CHECK/триггеров), PHPUnit 11, Vitest, Playwright, dependency-free ядро
`tests/run.php`.

Архитектура: модульный монолит `app/Modules/*` (41 каталог), API `/api/v1/*`,
админка и витрина на Vue, очереди, вебхуки, OAuth/MCP, установщик и
обновлятор. Тенантность — `organization_id` и `OrganizationContext`; чтение
чужих сущностей обязано отвечать 404 (fail-closed).

### Карта зависимостей данных

```text
organizations
  ├─ venues (площадка)
  │    └─ halls (зал)
  │         └─ hall_schema_versions (версия схемы, published/draft/archived)
  │              ├─ sectors (seated/standing)
  │              │    ├─ hall_rows (ряд, price_amount)
  │              │    │    └─ seats (место, индивидуальная цена)
  │              │    └─ standing_zones (вместимость стоячей зоны)
  │              └─ schema_json (rows- или canvas-формат)
  ├─ ticket_templates (макет билета, активный по умолчанию)
  └─ events
       ├─ sessions (venue_id, hall_id, schema_version_id, окно продаж)
       │    └─ inventory_items (seat_id ИЛИ standing_zone_id, capacity,
       │                         available_quantity, price_amount, status)
       ├─ orders → order_items (VIEW tickets: ticket_number, qr_payload,
       │                       ticket_status, issued_at, used_at, refunded_at)
       ├─ payments → refunds → payment_transactions
       ├─ webhook_events
       └─ checkin_devices → ticket_scans / offline_bundles
```

Ключевые инварианты:

- геометрия (`sectors`/`hall_rows`/`seats`) принадлежит версии схемы и
  переиспользуется всеми её сеансами; инвентарь — отдельный на каждый сеанс;
- `inventory_items` имеет ровно один якорь (`seat_id` XOR `standing_zone_id`);
- билет — это строка `order_items` с непустым `ticket_number` (VIEW `tickets`);
- `orders.total_amount` CHECK-согласован с `subtotal - discount - bonus + fee`;
- `UNIQUE(order_items.ticket_number)`, `UNIQUE(order_items.qr_token_hash)`,
  `UNIQUE(ticket_scans.device_id, client_scan_id)`;
- схема с продажами/активными бронями не пересобирается
  (`SESSION_SCHEMA_HAS_SALES`, `SESSION_SCHEMA_HELD`, `SESSION_SCHEMA_ACTIVE_CARTS`);
- один опубликованный вариант схемы на зал (`uq_schema_one_published_per_hall`).

### Допустимые переходы состояний

Подробно — `docs/STATE-MACHINES.md`. Проверяемые машины:

- мероприятие: `draft → published → cancelled` (отмена запрещена при продажах);
- сеанс: `draft → on_sale ↔ paused/stopped → finished/cancelled`;
- заказ: `pending → awaiting_payment → paid → refunded`, а также
  `pending/awaiting_payment → cancelled/expired`;
- платёж: `pending → succeeded/failed/cancelled`, возврат учитывается
  `RefundLedger` (не больше оплаченного);
- билет: `issued → used | refunded | revoked | expired`;
- инвентарь: `available → held → sold | sold_out`, освобождение hold после
  истечения/отмены;
- версия схемы: `draft → published → archived` (published-геометрия
  иммутабельна триггером).

## 3. Тестовая инфраструктура

- Изолированная БД: MySQL 8.4.3 на `127.0.0.1:3307`, база
  `nabilet_test_suite`, `log_bin_trust_function_creators=1`.
  `phpunit.xml` принудительно (`force="true"`) задаёт `DB_HOST/PORT/DATABASE/
  USERNAME/PASSWORD`, `TICKET_QR_SECRET`, `NABILET_SINGLE_TENANT_ADMIN=true` и
  теперь `NABILET_PLATFORM_ADMINS=""` — локальный `.env` не влияет на тесты.
- Рабочая БД не используется: `RefreshDatabase` пересоздаёт схему в тестовой
  БД на каждый тест.
- Платежи: `nabilet.payment.demo_mode=true`, провайдер `yookassa` заменён
  `Tests\Support\ScriptedPaymentProvider`; `Queue::fake()` — письма и фоновые
  задания не выполняются, реальные списания и отправка писем исключены.
- Пользователи: `StaffAuth::actingAsStaff($orgId)` (администратор организации),
  `TestEventsFixtures::seedQaBuyer()` (покупатель), устройство входа
  выпускается через `POST /api/v1/admin/checkin/devices`.
- Фикстуры мероприятий: `tests/Support/TestEventsFixtures.php`.

### Три тестовых мероприятия

| Мероприятие | Зал | Вместимость | Ценовые зоны | Сеансы | Цены (минорные единицы, ₽) |
|---|---|---:|---|---:|---|
| Вавилон | Танцпол (standing) | 300 билетов | 1 | 1 | 30 000 |
| Театр СурГУ | 20 рядов × 20 мест | 400 мест | 3 (Партер 160, Балкон 120, Галёрка 120) | 1 | 15 000 / 10 000 / 6 000 |
| Филармония | 20 рядов × 30 мест | 600 мест | 5 (по 120 мест) | 2 | 25 000 / 20 000 / 15 000 / 10 000 / 5 000 |

Площадка, мероприятие, публикация и запуск продаж создаются реальными
HTTP-ручками; версия схемы сохраняется в rows-формате, геометрию и инвентарь
материализует `InventoryService::generateFromSchema()`. Для Филармонии второй
сеанс создаётся через `POST /api/v1/sessions` на той же версии схемы — так
проверяется переиспользование геометрии и независимость инвентаря.

## 4. Виды и инструменты тестирования

| Уровень | Инструмент | Команда |
|---|---|---|
| Ядро/домен (без фреймворка) | собственный раннер | `php tests/run.php` |
| Feature/API + БД | PHPUnit 11, Laravel Feature | `php vendor/bin/phpunit --no-coverage` |
| Критические сценарии QA | PHPUnit Feature | `php vendor/bin/phpunit --filter ComplexEventLifecycleTest` |
| Фронтенд-типы | `vue-tsc` | `npm run typecheck` |
| Фронтенд-юниты | Vitest | `npx vitest run` |
| Браузерный E2E | Playwright | `E2E_BASE_URL=... npm run e2e` (не запускался) |
| Нагрузка | k6 (`scripts/load/k6-booking-load.js`) | `k6 run ...` (не запускался) |
| Статические гейты | `tools/lint.php`, `tools/verify-*.php` | CI job `verify` |

## 5. Покрытие модулей (18 направлений ТЗ)

| № | Модуль | Основные наборы |
|---|---|---|
| 1 | Установка и обновление | `tests/Feature/Installer/*`, `tests/Feature/Updater/*`, smoke в `release-hosting.yml` |
| 2 | Авторизация и права | `tests/Feature/Auth/*`, `Security/*`, `Core/Users/*` |
| 3 | Площадки и залы | `tests/Feature/Venues/*`, `TenantIsolationHallSchemaTest` |
| 4 | Конструктор схемы зала | `tests/Feature/HallSchema*`, `Hall*`, unit `HallSchema*` |
| 5 | Импорт схем | `tests/Feature/Import/*`, `YandexHallplanConversionTest` |
| 6 | Мероприятия и сеансы | `tests/Feature/Events/*`, `Sessions/*`, `QA/ComplexEventLifecycleTest` |
| 7 | Ценовые зоны и тарифы | `tests/Feature/Pricing/*` (включая `PriceTemplateTest`), `Inventory/SessionRowPrices*`, `QA/ComplexEventLifecycleTest` |
| 8 | Конструктор билетов | `tests/Feature/Tickets/TicketTemplate*`, Vitest `TicketBuilder*` |
| 9 | Публикация и запуск продаж | `Events/EventPublication*`, `EventSalesServiceTest`, `QA/ComplexEventLifecycleTest` |
| 10 | Публичная витрина | `tests/Feature/Storefront/*`, `Seo/*` |
| 11 | Бронирование и корзина | `Cart/*`, `ConcurrentBookingTest`, `SessionInventoryAtomicityTest`, `QA/ComplexEventLifecycleTest` |
| 12 | Оплата и webhook | `Payments/*`, `Webhooks/*`, `QA/ComplexEventLifecycleTest` |
| 13 | Электронные билеты | `Tickets/*`, `Orders/OrderItemIsTicketTest`, `QA/ComplexEventLifecycleTest` |
| 14 | Возвраты | `Payments/PaymentWritePathTest`, `Refund*`, `QA/ComplexEventLifecycleTest` |
| 15 | QR и контроль входа | `Checkin/*`, `Tickets/TicketScan*`, `QrSigner*`, `QA/ComplexEventLifecycleTest` |
| 16 | Финансовая отчётность | `Analytics/AnalyticsReportTest`, `QA/ComplexEventLifecycleTest` |
| 17 | API, OAuth и MCP | `Agency/Agent*`, `OAuth/*`, `Api/*`, `Embed/*` |
| 18 | Резервное копирование и восстановление | `Backups/*`, `Updater/LocalBackupTest`, Unit `BackupRestoreGuardTest`/`BackupRestoreStatusTest` (testsuite `Unit (framework)`) |

## 6. Критические проверки (этап 4)

| Проверка | Где проверяется |
|---|---|
| Одновременное бронирование одного места | `ConcurrentBookingTest`, `SessionInventoryAtomicityTest`; переполнение стоячей зоны — `QA-002` (409 без списания) |
| Двойная продажа места | `InventorySoldOnPaymentTest`, `ConcurrentBookingTest`, `QA` независимость сеансов |
| Превышение вместимости standing | `QA::test_standing_capacity_is_enforced...` |
| Оплата после окончания брони | `LateSucceededExpiredHoldsTest`, `PaymentWritePathTest` |
| Повторные webhook | `PaymentIdempotencyTest`, `QA::test_replayed_webhook...` |
| Подмена стоимости на клиенте | `CartWritePathTest`, `QA::test_client_price_tampering...` + недоплата → автовозврат |
| Повторные возвраты | `PaymentWritePathTest` (`REFUND_EXCEEDS_BALANCE`), `QA::test_repeated_refund...` |
| Одновременное сканирование билета | `CheckerHttpLayerTest` (`client_scan_id`, 409 `already_used`), `QA::test_second_scan...` |
| Изменение схемы после продаж | `InventoryService::assertRegenerable`, `QA::test_schema_cannot_be_changed...` |
| Независимость остатков сеансов | `QA::test_two_sessions...`, `SessionInventoryAtomicityTest` |
| Согласованность финансовых отчётов | `AnalyticsReportTest`, `QA::test_financial_report...` |
| Доступ к чужим мероприятиям/заказам | tenant-тесты, `QA::test_foreign_tenant...` |

## 7. Управление дефектами

Приоритеты: **P0** — потеря денег/билетов, двойная продажа, обход прав,
невозможность получить оплаченное; **P1** — критичный сценарий ломается при
штатных условиях; **P2** — ошибка с обходным путём; **P3** — косметика/UX.

Процесс: воспроизвести на исходном коде → зафиксировать в `BUG_REPORT.md` →
минимальная независимая правка → регрессионный тест → повторный прогон.
Тесты не отключаются и не ослабляются.

## 8. Критерии входа и выхода

Вход: код 1.17.14, изолированная БД, фикстуры трёх мероприятий, запрет
реальных платежей/писем/рабочей БД.

Выход: полный Feature-набор и ядро зелёные; критические сценарии покрыты
исполняемыми тестами; все P0/P1 либо исправлены с регрессией, либо явно
перечислены; результаты и ограничения зафиксированы в `TEST_RESULTS.md`.

## 9. Ограничения прогона и необходимые условия

| Что не выполнено | Причина | Условия выполнения |
|---|---|---|
| Playwright E2E | нет поднятого HTTP-стенда с отдельной БД и разрешённого браузера; локально среда запрещает loopback-браузер (см. `docs/KNOWN-LIMITATIONS.md` п. 6) | собрать стенд (`scripts/e2e/stand.sh`/релизный архив), задать `E2E_BASE_URL=http://127.0.0.1:...`, выполнить `npm run e2e`; в CI — job `browser-e2e` |
| Нагрузка k6 | `k6` не установлен, нет HTTP-стенда | установить k6, поднять тестовый стенд с demo-платежами, задать `SESSION_ID`/`INVENTORY_ID`, запустить `scripts/load/k6-booking-load.js` |
| Живой YooKassa | нужны боевые/тестовые ключи магазина и публичный HTTPS для вебхука | тестовый магазин YooKassa + ключи в изолированном `.env`, прогон платёж → вебхук → возврат |
| SMTP, Yandex Disk, соц-вход | нужны внешние аккаунты/креды | настроить креды на тестовом стенде, проверить письмо/выгрузку/вход |
| PDF-QR (печать) | локально нет Chromium/OpenCV/PDF-растеризатора; тест пропускается без `TICKET_PDF_CHROME_BIN` | CI job `pdf-qr` или установка зависимостей локально |
| Чистая установка/обновление на хостинге | нет доступа к Timeweb | релизный workflow `smoke`/`browser-e2e` и ручная приёмка |

## 10. CI/CD

Существующие workflow:

- `.github/workflows/ci.yml` (push в `main`, PR, `workflow_dispatch`,
  вызывается релизом): `verify` (lint, `tests/run.php`, 15+ верификаторов),
  `static` (PHPStan), `docker`, `schema` (MySQL 8.4: spec bundle + триггеры),
  `phpunit` (MySQL 8.4, `RefreshDatabase`, JUnit-артефакт),
  `frontend` (typecheck, Vitest, build), `pdf-qr`, `e2e` (hosting acceptance).
- `.github/workflows/release-hosting.yml` (теги `v*`): `gates` ← `ci.yml` →
  `package` → `smoke` (чистая установка из ZIP) → `browser-e2e` → `publish`.

Новые QA-тесты входят в job `phpunit` автоматически (каталог `tests/Feature`).
В testsuite `Unit (framework)` явно перечислены 4 Unit-файла на PHPUnit, которые
не исполняет `tests/run.php` (статус, журнал восстановления, достижения, CIMD).
Тарифные шаблоны живут в `Pricing/routes/api.php` (`/api/v1/price-templates`) и
проверяются `PriceTemplateTest` в том же job `phpunit`.
Изоляция от рабочей БД/реальных платежей в CI обеспечена: MySQL — сервис-контейнер
`nabilet_test_suite`, `phpunit.xml` с `force="true"`, `.env.example` с пустым
`NABILET_PLATFORM_ADMINS`, demo-режим и скриптовый платёжный провайдер в тестах.
