#!/usr/bin/env bash
set -euo pipefail
: "${RUNNER_TEMP:?Only run on an isolated Actions runner}"
: "${E2E_REQUIRED:?Required acceptance mode must be set}"
test "$GITHUB_ACTIONS" = true
test -f "$E2E_ARCHIVE"
php scripts/smoke/db-setup-smoke.php
mysql -h 127.0.0.1 -P 3307 -uroot -prootpass <<'SQL'
SET GLOBAL log_bin_trust_function_creators = 1;
CREATE DATABASE upgrade_smoke CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
GRANT ALL PRIVILEGES ON upgrade_smoke.* TO 'installer'@'%';
GRANT PROCESS, SHOW_ROUTINE ON *.* TO 'installer'@'%';
SQL

for kind in current previous; do
  if [ "$kind" = current ]; then
    archive_dir="$RUNNER_TEMP/current-full"; port=8088; db=install_smoke
  else
    archive_dir="$RUNNER_TEMP/previous"; port=8089; db=upgrade_smoke
  fi
  export E2E_SITE_ROOT="$RUNNER_TEMP/e2e-$kind"
  export E2E_INSTALL_URL="http://127.0.0.1:$port"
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
  cat >> "$E2E_SITE_ROOT/.env" <<'ENV'

PAYMENT_DEMO_MODE=true
MAIL_MAILER=log
QUEUE_CONNECTION=database
ENV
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
