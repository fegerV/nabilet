#!/usr/bin/env bash
# Одноразовый CI-стенд для проверки установки в подкаталог (/nabilet/).
# НЕ трогает постоянный staging и production: отдельная БД subdir_smoke,
# отдельный каталог в $RUNNER_TEMP, loopback HTTPS 8445 -> PHP 8090.
set -euo pipefail
: "${RUNNER_TEMP:?Only run on an isolated Actions runner}"
: "${E2E_ARCHIVE:?Missing full hosting archive}"
: "${GITHUB_ACTIONS:?Only run in GitHub Actions}"

SUBDIR_URL="${QA_SUBDIR_URL:-https://127.0.0.1:8445/nabilet}"
SUBDIR_DB="${E2E_DATABASE:-subdir_smoke}"

sudo apt-get update -qq
sudo apt-get install -y nginx
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj '/CN=127.0.0.1' \
  -addext 'subjectAltName=IP:127.0.0.1' \
  -keyout "$RUNNER_TEMP/subdir.key" -out "$RUNNER_TEMP/subdir.crt" 2>/dev/null
sudo tee /etc/nginx/conf.d/nabilet-subdir.conf >/dev/null <<NGINX
server {
  listen 127.0.0.1:8445 ssl;
  ssl_certificate $RUNNER_TEMP/subdir.crt;
  ssl_certificate_key $RUNNER_TEMP/subdir.key;
  client_max_body_size 132m;
  location / {
    proxy_pass http://127.0.0.1:8090;
    proxy_set_header Host \$http_host;
    proxy_set_header X-Forwarded-Proto https;
    proxy_read_timeout 300s;
  }
}
NGINX
sudo nginx -t
sudo service nginx restart

php scripts/smoke/db-setup-smoke.php
mysql -h 127.0.0.1 -P 3307 -uroot -prootpass <<SQL
SET GLOBAL log_bin_trust_function_creators = 1;
CREATE DATABASE IF NOT EXISTS ${SUBDIR_DB} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
GRANT ALL PRIVILEGES ON ${SUBDIR_DB}.* TO 'installer'@'%';
GRANT PROCESS, SHOW_ROUTINE ON *.* TO 'installer'@'%';
SQL

SITE="$RUNNER_TEMP/subdir-site"
DOCROOT="$RUNNER_TEMP/subdir-docroot"
rm -rf "$SITE" "$DOCROOT"
mkdir -p "$SITE" "$DOCROOT"
unzip -q "$E2E_ARCHIVE" -d "$SITE"
test -f "$SITE/public_html/index.php"
test -f "$SITE/vendor/autoload.php"
test ! -e "$SITE/.env"
cp scripts/qa/subdir-router.php "$DOCROOT/router.php"
QA_SUBDIR_APP_ROOT="$SITE" php -S 127.0.0.1:8090 -t "$DOCROOT" "$DOCROOT/router.php" > "$RUNNER_TEMP/subdir-http.log" 2>&1 &

ready=0
for i in $(seq 1 40); do
  if curl -fsS "$SUBDIR_URL/robots.txt" >/dev/null 2>&1; then ready=1; break; fi
  sleep 1
done
test "$ready" = 1 || { echo '::error::subdirectory stand did not become ready'; tail -50 "$RUNNER_TEMP/subdir-http.log"; exit 1; }

E2E_INSTALL_URL="$SUBDIR_URL" E2E_SITE_ROOT="$SITE" E2E_DATABASE="$SUBDIR_DB" \
  php scripts/smoke/smoke-install.php > "$RUNNER_TEMP/subdir-install.log" 2>&1 || {
    echo '::error::subdirectory installer smoke failed'; cat "$RUNNER_TEMP/subdir-install.log"; exit 1;
  }

sed -i '/^TRUSTED_PROXIES=/d' "$SITE/.env"
cat >> "$SITE/.env" <<'ENV'

APP_ENV=testing
SESSION_SECURE_COOKIE=true
PAYMENT_DEMO_MODE=true
MAIL_MAILER=log
QUEUE_CONNECTION=database
TRUSTED_PROXIES=127.0.0.1
TICKET_QR_SECRET=base64:__QA_SUBDIR__
ENV
SECRET="$(openssl rand -base64 32 | tr -d '\n')"
sed -i "s|TICKET_QR_SECRET=base64:__QA_SUBDIR__|TICKET_QR_SECRET=base64:${SECRET}|" "$SITE/.env"
php "$SITE/artisan" config:clear
curl -fsS "$SUBDIR_URL/api/v1/health" > "$RUNNER_TEMP/subdir-health.json"

{
  echo "QA_BASE_URL=$SUBDIR_URL"
  echo "E2E_SITE_ROOT=$SITE"
} >> "$GITHUB_ENV"
echo "Subdirectory stand ready: $SUBDIR_URL (db=$SUBDIR_DB)"
