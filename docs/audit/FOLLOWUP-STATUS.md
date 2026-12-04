# Статус работ после стабилизации (4 декабря 2026)

Все ветки ниже отправлены в `origin`. **PR не создавались, слияние в `main` не выполнялось**: `main` остаётся на `3ff01444` (1.17.4). Это сделано специально — каждая ветка планируется к отдельному ревью.

| Ветка | Коммит | Суть | Проверки |
|---|---|---|---|
| `fix/dependency-hardening` | `35fdce98` | `npm audit fix` без breaking-обновлений; high 4 → 0, moderate 10 → 7 | Vitest 603, typecheck, build — зелёные |
| `fix/media-signed-url` | `cd5da7cc` → `c1713909` | HMAC/TTL capability-URL для байтов медиа, защита от traversal, MIME и лимита 20 МБ; `signed_url` в ресурсе; OpenAPI в обеих копиях; постер в письме переведён с `/storage/` на абсолютную подписанную ссылку с длинным TTL; заявлена зависимость Tickets→Media | PHPUnit ветки **1585 тестов / 7114 утверждений**, 1 skip (PDF-QR без Chrome), `tests/run.php` 1094, PHPStan, email-шаблон 21/21, tickets+media 84/84, modules graph, config, lint |
| `fix/performance-benchmark` | `56df52f6` | `npm run bench`, замеры модели/сериализации на 500–20 000 мест; отчёт с реальными числами | Vitest 603, typecheck |
| `fix/backup-preflight` | `0c667fbd` | единый `BackupVerifier` (ZIP, непустой SQL-дамп, нет `.env`/ZIP Slip, ключ+HMAC для `.enc`), подключён к `UpdatePreflight`, CLI и учение по восстановлению | PHPUnit `tests/Feature/Backups` + `tests/Feature/Updater`: 43 теста / 367 утверждений, PHPStan, lint |
| `chore/repo-hygiene` | `e86cfa86` | локальная презентация добавлена в `.gitignore` (файл с диска не удалён) | — |
| `fix/e2e-ci-guard` | `8cb841ac` | CI проверяет, что smoke-grep выбирает тест; исправлены селекторы/ожидание инсталлятора, полный цикл покупки вынесен под `E2E_FULL_FLOW=1` | Playwright `--list` выбирает 1 smoke-тест, Vitest 603, typecheck; API-части прогонялись на отдельной БД, браузер локально заблокирован (`ERR_NETWORK_ACCESS_DENIED`) |

## Замеры редактора (базовая линия)

`npm run bench`, Vitest bench, 20 итераций на размер, Node 24: 500 мест — 0,099 мс mean; 2 000 — 0,344; 5 000 — 0,805; 10 000 — 1,656; 20 000 — 4,204. p99 на 20 000 — 10,096 мс. Это чистая модель, **не** Konva: отрисовка, выделение, перемещение, масштабирование и память не измерены.

## Учение по восстановлению

Проведено на синтетической БД локального MariaDB 11.4.5: дамп → ZIP → `verify-backup.php` → импорт в **отдельную** базу → сверка строк. Первый пробный прогон выявил пробел: верификатор принимал архив с пустым `.sql`; исправлено регрессионным тестом. Подробности — `docs/audit/RECOVERY-DRILL.md`.

## Осталось

- Playwright: `browser-e2e` в `release-hosting.yml` прогоняет smoke-сценарий на свежей установке с отдельной MySQL и публикует trace/скриншоты. Полный цикл покупки и сценарий обновления остаются ручными: требуют подготовленного стенда и/или предыдущего релиза. См. `docs/PLAYWRIGHT-E2E-PLAN.md`.
- AUD-023: письмо переведено на подписанную ссылку; витрина и `MediaAssetResource` всё ещё отдают `/storage/...` (ресурс дополнительно несёт `signed_url`). Оставшийся шаг — перевести витрину на `signed_url` с подходящим TTL.
- AUD-024/025: браузерные замеры Konva до рефакторинга `HallEditorPage.vue`.
- Хостинг: подтвердить MySQL 8.0+ на целевом аккаунте TimeWeb и повторить учение на боевом бэкапе в отдельную БД; проверить мультизальные площадки (AUD-027).
- Локальные ветки `fix/stabilization` (ahead 6), `main-before-carryover`, `remote-main-backup`, `sync-ticket-fixes` расходятся с `origin/main`; они не трогались — перед удалением или push нужно решение владельца.
