#!/usr/bin/env bash
# Применение обновления NABILET на staging-сервере (запускается по SSH).
#
# Аргументы:
#   $1 — корень сайта (каталог с artisan, public_html, storage)
#   $2 — путь к update-safe ZIP-архиву на сервере
#   $3 — ожидаемая SHA-256 архива
#   $4 — путь к подписанному manifest.json (ОБЯЗАТЕЛЕН)
#   $5 — ожидаемый канал (необязательно, по умолчанию staging)
#   $6 — ожидаемый номер сборки (необязательно)
#
# Безопасность: архив проверяется по SHA-256 до постановки в очередь, манифест
# обязан быть подписан доверенным ключом сайта (`--require-signature`), а сама
# подмена файлов, миграции, журнал, блокировка и откат остаются в
# `UpdateOrchestrator` (`nabilet:update:apply` + `nabilet:update:tick`).
# Разрушительные операции (пересоздание или удаление БД, снос каталогов) здесь
# запрещены: обновление идёт только через конечный автомат с бэкапом и откатом.
# На сервере не нужны Docker, Node.js и Composer — только PHP CLI и cron.
set -euo pipefail

if [ "$#" -lt 4 ]; then
  echo "usage: apply-on-server.sh <site_root> <archive> <sha256> <signed_manifest>" >&2
  exit 2
fi

SITE_ROOT="$1"
ARCHIVE="$2"
EXPECTED_SHA="$3"
MANIFEST="$4"
PHP_BIN="${PHP_BIN:-php}"

cd "$SITE_ROOT"
[ -f artisan ] || { echo "artisan not found in $SITE_ROOT" >&2; exit 1; }
[ -f public_html/index.php ] || { echo "public_html/index.php not found in $SITE_ROOT" >&2; exit 1; }
[ -f "$ARCHIVE" ] || { echo "archive not found: $ARCHIVE" >&2; exit 1; }
[ -f "$MANIFEST" ] || { echo "signed manifest not found: $MANIFEST" >&2; exit 1; }

# Запрет установки development-сборок на production на уровне удалённого скрипта:
# даже при ошибочно настроенном SSH-доступе к продакшн-серверу скрипт откажет.
if [ -f "$SITE_ROOT/.env" ] && grep -Eq '^\s*APP_ENV\s*=\s*production\s*$' "$SITE_ROOT/.env"; then
  echo "refusing to apply staging/dev build on APP_ENV=production" >&2
  exit 1
fi

CHANNEL="${5:-staging}"
BUILD_NUMBER="${6:-}"
EXPECT_CHANNEL_ARG=()
EXPECT_BUILD_ARG=()
if [ -n "$CHANNEL" ]; then EXPECT_CHANNEL_ARG=(--expected-channel="$CHANNEL"); fi
if [ -n "$BUILD_NUMBER" ]; then EXPECT_BUILD_ARG=(--expected-build-number="$BUILD_NUMBER"); fi

# Подпись обязательна: пустой или отсутствующий signature — отказ до любых изменений.
"$PHP_BIN" -r '
$raw = @file_get_contents($argv[1]);
$m = is_string($raw) ? json_decode($raw, true) : null;
if (!is_array($m) || (string) ($m["signature"] ?? "") === "") {
    fwrite(STDERR, "manifest is not signed\n");
    exit(1);
}
echo "manifest signature present\n";
' "$MANIFEST"

ACTUAL_SHA="$(sha256sum "$ARCHIVE" | awk '{print $1}')"
if [ "$ACTUAL_SHA" != "$EXPECTED_SHA" ]; then
  echo "sha256 mismatch: expected $EXPECTED_SHA, got $ACTUAL_SHA" >&2
  exit 1
fi

echo "== pre-deploy backup =="
"$PHP_BIN" artisan backup:run --local --mode=full --no-rotate

echo "== queue update (signed manifest required) =="
"$PHP_BIN" artisan nabilet:update:apply "$ARCHIVE" --manifest="$MANIFEST" --require-signature \
  "${EXPECT_CHANNEL_ARG[@]}" "${EXPECT_BUILD_ARG[@]}"

echo "== process queued backup job =="
"$PHP_BIN" artisan queue:work --stop-when-empty --tries=1 --timeout=120 || true

echo "== tick loop (separate process per step) =="
for _ in $(seq 1 40); do
  OUT="$("$PHP_BIN" artisan nabilet:update:tick 2>&1 || true)"
  echo "$OUT"
  if printf '%s' "$OUT" | grep -qE 'Обновление #[0-9]+: done( |$)'; then
    echo "== update done =="
    "$PHP_BIN" artisan queue:restart || true
    exit 0
  fi
  if printf '%s' "$OUT" | grep -qE 'Обновление #[0-9]+: (failed|failed_after_swap|rolled_back|cancelled)( |$)'; then
    echo "update finished unsuccessfully; see admin update history/journal" >&2
    exit 1
  fi
  "$PHP_BIN" artisan queue:work --stop-when-empty --tries=1 --timeout=120 >/dev/null 2>&1 || true
  sleep 2
done

echo "update did not finish within tick loop" >&2
exit 1
