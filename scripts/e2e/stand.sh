#!/usr/bin/env bash
set -euo pipefail
: "${RUNNER_TEMP:?Only run on an isolated Actions runner}"
: "${E2E_REQUIRED:?Required acceptance mode must be set}"
test "$GITHUB_ACTIONS" = true
test -f "$E2E_ARCHIVE" || { echo '::error::Missing required update-safe hosting archive (E2E_ARCHIVE)'; exit 1; }
# The real installer requires HTTPS, including for disposable installations.
sudo apt-get update -qq
sudo apt-get install -y nginx
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj '/CN=127.0.0.1' \
  -addext 'subjectAltName=IP:127.0.0.1' \
  -keyout "$RUNNER_TEMP/e2e.key" -out "$RUNNER_TEMP/e2e.crt" 2>/dev/null
sudo cp "$RUNNER_TEMP/e2e.crt" /usr/local/share/ca-certificates/nabilet-e2e.crt
sudo update-ca-certificates
for pair in 8443:8088 8444:8089; do
  tls=${pair%:*}; upstream=${pair#*:}
  sudo tee "/etc/nginx/conf.d/e2e-$tls.conf" >/dev/null <<NGINX
server {
  listen 127.0.0.1:$tls ssl;
  ssl_certificate $RUNNER_TEMP/e2e.crt;
  ssl_certificate_key $RUNNER_TEMP/e2e.key;
  client_max_body_size 132m;
  location / {
    proxy_pass http://127.0.0.1:$upstream;
    proxy_set_header Host \$http_host;
    proxy_set_header X-Forwarded-Proto https;
    proxy_read_timeout 300s;
  }
}
NGINX
done
sudo nginx -t
sudo service nginx restart
php scripts/smoke/db-setup-smoke.php
mysql -h 127.0.0.1 -P 3307 -uroot -prootpass <<'SQL'
SET GLOBAL log_bin_trust_function_creators = 1;
CREATE DATABASE upgrade_smoke CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
GRANT ALL PRIVILEGES ON upgrade_smoke.* TO 'installer'@'%';
GRANT PROCESS, SHOW_ROUTINE ON *.* TO 'installer'@'%';
SQL

for kind in current previous; do
  if [ "$kind" = current ]; then
    archive_dir="$RUNNER_TEMP/current-full"; port=8088; db=install_smoke; url="$E2E_BASE_URL"
  else
    archive_dir="$RUNNER_TEMP/previous"; port=8089; db=upgrade_smoke; url="$E2E_UPGRADE_URL"
  fi
  export E2E_SITE_ROOT="$RUNNER_TEMP/e2e-$kind"
  export E2E_INSTALL_URL="$url"
  export E2E_DATABASE="$db"
  test ! -e "$E2E_SITE_ROOT"
  mkdir "$E2E_SITE_ROOT"
  unzip -q "$archive_dir"/*.zip -d "$E2E_SITE_ROOT"
  test -f "$E2E_SITE_ROOT/public_html/index.php"
  test -f "$E2E_SITE_ROOT/vendor/autoload.php"
  test ! -e "$E2E_SITE_ROOT/.env"
  cp scripts/smoke/router-smoke.php "$E2E_SITE_ROOT/public_html/router-smoke.php"
  php -S "127.0.0.1:$port" -t "$E2E_SITE_ROOT/public_html" "$E2E_SITE_ROOT/public_html/router-smoke.php" > "$RUNNER_TEMP/$kind-http.log" 2>&1 &
  ready=0
  for i in $(seq 1 40); do
    if curl -fsS "$E2E_INSTALL_URL/robots.txt" >/dev/null; then ready=1; break; fi
    sleep 1
  done
  test "$ready" = 1
  php scripts/smoke/smoke-install.php > "$RUNNER_TEMP/$kind-install.log" 2>&1
  sed -i '/^TRUSTED_PROXIES=/d' "$E2E_SITE_ROOT/.env"
  cat >> "$E2E_SITE_ROOT/.env" <<'ENV'

APP_ENV=testing
SESSION_SECURE_COOKIE=true
PAYMENT_DEMO_MODE=true
MAIL_MAILER=log
QUEUE_CONNECTION=database
TRUSTED_PROXIES=127.0.0.1
ENV
  # The pinned 1.17.2 installer does not write a QR signing key; without one
  # ticket issuance fails 500 QR_SECRET_NOT_CONFIGURED. Give both stands a
  # valid disposable key (the current installer generates its own).
  printf '\nTICKET_QR_SECRET=base64:%s\n' "$(openssl rand -base64 32 | tr -d '\n')" >> "$E2E_SITE_ROOT/.env"
  php "$E2E_SITE_ROOT/artisan" config:clear
  curl -fsS "$E2E_INSTALL_URL/api/v1/health" > "$RUNNER_TEMP/$kind-health.json"
  php scripts/e2e/site.php seed > "$RUNNER_TEMP/$kind-fixture.json"
done
{
  echo "E2E_SITE_ROOT=$RUNNER_TEMP/e2e-current"
  echo "E2E_UPGRADE_ROOT=$RUNNER_TEMP/e2e-previous"
  echo "E2E_FIXTURE=$RUNNER_TEMP/current-fixture.json"
  echo "E2E_UPGRADE_FIXTURE=$RUNNER_TEMP/previous-fixture.json"
} >> "$GITHUB_ENV"
