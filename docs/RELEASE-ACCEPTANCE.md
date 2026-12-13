# Приёмочные испытания релизных архивов

Дата: 2026-12-11 · Версия: 1.17.8 · Ветка: `fix/manual-update-reliability`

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

## 4. Финальные артефакты 1.17.8 (2026-12-11)

| Артефакт | Commit | SHA-256 | Проверка |
|---|---|---|---|
> Артефакты 1.17.8 удалены из рабочего набора 2026-12-13: они не подписаны и
> заменяются сборкой 1.17.9 в CI. Строки ниже оставлены как запись проверки.

| `releases/nabilet-hosting-v1.17.8-20261211-134655.zip` | `ad54ccb3` | `565c3d724d20e429f67717a3a37ca2ad3f1fd7a1fe38e956e02a8fc54e8c2b82` | `verify-release-artifact` ARTIFACT OK (8803 записи); release.json внутри = `1.17.8 / ad54ccb3` |
| `releases/nabilet-update-1.17.8.zip` | `ad54ccb3` | `d70bcf40bf02deae76c256c73fcd45ba07b7abc1cb6b10e00f4d912febb54aee` | `verify-update-package` OK (8776 записей, 8775 файлов в карте, 76 миграций); внутри `manifest.json` schema 2 |

Проверено по содержимому архивов: `release.json` с фактическим commit, нет
`.env`, есть `vendor/autoload.php` и собранный `dist/assets/`. В архиве
обновления дополнительно нет `storage/`, `bootstrap/cache/`, `public_html/.htaccess`
и файлов вне подписанной карты.
Отдельно сверено, что исправление 1.17.8 реально лежит ВНУТРИ обоих архивов:
`2026_10_13_000100_create_loyalty_foundation.php` содержит `enforcesCheckConstraints`,
`2026_09_20_001000_add_check_constraints.php` — порог `8.0.16`,
`2026_11_03_000100_privacy_guards.php` — `serverVersion`, `config/nabilet.php` — `1.17.8`.
Манифесты `releases/manifest.json` и `releases/manifest-update.json`
содержат тот же commit, SHA-256 и размер.
`signed:false` — приватного ключа подписи нет; пакет принимается только при
`NABILET_UPDATE_ALLOW_UNSIGNED=true`. Штатный путь — пересобрать с
`NABILET_UPDATE_PRIVATE_KEY` и доставить `config/update-public.pem`.
