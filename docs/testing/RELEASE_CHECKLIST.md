# Чек-лист релиза NABILET

Дата: 2026-12-22. Чек-лист дополняет релизный workflow
`.github/workflows/release-hosting.yml` и `docs/PRODUCTION-READINESS.md`.

## 1. Автоматические гейты (обязательны перед релизом)

- [ ] `php tools/lint.php` — синтаксис PHP.
- [ ] `php tests/run.php` — dependency-free ядро; `NOT RUN` только у 4
      Framework-Unit файлов, их исполняет PHPUnit ниже.
- [ ] `php vendor/bin/phpunit --no-coverage` на **изолированной** MySQL 8.4
      (`nabilet_test_suite`, `phpunit.xml` с `force="true"`), 0 failures,
      0 errors; skipped только документированные (PDF-QR без Chromium;
      локально также `RestoreEndToEndTest` без CLI MySQL/на Windows — в CI
      клиенты есть и shell-ограничений нет).
- [ ] `php vendor/bin/phpunit --no-coverage --filter ComplexEventLifecycleTest`
      — критические сценарии трёх тестовых мероприятий (11 методов, 12 кейсов QA).
- [ ] `php vendor/bin/phpunit --no-coverage --testsuite "Unit (framework)"`
      — 4 Unit-файла на PHPUnit (статус/журнал восстановления, достижения, CIMD).
- [ ] `npm run typecheck`, `npx vitest run`, `npm run build` — фронтенд.
- [ ] CRM/CI `verify`: `verify-purity`, `verify-error-envelope`,
      `modules --validate`, `verify-migrations`, `verify-state-machines`,
      `verify-openapi` (обе копии), `verify-spec-parity`,
      `verify-contract-schema`, `verify-models-schema`, `verify-autoload`,
      `verify-module-structure`, `verify-route-ownership`, `verify-release-version`.
- [ ] `static`: PHPStan level 5 без новых findings.
- [ ] `schema`: spec bundle применяется на MySQL 8.4, consolidated == split,
      триггеры иммутабельности published-схемы срабатывают.
- [ ] `docker`: `docker compose config`, hadolint, `docker build`.
- [ ] `pdf-qr`: QR читается с распечатанного PDF (CI job).
- [ ] `browser-e2e` (hosting acceptance) и `smoke` чистой установки из точного
      релизного ZIP — зелёные в `release-hosting.yml`.
- [ ] Версия согласована: `config/nabilet.php`, `package.json`, `CHANGELOG.md`
      с датированной секцией; `verify-release-version.php --version=X`.

## 2. Безопасность тестов и данных

- [ ] Тесты не обращаются к рабочей БД: `phpunit.xml` принудительно задаёт
      `DB_HOST=127.0.0.1`, `DB_PORT=3307`, `DB_DATABASE=nabilet_test_suite`.
- [ ] В тестах нет реальных платёжных ключей: demo-режим +
      `ScriptedPaymentProvider`, `Queue::fake()`, вебхук-секрет `null`,
      allowlist `127.0.0.1`.
- [ ] Локальный `.env` не влияет: `NABILET_PLATFORM_ADMINS=""` с
      `force="true"`, `NABILET_SINGLE_TENANT_ADMIN=true`.
- [ ] В фикстурах только синтетические e-mail (`@example.test`) и данные.

## 3. Критические бизнес-инварианты (ручная выборочная проверка на стенде)

- [ ] Одно место нельзя забронировать двумя корзинами одновременно (вторая —
      409), остаток не отрицательный.
- [ ] Standing-зона не продаётся сверх вместимости; заказ на N билетов
      выпускает N билетов с уникальными QR; сумма `order_items.total_amount`
      равна итогу заказа (по цене за один билет в каждой позиции).
- [ ] Два заказа, созданные подряд, получают разные номера билетов; вебхук
      оплаты не отвечает 500.
- [ ] Вебхук с неверной суммой не оплачивает заказ и уходит в автовозврат;
      повтор вебхука не создаёт второй платёж/билет.
- [ ] Оплата после истечения hold не выдаёт билет на чужое/просроченное место
      (см. `LateSucceededExpiredHoldsTest`).
- [ ] Повторный возврат отвергается; сумма возвратов ≤ суммы платежа.
- [ ] Повторное сканирование билета — 409 `already_used`, admitted-скан один.
- [ ] Смена схемы сеанса после продаж/активных броней — 409; инвентарь цел.
- [ ] Продажи двух сеансов одного мероприятия независимы (общая геометрия,
      разный инвентарь).
- [ ] Финансовый отчёт сходится: `totalSales` = оплаченные заказы =
      поступления − возвраты; `topEvents` и `salesByDay` не задваивают выручку.
- [ ] Чужой арендатор/покупатель получает 404 на заказ/возврат/мероприятие;
      покупатель без admin — 403 на админку.

## 4. Конфигурация продакшена (вне кода, до публикации)

- [ ] `APP_ENV=production`, `APP_DEBUG=false`, новый `APP_KEY`, HTTPS,
      `APP_URL`, доверенные прокси.
- [ ] SMTP-креды, `MAIL_FROM_ADDRESS`, тестовое письмо с билетом.
- [ ] Воркер `queue:work` под supervisor и cron `schedule:run`.
- [ ] `CACHE_STORE`/`SESSION_DRIVER` — redis/database; права на `storage/`,
      `bootstrap/cache`.
- [ ] Живой e2e YooKassa на тестовом магазине: платёж → вебхук → билет →
      возврат; проверка подписи и IP allowlist.
- [ ] Публичный ключ обновлений внесён на сайт; лента обновлений и подпись
      манифеста проверены.
- [ ] Бэкап БД (`backup:run`/`mysqldump`) выполнен и проверено восстановление
      на отдельную БД; настроены ротация и мониторинг `system:selfcheck`.
- [ ] `php artisan config:validate` — шаблон конфигурации production-safe.

## 5. После релиза

- [ ] `/api/v1/health` → 200, витрина и админка открываются, вход работает.
- [ ] `config:validate`, `migrate:status` без pending, очередь обрабатывает
      задания, письма уходят.
- [ ] Смоук-покупка на demo-режиме (или минимальный реальный платёж с
      возвратом) на боевом стенде; проверка билета и скана.
- [ ] Мониторинг: ошибки 5xx, вебхуки, `webhook_events` без зависших
      `processed_at = NULL`, алерты `system:selfcheck`.
- [ ] Тег и артефакты релиза (ZIP install/update-safe, SHA-256, manifest)
      совпадают с проверенным commit SHA.

## 6. Известные ограничения, не блокирующие веб-продажи, но требующие внимания

- Браузерный E2E и нагрузочный k6 в этом локальном прогоне не выполнялись
  (см. `TEST_RESULTS.md`); перед крупным релизом запустить на стенде/в CI.
- Тарифные шаблоны реализованы (`PriceTemplateService`,
  `/api/v1/price-templates`, блок в `AdminSessionPricesPage.vue`); перед релизом
  проверить ручной сценарий «сохранить тариф → применить к другому сеансу».
- Живые OAuth-провайдеры (Яндекс/VK/Telegram), Yandex Disk, Android Checker и
  печать на киоске требуют внешних кредов/оборудования.
- MySQL 5.7 не поддерживает CHECK/триггеры; требуется MySQL 8.0+.
