# Подключение обычного виртуального хостинга (TimeWeb) к staging по SSH

Документ описывает подготовку **отдельного ключа**, проверку `known_hosts`,
определение `SITE_ROOT`, настройку GitHub Environment `staging`, первое
развёртывание и тестирование домена **daragent.ru**.

> Production не затрагивается: оба workflow (`deploy-staging.yml`,
> `staging-qa.yml`) запускаются только вручную (`workflow_dispatch`), берут
> доступы исключительно из секретов `STAGING_*` и не обращаются к секретам
> production. Существующая БД staging **никогда** не удаляется: обновление идёт
> через конечный автомат `UpdateOrchestrator` с предварительным бэкапом.

## 1. Что должно быть на хостинге

- Tariff с SSH/SFTP-доступом и PHP 8.3+ CLI (рекомендуется 8.4), расширения
  `json, mbstring, openssl, pdo, pdo_mysql, curl, zip, gd`.
- MySQL 8.0+ (CHECK/триггеры; 5.7 работает в degraded-режиме).
- DocumentRoot зафиксирован как `public_html/`; приложение лежит **на уровень
  выше** (`artisan`, `app/`, `vendor/`, `.env`, `storage/` рядом с
  `public_html/`). На TimeWeb это каталог вида `/home/c/<id>/<domain>/`.
- Установленный NABILET (`storage/install.lock`, `.env` с `APP_URL`), cron
  `* * * * * cd <SITE_ROOT> && php artisan schedule:run >> /dev/null 2>&1`.
- В `.env` сайта настроен **публичный ключ подписи обновлений** из того же
  ключа, что подписывает сборку в GitHub:
  `UPDATES_PUBLIC_KEY` (путь к `config/update-public.pem`) или
  `UPDATES_PUBLIC_KEYS` (список). Без него подписанный манифест не пройдёт
  проверку — это сделано намеренно, «тихого» перехода на SHA-256 нет.

## 2. Отдельный SSH-ключ для GitHub Actions

Ключ создаётся **только для staging**, без парольной фразы (GitHub Actions
не умеет вводить пароль), и не переиспользуется от других сайтов/сервисов.

На локальной машине:

```bash
ssh-keygen -t ed25519 -C "github-actions-staging-daragent" -f ~/.ssh/nabilet_staging_ed25519
# публичный ключ добавляем на хостинге в ~/.ssh/authorized_keys пользователя SSH
cat ~/.ssh/nabilet_staging_ed25519.pub
```

Приватный ключ `~/.ssh/nabilet_staging_ed25519` (содержимое целиком, от строки
начала PEM-блока `BEGIN OPENSSH PRIVATE KEY` до строки окончания
`END OPENSSH PRIVATE KEY`) пойдёт в секрет `STAGING_SSH_PRIVATE_KEY`.

## 3. Проверка known_hosts (защита от MITM)

Получаем отпечаток хоста **до** первого подключения и сверяем его с панелью
хостинга (TimeWeb показывает SSH-хост и порт в карточке сайта):

```bash
ssh-keyscan -p <SSH_PORT> -t ed25519 <SSH_HOST> | tee ~/.ssh/nabilet_staging_known_hosts
ssh-keygen -lf ~/.ssh/nabilet_staging_known_hosts
```

Содержимое `nabilet_staging_known_hosts` целиком идёт в секрет
`STAGING_SSH_KNOWN_HOSTS`. Workflow подключается с
`-o StrictHostKeyChecking=yes -o UserKnownHostsFile="$RUNNER_TEMP/ssh/known_hosts"`:
при несовпадении отпечатка деплой **отказывается**, а не «принимает новый ключ».

Проверка вручную (должна пройти без вопроса «Are you sure you want to continue»):

```bash
ssh -i ~/.ssh/nabilet_staging_ed25519 -p <SSH_PORT> \
    -o UserKnownHostsFile=~/.ssh/nabilet_staging_known_hosts \
    -o StrictHostKeyChecking=yes <SSH_USER>@<SSH_HOST> 'pwd; ls -la'
```

## 4. Определение SITE_ROOT

`SITE_ROOT` — **каталог, который содержит `artisan`, `public_html/`, `storage/` и
`.env`**, а НЕ сам `public_html/` и НЕ корень аккаунта:

```bash
ssh ... '<SSH_USER>@<SSH_HOST>' 'find ~ -maxdepth 4 -name artisan -o -maxdepth 4 -name install.lock 2>/dev/null'
# типичный ответ: /home/c/ce99429/DarAgent/artisan
# значит: SITE_ROOT=/home/c/ce99429/DarAgent
```

Проверка на сервере:

```bash
cd <SITE_ROOT> && ls -la artisan public_html/index.php storage/install.lock .env
php artisan --version
php artisan nabilet:update:status   # если команда доступна установленной версии
```

> Частая ошибка распаковки: если в `public_html/` появился вложенный
> `public_html/`, см. лечение в `docs/deploy-timeweb.md` («Частая ошибка
> распаковки»).

## 5. Ключ подписи обновлений (обязателен)

Постоянный staging **не принимает неподписанные архивы**. Один приватный ключ
используется для подписи манифеста в CI, публичный — на сайте:

```bash
# один раз, локально; приватный ключ НЕ кладётся в репозиторий
openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:4096 -out nabilet-update-private.pem
openssl pkey -in nabilet-update-private.pem -pubout -out config/update-public.pem
```

- Секрет GitHub `NABILET_UPDATE_PRIVATE_KEY_PEM` = содержимое
  `nabilet-update-private.pem`.
- `config/update-public.pem` копируется на сервер в `<SITE_ROOT>/config/`, в
  `.env` добавляется `UPDATES_PUBLIC_KEY=<SITE_ROOT>/config/update-public.pem`
  (или содержимое ключа через `UPDATES_PUBLIC_KEYS`).

`deploy-staging.yml` останавливается, если `NABILET_UPDATE_PRIVATE_KEY_PEM` не
задан; `apply-on-server.sh` требует 4-й аргумент (подписанный `manifest.json`)
и запускает `nabilet:update:apply --require-signature`.

## 6. GitHub Environment `staging` и секреты

Settings → Environments → **New environment: `staging`** (при необходимости
Restrict to branch `main`, Required reviewers). Затем Secrets для `staging`:

| Секрет | Обязателен | Источник |
|---|---|---|
| `STAGING_SSH_HOST` | да | хост SSH из панели TimeWeb |
| `STAGING_SSH_USER` | да | пользователь SSH |
| `STAGING_SSH_PORT` | нет (22) | порт SSH из панели |
| `STAGING_SSH_PRIVATE_KEY` | да | приватный ключ из §2 |
| `STAGING_SSH_KNOWN_HOSTS` | да | отпечаток из §3 |
| `STAGING_SITE_ROOT` | да | каталог из §4 |
| `STAGING_URL` | да | `https://daragent.ru` (совпадает с `APP_URL`) |
| `STAGING_API_TOKEN` | нет | Bearer системного администратора для QA-отчёта |
| `STAGING_ADMIN_EMAIL` | для functional/regression/visual | email админа staging |
| `STAGING_ADMIN_PASSWORD` | для functional/regression/visual | пароль админа staging |
| `NABILET_UPDATE_PRIVATE_KEY_PEM` | да | приватный ключ подписи из §5 (Secret на репозитории или в Environment `staging`) |

> `NABILET_UPDATE_PRIVATE_KEY_PEM` и `STAGING_*` передаются в workflow только
> через `env:`, никогда не интерполируются в `run:` и не попадают в отчёты.

## 7. Первое развёртывание daragent.ru

Предусловия: сайт уже установлен вручную по `docs/deploy-timeweb.md` (мастер
`/install` закрыт, cron настроен, публичный ключ обновлений на месте),
`SITE_ROOT` / `STAGING_*` внесены в Environment `staging`.

1. Actions → **Deploy staging** → Run workflow → `ref: main`.
2. Ждём jobs: `resolve` → `gates` (CI для того же SHA) → `package`
   (подписанный update-safe ZIP, проверка `--check-signature`) → `deploy`
   (бэкап → `nabilet:update:apply --require-signature` → тики → health/API-smoke
   → браузерный smoke).
3. В `GITHUB_STEP_SUMMARY` и артефакте `staging-report-<sha>` проверяем:
   `resolved commit`, `version`, `archive sha256`, `manifest signature: required
   and verified`, `API smoke` без FAIL.
4. На сервере: `cd <SITE_ROOT> && php artisan nabilet:update:status`,
   `curl -fsS https://daragent.ru/api/v1/health` — версия/commit совпадают с
   отчётом; `GET /install` → 404.

Если до этого на daragent.ru стояла версия старше подписанных манифестов,
первый деплой делается **вручную** один раз с подписанным архивом и публичным
ключом (см. `docs/ONE-CLICK-UPDATE.md`): после этого сайт понимает подпись, и
дальнейшие автоматические деплои идут только подписанными архивами.

## 8. Тестирование daragent.ru после деплоя

Actions → **Staging QA** → Run workflow, `ref: main`, `create_issues: false`
(сначала без создания Issues), последовательно режимы:

1. `smoke` — быстрые безопасные проверки (`/api/v1/health`, `/api/v1/storefront`,
   SPA-оболочка, закрытый `/install`, запрет dotfiles/vendor/config, вход в
   админку). Менять данные не требует.
2. `oauth` — диагностика MCP/OAuth 2.1: `/.well-known/oauth-*`, отказ `/mcp`
   без токена, `/api/v1/admin/qa/report`.
3. `functional` — авторизованные сценарии админки и витрины на **отдельной
   тестовой организации** `QA Staging <timestamp>` и синтетических данных
   (площадка, схема зала, событие, цены, публикация, запуск продаж, бронь и
   отпуск места; без реальных платежей). Проверяется и приём ошибок фронтенда:
   `window.onerror`, `unhandledrejection`, HTTP-ошибки приходят в
   `/api/v1/admin/qa/frontend-errors` без секретов и персональных данных.
4. `visual` — скриншоты витрины и админки на desktop 1440×900 и mobile
   390×844 (`qa-visual/*.png`, `visual-manifest.json`).
5. `regression` — полный набор: всё выше + отдельный тест установки в
   подкаталог (`/nabilet/`) и тест обновления предыдущей версии с сохранением
   данных на **одноразовых** CI-стендах (БД `subdir_smoke`, `install_smoke`,
   `upgrade_smoke`; постоянный staging и его БД не трогаются).

Результат каждого запуска: артефакт `qa-report-<sha>` (машиночитаемый
`nabilet-qa-report-v1`: `id`, `commit`, `url`, `expected`, `actual`, ссылки на
`screenshot`/`trace`), `GITHUB_STEP_SUMMARY` и скриншоты.

Когда набор стабилен и нужно завести задачи по найденным дефектам, запустить
`functional` или `regression` с `create_issues: true`: новые воспроизводимые
ошибки станут Issues с меткой `<!-- nabilet-qa-fingerprint:... -->`; уже
известные (открытые или закрытые) **не дублируются**.

## 9. Ограничения

- Первый деплой требует, чтобы сайт был уже установлен и понимал подписанный
  манифест (публичный ключ + `appliesTo` — только на более новую версию).
- Живые платёжные ключи, SMTP и OAuth-провайдеры staging зависят от его `.env`
  и в этот workflow не входят; functional проверяет бронь без реальной оплаты.
- Режимы `install-subdir` и `upgrade` выполняются на одноразовых CI-стендах с
  loopback HTTPS, а не на daragent.ru (нельзя переустанавливать рабочий сайт).
- Установка в подкаталог требует серверной конфигурации, проксирующей
  `/<sub>/` на `public_html/` сайта; сам код поддерживает `<base href>`,
  API и ассеты из подкаталога (тест `install-subdir.spec.ts`).
