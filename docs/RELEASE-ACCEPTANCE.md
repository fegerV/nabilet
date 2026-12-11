# Приёмочные испытания релизных архивов

Дата: 2026-12-10 · Версия: 1.17.6 · Ветка: `fix/agent-integration-modes`

## 1. Что собирается и публикуется

`release-hosting.yml` (GitHub Actions):

1. `gates` — полный CI того же коммита (верификаторы, PHPStan, schema на
   MySQL 8.4, PHPUnit, frontend + vitest + build, pdf-qr).
2. `package` — сборка hosting ZIP + SHA-256 + манифест; подпись манифеста
   только при наличии секрета `NABILET_UPDATE_PRIVATE_KEY_PEM`; без ключа
   публикация запрещена (`publish` падает).
3. `smoke` — чистая установка из готового ZIP на MySQL 8.4, мастер, блокировка.
4. `browser-e2e` — Playwright против свежеустановленного стенда.
5. `publish` — повторная верификация и публикация GitHub Release.

Архивы: `nabilet-hosting-v1.17.6-*.zip` (установка), update-safe ZIP,
контрольные суммы, `manifest.json` (unsigned при отсутствии ключа).

## 2. Сценарии приёмки

| Сценарий | Статус |
|---|---|
| A. Чистая установка из hosting ZIP | ✅ в CI (`smoke` + `browser-e2e`, MySQL 8.4) |
| B. Обновление предыдущей версии с сохранением данных | ⛔ требует стенда с 1.17.5 и данных |
| C. Неудачное обновление + откат | ⛔ требует живого стенда |
| D. Полная копия → восстановление в отдельном окружении | ✅ тест `RestoreEndToEndTest` (при доступном MySQL); ⛔ на реальном Timeweb |
| E. Покупка билета, PDF, QR, проход, возврат в sandbox | ✅ сценарий `sandbox.ticket_purchase` (при настроенном sandbox); QR/PDF — CI (`TicketQrDecodeTest`, `pdf-qr`) |
| F. MCP initialize / tools/list / tools/call | ✅ тесты сервера; ⛔ реальный клиент |
| G. Полный OAuth-цикл (CIMD/DCR/PKCE) | ✅ юнит/фич-тесты OAuth; ⛔ реальный ChatGPT |
| H. Запуск тестового сценария через MCP + диагностика ошибки | ✅ тесты QA-модуля; ⛔ живой стенд |
| I. Отказ при недостаточных полномочиях | ✅ тесты 401/403 |
| J. Тесты не затрагивают production и реальные платежи | ✅ guard `SANDBOX_NOT_CONFIGURED`; реальные платежи не вызываются |

«⛔» — блокировано внешними ограничениями (нет Timeweb, нет доверенного ключа
подписи, нет реального ChatGPT). Ни один «⛔» не выдаётся за выполненный.

## 3. Честность отчёта

- Локальный OAuth-тест ≠ подключение реального ChatGPT.
- Сборка ZIP ≠ подтверждённая установка на Timeweb.
- Версия без commit SHA не считается доказательством сборки
  (`get_release_identity`, `identified=false`).

## 4. Финальные артефакты 1.17.6 (2026-12-10)

| Артефакт | Commit | SHA-256 | Проверка |
|---|---|---|---|
| `releases/nabilet-hosting-v1.17.6-20261210-172251.zip` | `6d1f48b1` | `fc3a7bee7d706da3d238eddd7afc9dfdd18c0e0e39298a5574785b33679a7b11` | `verify-release-artifact` ARTIFACT OK (8800 записей); release.json внутри = `1.17.6 / 6d1f48b1` |
| `releases/nabilet-update-safe-v1.17.6-20261210-172321.zip` | `6d1f48b1` | `560423918cca7fc0ee8f0ba0bc55225026313f984dfcc0cc64d88bc24ef15d57` | `verify-release-artifact` ARTIFACT OK (8798 записей); release.json внутри = `1.17.6 / 6d1f48b1` |

Проверено по содержимому архивов: `release.json` с фактическим commit, нет
`.env`, есть `vendor/autoload.php` и собранный `dist/assets/` (86 JS-чанков).
Манифесты `releases/manifest.json` и `releases/manifest-update-safe.json`
содержат тот же commit, SHA-256 и размер.
`signed:false` — приватного ключа подписи нет; автоматические обновления из
ленты без подписи остаются заблокированными (проверка подписи не отключалась).
