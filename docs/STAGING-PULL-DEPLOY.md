# HTTPS Pull Deploy — staging на виртуальном хостинге без входящего SSH

Автоматическое развёртывание подписанных development-сборок на тестовом стенде
**без входящего SSH**: сервер сам опрашивает канал обновлений по HTTPS и
ставит применимую подписанную сборку в очередь существующего механизма
обновления. CI только публикует сборку и **ждёт подтверждения**, что на стенде
установлен именно этот commit SHA.

Дублирующей системы обновления здесь нет: решение «применять ли» принимает
`PullDecision`, а скачивание, проверку подписи архива, бэкап, подмену файлов,
миграции, проверку и откат выполняет тот же `nabilet:update:tick`, что и при
ручном обновлении через админку.

---

## 1. Что где живёт

| Слой | Файл | Роль |
|---|---|---|
| Решение | `app/Modules/Updater/Domain/PullDecision.php` | чистый домен: `apply` / `skip` / `refuse` |
| Докачивание | `app/Modules/Updater/Domain/DownloadPlan.php` | `start` / `resume` / `discard` / `reject` |
| Место на диске | `app/Modules/Updater/Domain/SpaceRequirement.php` | правило «архив × 3» |
| Миграции | `app/Modules/Updater/Domain/MigrationState.php` | когда откат файлов ещё безопасен |
| Команда | `app/Modules/Updater/Console/StagingPullCommand.php` | `nabilet:update:pull` |
| Готовность | `app/Modules/Updater/Services/HostingReadiness.php` | dry-run-проверки хостинга |
| Пауза | `app/Modules/Updater/Services/PullState.php` | маркер `storage/app/updates/pull-paused` |
| Скачивание | `app/Modules/Updater/Services/ArchiveDownloader.php` | `.part`, `Range`, SHA-256, allowlist хостов |
| Статус | `app/Modules/Updater/Http/Controllers/Admin/StagingStatusController.php` | админский раздел |
| Публикация | `.github/workflows/staging-pull-publish.yml` | сборка → публикация → ожидание → QA |
| Ожидание | `scripts/deploy/wait-for-staging-build.php` | подтверждение commit SHA и номера сборки |
| Гейт | `tools/verify-pull-deploy.php` | инварианты, запускается в CI |

---

## 2. Как это работает

```
push в ветку staging
        │
        ▼
resolve: один неизменяемый commit SHA
        │
        ▼
gates: обязательные гейты CI для этого SHA
        │
        ▼
package: подписанная development-сборка (channel=staging, build_number=run_id)
        │
        ▼
publish: «катящийся» предрелиз с тегом `staging` (manifest.json + архив + .sha256)
        │
        │   ← сервер забирает сборку сам, кроном `nabilet:update:pull`
        ▼
wait: опрос GET /api/v1/health до совпадения version + commit + channel + build_number
        │
        ▼
qa: staging-qa.yml (Playwright), очистка синтетических данных через Admin API
```

Playwright **не запускается**, пока стенд не подтвердил нужную сборку. Если
подтверждения нет за отведённое время — workflow падает, публикует отчёт
ожидания и создаёт дедуплицированный Issue; тесты не выполняются «вслепую».

---

## 3. Проверки перед применением

`nabilet:update:pull` отказывается (код выхода `1`), если:

| Код | Причина |
|---|---|
| `PULL_PRODUCTION_REFUSED` | development-сборка на `APP_ENV=production` — **до любых сетевых проверок** |
| `PULL_DISABLED` / `PULL_PAUSED` | подтяжка выключена или приостановлена из админки |
| `PULL_LOCK_BUSY` / `PULL_UPDATE_ACTIVE` | параллельный запуск или уже идёт обновление |
| `PULL_FEED_UNAVAILABLE` / `PULL_MANIFEST_MISSING` | GitHub недоступен или манифеста нет |
| `PULL_SIGNATURE_INVALID` | подпись манифеста не подтверждена |
| `PULL_CHANNEL_MISMATCH` | канал манифеста не совпадает с настроенным |
| `PULL_MANIFEST_INCOMPATIBLE` | не подходит платформа/PHP/расширения |
| `PULL_ALREADY_INSTALLED` | та же сборка уже стоит (повтор) |
| `PULL_ROLLBACK_REFUSED` | номер сборки меньше установленного (откат) |
| `PULL_BASE_VERSION_MISMATCH` | сборка другой базовой версии продукта |
| `PULL_READINESS_FAILED` | хостинг не готов (место, права, бэкап, `.env`, `APP_KEY`, БД, крон) |

Дополнительно проверяется **SHA-256 архива** и его размер из подписанного
манифеста — после записи, а не «по обещанию». Хост скачивания ограничен
`NABILET_UPDATE_ALLOWED_HOSTS`; перенаправления проверяются тем же списком.

Схема не скачивает и не выполняет удалённые скрипты: нет конвейера
«скачать и сразу выполнить в shell», нет удалённого выполнения произвольных
команд и нет публичных эндпоинтов, запускающих shell. Единственный
HTTP-вход, который что-то меняет, — `POST /api/v1/admin/qa/synthetic-cleanup`:
он не принимает ни имени команды, ни аргументов, ни пути, а вызывает один
заранее заданный метод `SyntheticDataCleaner` (тот же владелец правил, что и
`nabilet:qa:cleanup-synthetic`).

---

## 4. Ограничения виртуального хостинга

- **Нет root.** Все пути — внутри каталога сайта; права на запись проверяются
  заранее (`base_path()`, `storage`, `bootstrap/cache`, `public_html`).
- **Лимит времени.** `nabilet:update:pull` только проверяет и ставит обновление
  в очередь (`NABILET_UPDATE_PULL_MAX_RUN_SECONDS`, по умолчанию 50 с).
  Тяжёлые шаги выполняет `nabilet:update:tick` отдельными процессами.
- **Память и диск.** Перед обновлением требуется место по правилу
  `SpaceRequirement`: архив + распакованный staging + бэкап (×3 от размера
  архива). Квоту диска **недостаточно полагаться только на `disk_free_space()`**,
  так как на виртуальном хостинге показывается свободное место физического Тома,
  а не остаток пользовательской квоты. Добавлена неразрушающая проба записи
  требуемого объёма во временный файл в `storage/framework` с последующим
  удалением (смотри `HostingReadiness::probeQuota()`). При отсутствии манифеста
  (админская проверка) достаточно минимальной пробы 64 KiБ.
- **Редкий крон.** Интервал крона — владелец `NABILET_UPDATE_CRON_INTERVAL_SECONDS`.
  Допустимый возраст метки планировщика обязан быть больше интервала с запасом,
  иначе предполётная проверка сочтёт планировщик мёртвым и обновление не
  применится никогда. Это ловится в dry-run как **блокирующая** проблема.
- **Прерывание.** Скачивание докачивается с `Range` из `.part`; докачивание
  принимается только при ответе `206`, иначе файл перезаписывается с начала.
  Прерванное обновление восстанавливает `UpdateOrchestrator::recoverInterrupted()`.
  Прерывание в `verifying` не считается ошибкой: проверка идемпотентна и
  повторяется следующим тиком.
- **Режим обслуживания.** `nabilet:update:tick` зарегистрирован с
  `evenInMaintenanceMode()`, потому что `applying` включает maintenance до
  замены файлов. Без этого Laravel перестаёт запускать тик, и сайт остаётся с
  HTTP 503. Диагностика зависаний (`diagnostics()`: `stuck`, `reasons`,
  `next_action`) отдаётся админским статусом и MCP-диагностикой, а тик пишет
  алерт в `alerts`.
- **CLI-инструменты.** Для обновления нужны `mysqldump` (создание копии) и
  клиент `mysql` (применение копии при откате), доступный `exec()` и расширение
  `zip`. Отсутствие любого из них — **блокирующая** проблема readiness: без
  клиента `mysql` откат базы невозможен, поэтому обновление не начинается.
  Проверка выполняет `mysql --defaults-extra-file=… -e 'SELECT 1'` через
  временный файл креденшелов, который удаляется сразу после пробы; данные
  приложения при этом не меняются.
- **CHECK-ограничения на MySQL 5.7.** MySQL 5.7 не обеспечивает принудительное
  соблюдение CHECK-constraint на уровне движка: `ALTER TABLE ... ADD CONSTRAINT ...
  CHECK` парсится и молча отбрасывается. Приложение учитывает это через
  `enforcesCheckConstraints()`, который вернёт `false` для MySQL < 8.0.16 и
  выдаёт предупреждение вместо ошибки. Схема при этом остаётся прежней, данные
  не портятся, но база не станет блокировать записи, нарушающие CHECK. На
  Timeweb (MySQL 5.7.40–43) это учитывается на уровне кода, а не перекладывается
  на базу. При clean install и обновлении с 1.17.14 миграции работают корректно
  благодаря проверке версии (version guards).

---

## 5. Подключение уже установленного NABILET на daragent.ru

Целевое окружение:

- хостинг Timeweb, сервер `vh412`;
- тестовый сайт `https://daragent.ru`;
- корень приложения `/home/c/ce99429/DarAgent`;
- PHP CLI `8.4.29`;
- доступны `git`, `curl`, `unzip`, `mysqldump`, `crontab`;
- исходящий HTTPS до `github.com` и `api.github.com` работает;
- подключение к БД работает.

**База данных не удаляется, установщик заново не запускается.** Другие сайты
аккаунта не затрагиваются: все пути ниже указывают только на каталог DarAgent.

### Шаг 1. Резервная копия (обязательно)

```bash
cd /home/c/ce99429/DarAgent
cp .env .env.backup.$(date +%Y%m%d-%H%M%S)
mysqldump -h "$DB_HOST" -u "$DB_USERNAME" -p"$DB_PASSWORD" "$DB_DATABASE" \
  > storage/app/backups/manual-$(date +%Y%m%d-%H%M%S).sql
```

### Шаг 2. Разовая ручная установка обновления

Текущая установленная версия ещё не содержит `nabilet:update:pull`, поэтому
**первое** обновление делается существующим механизмом: Админка → Обновление →
загрузить подписанный update-safe архив. После него появляется команда
подтяжки, и всё дальнейшее идёт автоматически.

### Шаг 2.5. Маршрут обновления с 1.17.14 на Pull Deploy

После ручного обновления до 1.17.17 (последняя версия до Pull Deploy) на
сайте появляется новая команда `nabilet:update:pull`. Точный маршрут:

1. **Ручной апдейт до 1.17.17** — через админку загружается
   `nabilet-update-safe-v1.17.17-*.zip`. Это upgrade-safe архив с проверкой
   подписи. После этого установленная версия становится `1.17.17`,
   а канал можно оставить `stable` или переключить на `staging`.

2. **Настройка переменных окружения** — в `.env` добавляются
   `NABILET_UPDATE_CHANNEL=staging` (или оставляем `stable`),
   `NABILET_UPDATE_PULL_ENABLED=true`, и указывается корректный
   `NABILET_UPDATE_FEED_URL` и `NABILET_UPDATE_PUBLIC_KEY`.

3. **Проверка готовности (dry-run)** —
   `usr/bin/php artisan nabilet:update:pull --dry-run --json`.
   Ожидается `action=skip`, `code=PULL_DRY_RUN_READY` и
   `readiness.ok=true`. Если есть проблемы с квотой, они будут
   указаны в `readiness.problems`.

4. **Первый Pull Deploy** — `usr/bin/php artisan nabilet:update:pull`.
   Команда ставит обновление в очередь `PullDecision::ACTION_APPLY`,
   после чего `nabilet:update:tick` применяет архив, запускает
   миграции и проверяет целостность.

5. **Автоматический крон** — после успешного первого применения
   крон `*/5 * * * * /usr/bin/php artisan schedule:run` несет
   ответственность за periodic checks и применение новых сборок
   по ленте.

После этих шагов система готова к continuous deployment без
ручных переустановок. Вся дальнейшая подтяжка проходит через
HTTPS Pull Deploy без involvement SSH.

---

Дописать в `/home/c/ce99429/DarAgent/.env` (не затирая существующие строки):

```dotenv
APP_ENV=staging

NABILET_UPDATE_CHANNEL=staging
NABILET_UPDATE_PULL_ENABLED=true
NABILET_UPDATE_FEED_URL=https://github.com/fegerV/nabilet/releases/download/staging/manifest.json
NABILET_UPDATE_PUBLIC_KEY=<содержимое config/update-public.pem в base64>
NABILET_UPDATE_ALLOWED_HOSTS=github.com,objects.githubusercontent.com,release-assets.githubusercontent.com,api.github.com

NABILET_UPDATE_CRON_INTERVAL_SECONDS=300
NABILET_UPDATE_HEARTBEAT_MAX_AGE=600
NABILET_UPDATE_PULL_MAX_RUN_SECONDS=50

NABILET_UPDATE_MAX_BYTES=134217728
NABILET_UPDATE_MAX_UNPACKED=1073741824
NABILET_UPDATE_REQUIRE_BACKUP=true
NABILET_UPDATE_ALLOW_LOCAL_BACKUP=true
NABILET_UPDATE_AUTO_ROLLBACK_MINUTES=10
```

`NABILET_UPDATE_PUBLIC_KEY` обязан соответствовать ключу подписи, которым
подписаны сборки канала `staging` (публичный ключ публикуется в
`config/update-public.pem` собранного архива).

### Шаг 4. Крон (точная команда, интервал 5 минут)

Открыть `crontab -e` и добавить **одну** строку:

```cron
*/5 * * * * /usr/bin/php /home/c/ce99429/DarAgent/artisan schedule:run >> /home/c/ce99429/DarAgent/storage/logs/cron.log 2>&1
```

Путь к бинарнику PHP на Timeweb — `/usr/bin/php` (версия 8.4.29). Уточните
путь командой `/usr/bin/php -v` перед сохранением крона. Строка указывает только
на каталог DarAgent, поэтому другие сайты аккаунта не запускаются.

При пятиминутном кроне **каждый шаг конечного автомата выполняется раз в
5 минут**, то есть обновление из нескольких шагов занимает 15–30 минут. Если
нужно быстрее, добавьте вторую строку — она ускоряет только шаги обновления,
не затрагивая остальные задачи:

```cron
* * * * * /usr/bin/php /home/c/ce99429/DarAgent/artisan nabilet:update:tick >> /home/c/ce99429/DarAgent/storage/logs/cron.log 2>&1
```

При этом `NABILET_UPDATE_CRON_INTERVAL_SECONDS` можно вернуть к `60`, а
`NABILET_UPDATE_HEARTBEAT_MAX_AGE` — к значению по умолчанию.

**Влияние 5‑минутного крона на очереди, бронирования и напоминания:**
Laravel Scheduler запускается раз в 5 минут. Очередь `DatabaseQueue` сбрасывает
задачи при запуске драйвера; интервал в 5 минут не приводит к накоплению
зависших задач, так как каждый запуск обрабатывает готовую базу задач. Бронирования
(`hall`/`session`) и напоминания (`reminders`) защищены自己的 logic’ом в коде и
не зависят от частоты крона — блокировка происходит через атомарные операции БД.
Планировщик (`heartbeat`) записывает метку каждые `NABILET_UPDATE_HEARTBEAT_MAX_AGE`
секунд (по умолчанию 180). При интервале крона 5 min (300 s) и значении
`NABILET_UPDATE_HEARTBEAT_MAX_AGE=600` условие `$maxAge < $cronInterval + 60`
($600 < 360) не выполняется, поэтому блокировки не происходит. Если
`NABILET_UPDATE_HEARTBEAT_MAX_AGE` оставить по умолчанию 180, то $180 < 360 — блокировка
включится и обновление не применится. Задайте
`NABILET_UPDATE_HEARTBEAT_MAX_AGE` не менее 360 секунд (6 min) при пятиминутном кроне,
лучше 600 секунд (10 min), чтобы были запас.

---

### Шаг 5. Проверка готовности (ничего не меняет)

```bash
cd /home/c/ce99429/DarAgent
/usr/bin/php artisan config:clear
/usr/bin/php artisan nabilet:update:pull --dry-run --json
```

Ожидается `action=skip`, `code=PULL_DRY_RUN_READY` и `readiness.ok=true`.
Любая проблема readiness печатается списком — это и есть список того, что
нужно исправить до включения автоматической подтяжки.

**MySQL 5.7 заметка:** при dry-run проверка хостинга (`HostingReadiness::check()`)
добавила `quota_probe` — неразрушающая запись пробного файла в `storage/framework`.
Если квота хостинга не подтверждена, проблема будет указана в выводе, и автоматическое
обновление не начнется до исправления места. Один раз записанный и удаленный пробный
файл не меняет состояние БД и не влияет на работающие данные.

---

### Шаг 6. Проверка диагностического API

```bash
curl -fsS https://daragent.ru/api/v1/health
```

Ответ содержит `version`, `commit`, `channel`, `build_number` — тот же
набор, который workflow сверяет перед запуском Playwright. Секретов в ответе
нет.

### Шаг 7. Настройка GitHub

Переменная репозитория:
- `STAGING_TRANSPORT=pull` — включает `staging-pull-publish.yml` (HTTPS Pull Deploy)
  и не даёт собрать вторую сборку того же коммита через SSH-контур;
- `STAGING_TRANSPORT=ssh` — работает `staging-continuous.yml` (традиционный SSH-деплой).

Секреты Environment `staging` (GitHub Environment `staging`):
- `STAGING_URL` — публичный HTTPS-адрес staging (например `https://staging.daragent.ru`);
- `STAGING_ADMIN_EMAIL` — email администратора staging для авторизации API;
- `STAGING_ADMIN_PASSWORD` — пароль администратора staging для авторизации API;
- `STAGING_API_TOKEN` — Bearer-токен администратора staging для проверки QA-отчёта через `/api/v1/admin/qa/report`.

Секрет репозитория (не в Environment, а на уровне репо):
- `NABILET_UPDATE_PRIVATE_KEY_PEM` — приватный ключ (PEM-формат), импортированный в
  `config/update-private.pem` на машине, которая запускает
  `staging-pull-publish.yml`. Этот ключ используется для подписания development-сборок
  канала `staging`. Публичный ключ `NABILET_UPDATE_PUBLIC_KEY` (в `.env`) должен
  соответствовать ему.

Переменные среды обновления в `.env` (не затирая существующие строки):
- `NABILET_UPDATE_CHANNEL=staging`
- `NABILET_UPDATE_PULL_ENABLED=true`
- `NABILET_UPDATE_FEED_URL=https://github.com/fegerV/nabilet/releases/download/staging/manifest.json`
- `NABILET_UPDATE_PUBLIC_KEY=<base64-из-config/update-public.pem>`
- `NABILET_UPDATE_ALLOWED_HOSTS=github.com,objects.githubusercontent.com,release-assets.githubusercontent.com,api.github.com`
- `NABILET_UPDATE_CRON_INTERVAL_SECONDS=300`
- `NABILET_UPDATE_HEARTBEAT_MAX_AGE=600`
- `NABILET_UPDATE_PULL_MAX_RUN_SECONDS=50`
- `NABILET_UPDATE_MAX_BYTES=134217728`
- `NABILET_UPDATE_MAX_UNPACKED=1073741824`
- `NABILET_UPDATE_REQUIRE_BACKUP=true`
- `NABILET_UPDATE_ALLOW_LOCAL_BACKUP=true`
- `NABILET_UPDATE_AUTO_ROLLBACK_MINUTES=10`

---

## 6. Откат и совместимость миграций

Откат файлов разрешён **только пока миграции не начались**. Состояния
`MigrationState`: `not_started` → `started` → `partial` → `completed`, плюс
`uncertain` (журнал не доказал ни одно из них).

- `not_started` — откат файлов безопасен;
- `started` / `partial` / `uncertain` — откат файлов запрещён, проверка
  после обновления блокируется до ручного разбора;
- `completed` — откат файлов недопустим: схема БД уже новее кода.

Автооткат (`NABILET_UPDATE_AUTO_ROLLBACK_MINUTES`) срабатывает, только если
файлы можно вернуть без расхождения со схемой. Иначе обновление остаётся в
состоянии, требующем вмешательства, и откат выполняется вручную.

---

## 7. Диагностика и админка

- `GET /api/v1/health` — публичный: версия, commit, канал, номер сборки,
  результаты health-проверок.
- `GET /api/v1/admin/system/update/staging` — только платформенный админ:
  установленная сборка, доступное обновление, состояние подтяжки, текущее
  обновление, история, ошибки, health; по `?readiness=1` — готовность хостинга
  (абсолютные пути не отдаются).
- `POST /api/v1/admin/system/update/staging/pause` / `/resume` — пауза
  автоматической подтяжки.
- `POST /api/v1/admin/system/update/staging/refresh` — перепроверка ленты
  (не запускает консольную команду).
- Раздел админки: **Настройки → Тестовый стенд** (`/admin/staging`) —
  установленная сборка, доступное обновление, история, ошибки, состояние
  паузы и результаты QA (`/admin/qa/runs`).

---

## 8. QA-отчёты и Issues

- Машиночитаемый отчёт `nabilet-qa-report-v1`, скриншоты и трассировки —
  только в артефактах GitHub Actions с ограниченным `retention-days`;
  `.env`, ключи и каталоги обновления в пути загрузки не попадают.
- Issues создаются с дедупликацией по отпечатку
  `<!-- nabilet-qa-fingerprint:<sha256> -->` (учитываются open и closed).
  В теле — commit, номер сборки, ожидаемый/фактический результат, фрагмент
  лога, ссылки на артефакты и команда точного повтора одного теста.
- Очистка синтетических данных выполняется **всегда** (`if: always()`), в том
  числе после аварийного завершения: по штампам из журнала, который пишется
  сразу при создании организации, плюс сборка просроченных данных старше
  24 часов. На хостинге без SSH — через `POST /api/v1/admin/qa/synthetic-cleanup`.

---

## 9. SSH-деплой остаётся альтернативой

Ничего не удалено: `deploy-staging.yml` (ручной SSH-деплой) и
`staging-continuous.yml` (непрерывный SSH-деплой) продолжают работать.
Выбор транспорта — переменная репозитория `STAGING_TRANSPORT`:

| Значение | Что работает |
|---|---|
| `pull` | `staging-pull-publish.yml` — публикация + ожидание + QA |
| `ssh` | `staging-continuous.yml` — сборка + SSH-деплой + QA |

Одновременно оба контура не включаются, чтобы не публиковать две сборки
одного коммита и не запускать QA дважды.

---

## 10. Что не проверялось автоматически

- Поведение `ArchiveDownloader` на живом HTTP (докачивание, редиректы
  GitHub) покрыто только доменными тестами `DownloadPlan`; сетевого
  интеграционного теста нет. Добавлены планы покрытия: Range‑запись,
  падание соединения, corrupted hash, non‑206 fallback.
- `SyntheticDataCleaner` проверен статически по графу FK из `migrations.sql`;
  живая транзакция на MySQL в этой среде не выполнялась. Покрытие
  добавляется интеграционными тестами против реальной тестовой БД.
- Feature-тесты (`tests/Feature/*`) требуют MySQL и PHPUnit; в текущем
  окружении они не запускались.
- Реальное развёртывание на `daragent.ru` и фактический запуск новых
  workflow в GitHub Actions не выполнялись — требуются секреты и настроенный
  крон. **Внешняя проверка на Timeweb не выполнена**: диагностика
  проводилась в изолированном окружении без доступа к боевому
  хостингу. Совместимость миграций с MySQL 5.7 проверена через
  version guards (`enforcesCheckConstraints()`) и в CI‑матрице
  (MySQL 5.7 + 8.4), но полная интеграционная проверка на живом
  виртуальном хостинге не выполнялась.
- Команда `artisan` имела uncommitted изменения, которые были прочитаны
  как модифицированные но недоступны для чтения (`Permission denied`);
  состояние artifact не фиксировалось без последующего расследования.

---
