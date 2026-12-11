NABILET 1.17.6 — установка на TimeWeb (shared hosting)
=====================================================

ГЛАВНОЕ: распаковывать архив нужно в КАТАЛОГ САЙТА, а НЕ в public_html.
Путь ниже (<КАТАЛОГ_САЙТА>) замените на фактический путь вашей площадки —
например, /home/c/ce99429/site (у вас он будет другим).

Правильная структура:

  /home/<...>/site/              <- каталог сайта, сюда распаковываем ZIP
  |-- app/  bootstrap/  config/  database/  vendor/  dist/  storage/
  |-- .env                       (создаётся мастером, в архиве его нет)
  `-- public_html/               <- DocumentRoot TimeWeb (виден по HTTP)
      |-- index.php
      |-- .htaccess
      |-- .user.ini
      `-- robots.txt

Распаковка:

  cd /home/<...>/site
  unzip -q ~/nabilet-hosting-v1.17.6-*.zip
  rm -f public_html/index.html
  chmod -R ug+w storage bootstrap/cache

Проверка до установки:

  https://ваш-домен/robots.txt              -> 200
  https://ваш-домен/install                 -> страница мастера (200)
  https://ваш-домен/public_html/robots.txt  -> 404 (public_html НЕ внутри docroot)

После установки /install ОБЯЗАН отвечать 404 — это нормально и проверено в CI.
Истинный признак исправной структуры: /robots.txt = 200 и /api/v1/health =
JSON с "version":"1.17.6" и commit SHA.

ЕСЛИ РАСПАКОВАЛИ НЕ ТУДА (удвоилось public_html/public_html)
------------------------------------------------------------

Симптомы: https://домен/ -> 403, /install -> "Not Found",
          /public_html/robots.txt -> 200, а /robots.txt -> 404.

Лечение без переустановки (сохраняет .env, install.lock и базу):

  cd /home/<...>/site
  mv public_html public_html_wrong
  mv public_html_wrong/public_html ./public_html
  mv public_html_wrong/* public_html_wrong/.[!.]* ./ 2>/dev/null
  rmdir public_html_wrong
  rm -f public_html/index.html
  chmod -R ug+w storage bootstrap/cache

Проверка: ./app/, ./vendor/, ./storage/ лежат ЗДЕСЬ;
          ./public_html/index.php — внутри public_html.
Пока структура не исправлена, код лежит внутри DocumentRoot — исправьте сразу.

ЧТО ДАЛЬШЕ
----------

1. Откройте https://ваш-домен/install и пройдите мастер. Он сам проверит PHP,
   расширения, права, БД и HTTPS; создаст .env и APP_KEY; выполнит миграции;
   создаст администратора и организацию; настроит драйверы кеша/очереди;
   проверит витрину и API; покажет точную команду cron для фактического пути.
   После появления install.lock мастер повторно не запускается.
2. На финальном экране мастера — команда cron и разделы «ИИ-агент»,
   «Бэкапы», «Обновления».
3. Cron (раз в минуту; путь замените на свой):
   * * * * * cd /home/<...>/site && php artisan schedule:run >> /dev/null 2>&1
4. Для автоматических обновлений задайте на сайте NABILET_UPDATE_PUBLIC_KEY
   и NABILET_UPDATE_FEED_URL. Публичный ключ можно ввести прямо в мастере
   (если релиз подписан). ПРИВАТНЫЙ ключ на сайт НЕ кладётся — он хранится
   только в CI.
5. Подключение ИИ-агента: админка → «ИИ-агент» → «Подключение». Для ChatGPT
   следуйте docs/CHATGPT-CONNECTION.md (OAuth 2.1, CIMD, scopes).
6. Функциональные тесты: админка → «Центр тестирования» (системный
   администратор) или MCP-инструменты agent:tests:read/run. Сценарии с
   изменением данных работают только в изолированном sandbox-окружении
   (NABILET_QA_SANDBOX=true + отдельная БД).

Подробная документация: https://github.com/fegerV/nabilet/tree/main/docs
(в архив каталог docs/ не входит намеренно). Ключевые документы:
  docs/DEPLOY-TIMEWEB.md      — развёртывание и эксплуатация на Timeweb
  docs/CHATGPT-CONNECTION.md  — подключение ChatGPT (OAuth, scopes, callback)
  docs/MCP-TESTING.md         — тестирование через MCP
  docs/BACKUP-RESTORE.md      — резервное копирование и восстановление
  docs/RELEASE-ACCEPTANCE.md  — приёмочные испытания релизных архивов
  docs/EMERGENCY-RESTORE.md   — аварийное восстановление

Проверка целостности (файл .sha256 лежит рядом с ZIP):

  sha256sum -c nabilet-hosting-v1.17.6-*.zip.sha256

Манифест подписывается в CI при наличии ключа подписи (signed=true). Проверка
подписи доступна в репозитории:

  php tools/verify-release-artifact.php \
    --manifest=manifest.json --expected-version=1.17.6 \
    "--public-key=<путь к update-public.pem>" --check-signature
