#!/usr/bin/env bash
# MacFood — database backup with rotation, SHA-256 and an off-site copy.
# Scheduled daily by systemd (macfood-backup.timer). Credentials come from
# the option file of the backup user (~/.my.cnf, chmod 600), never from the
# command line or this script.
#
# The regular backup holds the whole schema and all catalogue data, but NO
# private data: the rows of users, sessions, password resets, cache, queue
# and contact messages are left out (their tables are created empty).
# Private rows are saved only when BACKUP_PRIVATE_GPG_RECIPIENT is set,
# encrypted to that public key, in a separate file.
#
# Settings (environment or /etc/macfood/backup.conf):
#   DB_NAME             database (default macfood_staging)
#   BACKUP_DIR          default /var/backups/macfood
#   KEEP_DAILY          default 14     KEEP_WEEKLY  default 8 (Sundays)
#   BACKUP_REMOTE       rsync target for the off-site copy, e.g.
#                       backup@other-host:/srv/macfood-backups/ (ssh key auth)
#   BACKUP_PRIVATE_GPG_RECIPIENT   key id for the encrypted private part
set -euo pipefail
[ -f /etc/macfood/backup.conf ] && . /etc/macfood/backup.conf
DB_NAME="${DB_NAME:-macfood_staging}"
BACKUP_DIR="${BACKUP_DIR:-/var/backups/macfood}"
KEEP_DAILY="${KEEP_DAILY:-14}"; KEEP_WEEKLY="${KEEP_WEEKLY:-8}"
MYSQL_OPTS=(${MYSQL_DEFAULTS_FILE:+--defaults-extra-file="$MYSQL_DEFAULTS_FILE"})
PRIVATE_TABLES=(users sessions password_reset_tokens cache cache_locks jobs job_batches failed_jobs contact_messages personal_access_tokens)

umask 077
mkdir -p "$BACKUP_DIR"/{daily,weekly}
STAMP=$(date -u +%Y%m%dT%H%M%SZ)
OUT="$BACKUP_DIR/daily/${DB_NAME}-${STAMP}.sql.gz"
TMP="$OUT.part"

IGNORE=()
EXISTING=$(mariadb "${MYSQL_OPTS[@]}" -N -e "SELECT table_name FROM information_schema.tables WHERE table_schema='${DB_NAME}'")
for t in "${PRIVATE_TABLES[@]}"; do grep -qx "$t" <<<"$EXISTING" && IGNORE+=(--ignore-table="${DB_NAME}.${t}"); done

{
  # 1) schema of every table (private ones included, empty)
  mariadb-dump "${MYSQL_OPTS[@]}" --single-transaction --no-data --routines --triggers --skip-comments "$DB_NAME"
  # 2) data of every table except the private ones
  mariadb-dump "${MYSQL_OPTS[@]}" --single-transaction --no-create-info --skip-triggers --hex-blob --skip-comments "${IGNORE[@]}" "$DB_NAME"
} | gzip -6 > "$TMP"
gunzip -t "$TMP"
# Never let a private table's rows slip in.
for t in "${PRIVATE_TABLES[@]}"; do
  if gunzip -c "$TMP" | grep -q "^INSERT INTO \`$t\`"; then echo "Refused: rows of $t in the backup"; rm -f "$TMP"; exit 1; fi
done
mv "$TMP" "$OUT"
( cd "$(dirname "$OUT")" && sha256sum "$(basename "$OUT")" > "$(basename "$OUT").sha256" )

# Row counts for the restore check (restore_verify.sh compares them).
mariadb "${MYSQL_OPTS[@]}" -N -e "SELECT 'archive_recipes', COUNT(*) FROM \`${DB_NAME}\`.archive_recipes UNION ALL SELECT 'recipes', COUNT(*) FROM \`${DB_NAME}\`.recipes UNION ALL SELECT 'publication_permissions', COUNT(*) FROM \`${DB_NAME}\`.publication_permissions UNION ALL SELECT 'migrations', COUNT(*) FROM \`${DB_NAME}\`.migrations" > "$OUT.counts"

# Optional encrypted private part.
if [ -n "${BACKUP_PRIVATE_GPG_RECIPIENT:-}" ]; then
  PRIV=()
  for t in "${PRIVATE_TABLES[@]}"; do case "$t" in sessions|cache|cache_locks|jobs|job_batches|failed_jobs) ;; *) grep -qx "$t" <<<"$EXISTING" && PRIV+=("$t");; esac; done
  mariadb-dump "${MYSQL_OPTS[@]}" --single-transaction --no-create-info --skip-comments "$DB_NAME" "${PRIV[@]}" \
    | gzip -6 | gpg --batch --yes --trust-model always --encrypt -r "$BACKUP_PRIVATE_GPG_RECIPIENT" -o "${OUT%.sql.gz}.private.sql.gz.gpg"
  ( cd "$(dirname "$OUT")" && sha256sum "$(basename "${OUT%.sql.gz}").private.sql.gz.gpg" >> "$(basename "$OUT").sha256" )
fi

# Weekly copy on Sundays.
[ "$(date -u +%u)" = 7 ] && cp -p "$OUT" "$OUT.sha256" "$OUT.counts" "$BACKUP_DIR/weekly/"
# Rotation (whole sets: dump + .sha256 + .counts).
ls -1t "$BACKUP_DIR"/daily/*.sql.gz 2>/dev/null | tail -n +$((KEEP_DAILY + 1)) | while read -r f; do rm -f "$f" "$f.sha256" "$f.counts" "${f%.sql.gz}.private.sql.gz.gpg"; done
ls -1t "$BACKUP_DIR"/weekly/*.sql.gz 2>/dev/null | tail -n +$((KEEP_WEEKLY + 1)) | while read -r f; do rm -f "$f" "$f.sha256" "$f.counts"; done

# Off-site copy.
if [ -n "${BACKUP_REMOTE:-}" ]; then
  rsync -a --chmod=F600,D700 "$BACKUP_DIR"/ "$BACKUP_REMOTE"
fi
echo "backup ok: $OUT ($(du -h "$OUT" | cut -f1)) $(cut -d' ' -f1 "$OUT.sha256" | head -1)"
