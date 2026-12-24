# Автоматическое развёртывание staging (SSH/SFTP)

Workflow: `.github/workflows/deploy-staging.yml`
Скрипты: `scripts/deploy/apply-on-server.sh`, `scripts/deploy/staging-smoke.php`
Гейт инвариантов: `tools/verify-staging-deploy.php` (запускается в CI-job `verify`).
Подключение хостинга и первое развёртывание: `docs/STAGING-TIMEWEB.md`.
Тестирование уже установленного сайта: `.github/workflows/staging-qa.yml`,
гейт `tools/verify-staging-qa.php`.

## Что делает

Ручной запуск (`workflow_dispatch`) с указанием ветки, тега или commit SHA:

1. Берёт **точный commit SHA** (`git rev-parse HEAD` после checkout `ref`).
2. Прогоняет обязательные гейты CI для этого же коммита (`uses: ./.github/workflows/ci.yml`).
3. Устанавливает зависимости по lock-файлам (`npm ci`), выполняет `typecheck` и Vitest.
4. Собирает frontend (`npm run build`) и update-safe ZIP (`scripts/build-hosting-zip.php --update-safe`).
5. Проверяет артефакт (`tools/verify-release-artifact.php`: версия, commit, SHA-256).
6. Копирует ZIP, `manifest.json` и `apply-on-server.sh` на staging по SCP.
7. На сервере: сверяет SHA-256, делает **предварительный бэкап** (`backup:run --local --mode=full`), ставит обновление в очередь (`nabilet:update:apply`).
8. Шаги обновления выполняются **отдельными процессами** `nabilet:update:tick` (бэкап → staging → подмена файлов → миграции → проверка), с очередью для фонового бэкапа.
9. Проверяет `/api/v1/health` (статус, версия, commit) и `/api/v1/storefront`.
10. Если задан `STAGING_API_TOKEN` — проверяет `/api/v1/admin/qa/report` (версия, commit, разделы отчёта).
11. Запускает read-only браузерный smoke (`tests/e2e/oauth-connection.spec.ts --grep "OAuth metadata advertises"`).
12. Публикует `staging-report.json` в artifact и `GITHUB_STEP_SUMMARY`.

Production этот workflow **не обновляет**: используются только секреты `STAGING_*`,
триггер только ручной, конкуренция `deploy-staging` сериализует запуски.

## Требования к staging-хостингу (shared hosting)

- PHP CLI 8.3+ (рекомендуется 8.4) с расширениями `json, mbstring, openssl, pdo, pdo_mysql, curl, zip, gd`.
- MySQL 8.0+ (CHECK/триггеры; 5.7 — degraded).
- SSH/SFTP-доступ; **Docker, Node.js и Composer на сервере не нужны** — артефакт уже содержит `vendor/` и `dist/`.
- Cron раз в минуту на `php artisan schedule:run` (нужен для `nabilet:update:tick` и очередей).
- Установленный NABILET (есть `storage/install.lock`) и право записи в `storage/`.
- Для фонового бэкапа обновления — либо работающий воркер очереди, либо выполнение `php artisan queue:work --stop-when-empty` (скрипт делает это сам между тиками).
- `APP_URL` совпадает с `STAGING_URL` (иначе OAuth metadata и редиректы будут с чужим доменом).

## Секреты GitHub (Settings → Secrets and variables → Actions)

| Секрет | Обязателен | Назначение |
|---|---|---|
| `STAGING_SSH_HOST` | да | Хост SSH/SFTP staging |
| `STAGING_SSH_USER` | да | Пользователь SSH |
| `STAGING_SSH_PORT` | нет (22) | Порт SSH |
| `STAGING_SSH_PRIVATE_KEY` | да | Приватный ключ (PEM/OpenSSH), только для staging |
| `STAGING_SSH_KNOWN_HOSTS` | да | Строка(и) `known_hosts` для хоста — защита от MITM |
| `STAGING_SITE_ROOT` | да | Каталог сайта с `artisan`, `public_html`, `storage` |
| `STAGING_URL` | да | Публичный HTTPS-адрес staging (например `https://staging.example.ru`) |
| `STAGING_API_TOKEN` | нет | Bearer-токен администратора staging для проверки QA-отчёта |
| `NABILET_UPDATE_PRIVATE_KEY_PEM` | **да** | Ключ подписи манифеста (тот же, что у релизов). Без него сборка останавливается: постоянный staging не принимает неподписанные обновления |

Пароли и токены не записываются в репозиторий и не печатаются в логах:
workflow передаёт секреты только через `env:`, `staging-smoke.php` не выводит токен.

## Ручное развёртывание без GitHub Actions

```bash
# на staging-сервере (из каталога сайта)
php artisan backup:run --local --mode=full --no-rotate
php artisan nabilet:update:apply /path/to/nabilet-update-safe-X.Y.Z.zip \
  --manifest=/path/to/manifest.json --require-signature
php artisan queue:work --stop-when-empty --tries=1 --timeout=120
php artisan nabilet:update:tick   # повторять отдельными процессами до status=done
```

`nabilet:update:apply` не подменяет файлы и не запускает миграции сам — он лишь
проверяет архив/манифест и вызывает `UpdateOrchestrator::start()` (та же
блокировка, бэкап, журнал, предполётные проверки и откат, что у кнопки в
админке). Для постоянного staging `--require-signature` обязателен: без
подписанного `--manifest` команда отказывает до постановки в очередь.

## Откат и восстановление

- Файловый откат без начатых миграций: `POST /api/v1/admin/system/update/rollback`
  с фразой `ROLLBACK` (или автооткат по таймауту). Если миграции уже начаты,
  откат файлов блокируется — сначала восстановите БД из страховочной копии
  (`docs/UPDATER-EMERGENCY-RECOVERY.md`, `docs/EMERGENCY-RESTORE.md`).
- Предварительный бэкап из шага 7 лежит в `storage/app/backups/` (имя файла —
  в выводе `backup:run`).
- Если обновление упало до подмены файлов (`failed`) — сайт продолжает работать
  на прежней версии; повторный запуск workflow безопасен.

## Ограничения

- Подписанный манифест принимается только для **более новой** версии
  (`ReleaseManifest::appliesTo`). Повторное развёртывание того же `version`
  (например, новый коммит без бампа версии) требует бампа версии: обход подписи
  по SHA-256 для постоянного staging запрещён.
- Браузерный smoke на staging read-only и проверяет только OAuth discovery;
  полный сценарий покупки выполняется в `hosting-e2e` на одноразовом стенде.
- Первый деплой на staging требует, чтобы сайт был установлен и cron уже
  обрабатывал `nabilet:update:tick` (или скрипт сам крутит тики по SSH).
- Живые платёжные ключи, SMTP и OAuth-провайдеры staging зависят от его `.env`
  и в этот workflow не входят.
