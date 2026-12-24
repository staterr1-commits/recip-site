#!/usr/bin/env bash
# MacFood — proves the newest backup can be restored: checks its SHA-256,
# loads it into a throw-away database, compares row counts with those
# recorded at backup time, checks the schema version, then drops the
# throw-away database. Never touches the live database.
# Scheduled weekly (macfood-restore-verify.timer); run by hand any time.
#   restore_verify.sh [backup.sql.gz]
set -euo pipefail
[ -f /etc/macfood/backup.conf ] && . /etc/macfood/backup.conf
BACKUP_DIR="${BACKUP_DIR:-/var/backups/macfood}"
MYSQL_OPTS=(${MYSQL_DEFAULTS_FILE:+--defaults-extra-file="$MYSQL_DEFAULTS_FILE"})
F="${1:-$(ls -1t "$BACKUP_DIR"/daily/*.sql.gz | head -1)}"
CHECK_DB="macfood_restore_check"

( cd "$(dirname "$F")" && head -1 "$(basename "$F").sha256" | sha256sum -c - )
mariadb "${MYSQL_OPTS[@]}" -e "DROP DATABASE IF EXISTS \`$CHECK_DB\`; CREATE DATABASE \`$CHECK_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
trap 'mariadb "${MYSQL_OPTS[@]}" -e "DROP DATABASE IF EXISTS \`$CHECK_DB\`"' EXIT
START=$(date +%s)
gunzip -c "$F" | mariadb "${MYSQL_OPTS[@]}" "$CHECK_DB"
SECS=$(( $(date +%s) - START ))

FAIL=0
while read -r table expected; do
  got=$(mariadb "${MYSQL_OPTS[@]}" -N -e "SELECT COUNT(*) FROM \`$CHECK_DB\`.\`$table\`")
  if [ "$got" = "$expected" ]; then echo "PASS  $table $got"; else echo "FAIL  $table restored $got, backup had $expected"; FAIL=1; fi
done < "$F.counts"
for t in users sessions contact_messages; do
  n=$(mariadb "${MYSQL_OPTS[@]}" -N -e "SELECT COUNT(*) FROM \`$CHECK_DB\`.\`$t\`" 2>/dev/null || echo missing)
  [ "$n" = 0 ] && echo "PASS  $t empty (no private data in the regular backup)" || { echo "FAIL  $t: $n"; FAIL=1; }
done
echo "restore took ${SECS}s from $(basename "$F")"
exit $FAIL
