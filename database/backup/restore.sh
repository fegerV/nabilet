#!/bin/bash
#
# NABILET Core - Database Restore Script
# 
# Production-ready restore script with:
# - Backup file validation
# - Pre-restore safety checks
# - Transaction-based restore (where supported)
# - Post-restore verification
# - Rollback capability
#
# Usage: ./restore.sh <backup_file> [options]
#   --force         Skip safety confirmations
#   --verify-only   Only verify backup integrity, don't restore
#   --dry-run       Show what would be done without executing
#

set -euo pipefail

# Configuration
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# SCRIPT_DIR is <repo>/database/backup, so the repo root is two levels up. Going
# up one level pointed BACKUP_DIR at <repo>/database/database/backup.
PROJECT_ROOT="$(cd "${SCRIPT_DIR}/../.." && pwd)"
BACKUP_DIR="${PROJECT_ROOT}/database/backup"

# Database configuration (from environment or .env)
DB_DRIVER="${DB_CONNECTION:-mysql}"
DB_HOST="${DB_HOST:-localhost}"
DB_PORT="${DB_PORT:-3306}"
DB_NAME="${DB_DATABASE:-nabilet}"
DB_USER="${DB_USERNAME:-nabilet}"
DB_PASSWORD="${DB_PASSWORD:-}"

# Colors for output
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
NC='\033[0m' # No Color

# Logging
log() {
    echo -e "${GREEN}[$(date '+%Y-%m-%d %H:%M:%S')]${NC} $1"
}

warn() {
    echo -e "${YELLOW}[$(date '+%Y-%m-%d %H:%M:%S')] WARNING:${NC} $1"
}

error() {
    echo -e "${RED}[$(date '+%Y-%m-%d %H:%M:%S')] ERROR:${NC} $1"
    exit 1
}

# Check arguments
if [[ $# -lt 1 ]]; then
    echo "Usage: $0 <backup_file> [options]"
    echo ""
    echo "Options:"
    echo "  --force         Skip safety confirmations"
    echo "  --verify-only   Only verify backup integrity"
    echo "  --dry-run       Show what would be done"
    echo ""
    echo "Examples:"
    echo "  $0 nabilet_nabilet_20260101_120000.sql.gz"
    echo "  $0 latest  # Restores most recent backup"
    exit 1
fi

BACKUP_FILE="$1"
shift

# Parse options
FORCE=false
VERIFY_ONLY=false
DRY_RUN=false

while [[ $# -gt 0 ]]; do
    case $1 in
        --force)
            FORCE=true
            shift
            ;;
        --verify-only)
            VERIFY_ONLY=true
            shift
            ;;
        --dry-run)
            DRY_RUN=true
            shift
            ;;
        *)
            error "Unknown option: $1"
            ;;
    esac
done

# Handle 'latest' keyword
if [[ "$BACKUP_FILE" == "latest" ]]; then
    BACKUP_FILE=$(ls -t "${BACKUP_DIR}"/nabilet_*.sql* 2>/dev/null | grep -v '\.sha256$' | grep -v '\.log$' | head -1)
    
    if [[ -z "$BACKUP_FILE" ]]; then
        error "No backup files found in ${BACKUP_DIR}"
    fi
    
    log "Using latest backup: ${BACKUP_FILE}"
fi

# Verify backup file exists
if [[ ! -f "$BACKUP_FILE" ]]; then
    # Try in backup directory
    if [[ -f "${BACKUP_DIR}/$(basename "$BACKUP_FILE")" ]]; then
        BACKUP_FILE="${BACKUP_DIR}/$(basename "$BACKUP_FILE")"
    else
        error "Backup file not found: ${BACKUP_FILE}"
    fi
fi

log "Starting database restore..."
log "Backup file: ${BACKUP_FILE}"
log "Database: ${DB_NAME}@${DB_HOST}:${DB_PORT}"

# Verify backup integrity
log "Verifying backup integrity..."
if [[ -f "${BACKUP_FILE}.sha256" ]]; then
    if sha256sum -c "${BACKUP_FILE}.sha256" > /dev/null 2>&1; then
        log "Checksum verification passed ✓"
    else
        error "Checksum verification failed! ✗ Backup may be corrupted."
    fi
else
    warn "No checksum file found. Skipping integrity check."
fi

# Verify the ACTUAL content, not the extension. Historically `--verify-only`
# printed "Backup verification completed successfully!" for any non-empty file
# (a text file named backup.zip passed with exit 0), so the flag could not be
# used as a gate. The format check below runs for both --verify-only and a real
# restore, before any destructive operation.
verify_backup_format() {
    local file="$1"
    local magic
    magic=$(od -An -tx1 -N4 "$file" 2>/dev/null | tr -d ' \n' | tr '[:upper:]' '[:lower:]')

    case "$magic" in
        1f8b*)
            if ! gzip -t "$file" >/dev/null 2>&1; then
                error "GZIP-архив повреждён (gzip -t не прошёл)."
            fi
            BACKUP_FORMAT='gzip'
            ;;
        28b52ffd*)
            if ! command -v zstd &> /dev/null; then
                error "zstd не найден: нельзя проверить сжатый архив."
            fi
            if ! zstd -t "$file" >/dev/null 2>&1; then
                error "Zstandard-архив повреждён."
            fi
            BACKUP_FORMAT='zstd'
            ;;
        8501*|8502*|8503*|8504*)
            if ! command -v gpg &> /dev/null; then
                error "gpg не найден: нельзя проверить зашифрованный архив."
            fi
            BACKUP_FORMAT='gpg'
            ;;
        504b0304*|504b0506*|504b0708*)
            if ! command -v unzip &> /dev/null; then
                error "unzip не найден: нельзя проверить структуру ZIP-архива."
            fi
            if ! unzip -tqq "$file" >/dev/null 2>&1; then
                error "ZIP-архив повреждён или неполон (unzip -t не прошёл)."
            fi
            BACKUP_FORMAT='zip'
            ;;
        *)
            # Only a real SQL dump is acceptable as a plain file.
            local bytes
            bytes=$(wc -c < "$file" | tr -d '[:space:]')
            if [[ "$bytes" -le 1024 ]] || ! grep -q 'CREATE TABLE' "$file"; then
                error "Файл не является резервной копией: нет подписи архива и нет структуры SQL-дампа (CREATE TABLE)."
            fi
            BACKUP_FORMAT='sql'
            ;;
    esac

    # Расширение обязано соответствовать содержимому: text file named .zip
    # must fail even when it happens to contain a SQL-looking string.
    case "$file" in
        *.enc)
            error "Зашифрованные копии .enc восстанавливаются из админки (ключ и HMAC проверяет приложение); этот скрипт их не поддерживает."
            ;;
        *.zip)
            [[ "$BACKUP_FORMAT" == 'zip' ]] || error "Файл с расширением .zip не является ZIP-архивом (определено: ${BACKUP_FORMAT})."
            ;;
        *.gz)
            [[ "$BACKUP_FORMAT" == 'gzip' ]] || error "Файл с расширением .gz не является gzip-архивом (определено: ${BACKUP_FORMAT})."
            ;;
        *.zst)
            [[ "$BACKUP_FORMAT" == 'zstd' ]] || error "Файл с расширением .zst не является zstd-архивом (определено: ${BACKUP_FORMAT})."
            ;;
        *.gpg)
            [[ "$BACKUP_FORMAT" == 'gpg' ]] || error "Файл с расширением .gpg не является GPG-архивом (определено: ${BACKUP_FORMAT})."
            ;;
    esac

    log "Content format verified: ${BACKUP_FORMAT}"
}

verify_backup_format "$BACKUP_FILE"

# Determine compression and decompress if needed
DECOMPRESSED_FILE=""
case "$BACKUP_FILE" in
    *.gz)
        if [[ "$DRY_RUN" == "true" ]] || [[ "$VERIFY_ONLY" == "true" ]]; then
            log "[DRY-RUN] Would decompress gzip backup"
        else
            log "Decompressing gzip backup..."
            DECOMPRESSED_FILE=$(mktemp)
            gunzip -c "$BACKUP_FILE" > "$DECOMPRESSED_FILE"
            BACKUP_FILE="$DECOMPRESSED_FILE"
        fi
        ;;
    *.zst)
        if ! command -v zstd &> /dev/null; then
            error "zstd not found. Cannot decompress backup."
        fi
        
        if [[ "$DRY_RUN" == "true" ]] || [[ "$VERIFY_ONLY" == "true" ]]; then
            log "[DRY-RUN] Would decompress zstd backup"
        else
            log "Decompressing zstd backup..."
            DECOMPRESSED_FILE=$(mktemp)
            zstd -d -c "$BACKUP_FILE" > "$DECOMPRESSED_FILE"
            BACKUP_FILE="$DECOMPRESSED_FILE"
        fi
        ;;
    *.gpg)
        if ! command -v gpg &> /dev/null; then
            error "gpg not found. Cannot decrypt backup."
        fi
        
        if [[ "$DRY_RUN" == "true" ]] || [[ "$VERIFY_ONLY" == "true" ]]; then
            log "[DRY-RUN] Would decrypt GPG backup"
        else
            log "Decrypting GPG backup..."
            DECOMPRESSED_FILE=$(mktemp)
            gpg --batch --yes -d "$BACKUP_FILE" > "$DECOMPRESSED_FILE"
            BACKUP_FILE="$DECOMPRESSED_FILE"
        fi
        ;;
esac

# If verify-only mode, exit after verification. The wording deliberately
# separates "format and integrity verified" from "restore executed and checked":
# --verify-only never connects to the database.
if [[ "$VERIFY_ONLY" == "true" ]]; then
    log "Backup verification completed successfully! (format and integrity only — no restore performed)"
    exit 0
fi

# Safety check - confirm restore
if [[ "$FORCE" != "true" ]]; then
    echo ""
    warn "WARNING: This will OVERWRITE the current database '${DB_NAME}'!"
    echo ""
    echo "Backup file: ${BACKUP_FILE}"
    echo "Target database: ${DB_NAME}@${DB_HOST}:${DB_PORT}"
    echo ""
    read -p "Are you sure you want to continue? Type 'YES' to confirm: " -r
    echo ""
    
    if [[ ! $REPLY =~ ^YES$ ]]; then
        log "Restore cancelled by user."
        exit 0
    fi
fi

# Create pre-restore backup
log "Creating pre-restore backup..."
PRE_RESTORE_BACKUP="${BACKUP_DIR}/pre_restore_$(date +%Y%m%d_%H%M%S).sql.gz"

if [[ "$DRY_RUN" == "true" ]]; then
    log "[DRY-RUN] Would create pre-restore backup: ${PRE_RESTORE_BACKUP}"
else
    # --triggers is explicit: the schema has one — the schema_version
    # immutability guard — and a rollback that loses it restores a database with
    # a weaker contract than the one it replaced.
    mysqldump -h "$DB_HOST" -P "$DB_PORT" -u "$DB_USER" -p"${DB_PASSWORD}" \
        --single-transaction --triggers "$DB_NAME" | gzip -9 > "$PRE_RESTORE_BACKUP"
    
    log "Pre-restore backup created: ${PRE_RESTORE_BACKUP}"
fi

# Perform restore. MySQL/MariaDB is the only supported engine (ТЗ §3), and the
# guard fails loudly rather than silently: a restore that quietly does nothing is
# worse than one that refuses to run.
if [[ "$DB_DRIVER" != "mysql" && "$DB_DRIVER" != "mariadb" ]]; then
    error "Unsupported database driver: ${DB_DRIVER}. Only mysql/mariadb is supported (ТЗ §3)."
fi

log "Starting database restore..."
log "Using MySQL restore method"

if ! command -v mysql &> /dev/null; then
    error "mysql client not found. Please install MySQL client tools."
fi

if [[ "$DRY_RUN" == "true" ]]; then
    log "[DRY-RUN] Would execute: mysql -h ${DB_HOST} -P ${DB_PORT} -u ${DB_USER} ${DB_NAME} < ${BACKUP_FILE}"
else
    # The dump already carries `DROP TABLE IF EXISTS` for every table — mysqldump
    # emits it by default — so the schema is replaced table by table and the
    # database itself is left alone. That is what makes the restore usable on
    # shared hosting, where the account normally cannot DROP or CREATE databases
    # and only has the one it was given. Foreign keys are switched off around the
    # load so that table order does not decide whether the restore succeeds.
    log "Restoring from backup into ${DB_NAME}..."
    {
        echo 'SET FOREIGN_KEY_CHECKS=0;'
        cat "$BACKUP_FILE"
        echo 'SET FOREIGN_KEY_CHECKS=1;'
    } | mysql -h "$DB_HOST" -P "$DB_PORT" -u "$DB_USER" -p"${DB_PASSWORD}" "$DB_NAME" \
        2>&1 | tee "${BACKUP_DIR}/restore_$(date +%Y%m%d_%H%M%S).log"

    if [[ ${PIPESTATUS[1]} -ne 0 ]]; then
        error "mysql restore failed"
    fi
fi

# Cleanup temporary decompressed file
if [[ -n "$DECOMPRESSED_FILE" ]] && [[ -f "$DECOMPRESSED_FILE" ]]; then
    rm -f "$DECOMPRESSED_FILE"
fi

# Post-restore verification
log "Running post-restore verification..."
# TABLE_COUNT is echoed in the summary below, so it has to exist even when the
# verification is skipped — under `set -u` an unset variable aborts the script
# *after* a successful restore, which is the worst possible moment to fail.
TABLE_COUNT=0

if [[ "$DRY_RUN" == "true" ]]; then
    log "[DRY-RUN] Would verify restored database"
else
    TABLE_COUNT=$(mysql -h "$DB_HOST" -P "$DB_PORT" -u "$DB_USER" -p"${DB_PASSWORD}" -N -e \
        "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '${DB_NAME}';")

    TABLE_COUNT=$(echo "$TABLE_COUNT" | tr -d '[:space:]')

    if [[ "$TABLE_COUNT" -gt 0 ]]; then
        log "Post-restore verification passed ✓ (${TABLE_COUNT} tables found)"
    else
        error "Post-restore verification failed! No tables found."
    fi
fi

log "Database restore completed successfully!"
echo ""
echo "Summary:"
echo "  Restored from: ${BACKUP_FILE}"
echo "  Pre-restore backup: ${PRE_RESTORE_BACKUP}"
echo "  Tables restored: ${TABLE_COUNT}"
echo ""
echo "To rollback, run:"
echo "  $0 ${PRE_RESTORE_BACKUP} --force"
echo ""

exit 0
