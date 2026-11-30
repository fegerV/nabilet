NABILET 1.17.0 — установка на TimeWeb (shared hosting)
=====================================================

ГЛАВНОЕ: распаковывать архив нужно в КАТАЛОГ САЙТА, а НЕ в public_html.

Правильная структура:

  /home/c/ce99429/DarAgent/        <- каталог сайта, сюда распаковываем ZIP
  |-- app/  bootstrap/  config/  database/  vendor/  dist/  storage/
  |-- .env                         (создаётся мастером, в архиве его нет)
  `-- public_html/                 <- DocumentRoot TimeWeb (виден по HTTP)
      |-- index.php
      |-- .htaccess
      |-- .user.ini
      `-- robots.txt

Распаковка:

  cd /home/c/ce99429/DarAgent
  unzip -q ~/nabilet-hosting-v1.17.0-*.zip
  rm -f public_html/index.html
  chmod -R ug+w storage bootstrap/cache

Проверка до установки:

  https://ваш-домен/robots.txt              -> 200
  https://ваш-домен/install                 -> страница мастера (200)
  https://ваш-домен/public_html/robots.txt  -> 404 (public_html НЕ внутри docroot)

После установки /install ОБЯЗАН отвечать 404 — это нормально и проверено в CI.
Истинный признак исправной структуры: /robots.txt = 200 и /api/v1/health =
JSON с "version":"1.17.0".


ЕСЛИ РАСПАКОВАЛИ НЕ ТУДА (удвоилось public_html/public_html)
------------------------------------------------------------

Симптомы: https://домен/ -> 403, /install -> "Not Found",
          /public_html/robots.txt -> 200, а /robots.txt -> 404.

Лечение без переустановки (сохраняет .env, install.lock и базу):

  cd /home/c/ce99429/DarAgent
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

1. Откройте https://ваш-домен/install и пройдите мастер. Он сам создаст .env,
   миграции, администратора и организацию. После появления install.lock
   мастер повторно не запускается — это запрещено.
2. На финальном экране мастера — инструкции cron, MCP и обновлений.
3. Cron (раз в минуту):
   * * * * * cd /home/c/ce99429/DarAgent && php artisan schedule:run >> /dev/null 2>&1
4. Для автоматических обновлений задайте на сайте NABILET_UPDATE_PUBLIC_KEY
   и NABILET_UPDATE_FEED_URL. Публичный ключ можно ввести прямо в мастере.
   ПРИВАТНЫЙ ключ на сайт НЕ кладётся — он хранится только в CI.

Подробная документация: https://github.com/fegerV/nabilet/tree/main/docs
(в архив каталог docs/ не входит намеренно).

Проверка целостности (файл .sha256 лежит рядом с ZIP):

  sha256sum -c nabilet-hosting-v1.17.0-*.zip.sha256

Манифест подписан в CI (`signed=true`). Проверка подписи доступна в репозитории:

  php tools/verify-release-artifact.php \
    --manifest=manifest.json --expected-version=1.17.0 \
    "--public-key=<путь к update-public.pem>" --check-signature
