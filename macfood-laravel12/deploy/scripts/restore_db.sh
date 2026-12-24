#!/usr/bin/env bash
# MacFood — load a backup (backup_db.sh format) into a database.
# Used to create the staging database from a safe copy, and for disaster
# recovery. Refuses a database that already holds tables unless --replace.
#   restore_db.sh <backup.sql.gz> <database> [--replace]
set -euo pipefail
F="${1:?backup}"; DB="${2:?database}"; MODE="${3:-}"
MYSQL_OPTS=(${MYSQL_DEFAULTS_FILE:+--defaults-extra-file="$MYSQL_DEFAULTS_FILE"})
( cd "$(dirname "$F")" && head -1 "$(basename "$F").sha256" | sha256sum -c - )
N=$(mariadb "${MYSQL_OPTS[@]}" -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB'")
if [ "$N" != 0 ] && [ "$MODE" != --replace ]; then echo "Refused: $DB has $N tables (use --replace after a fresh backup)"; exit 1; fi
if [ "$MODE" = --replace ]; then
  read -r -p "Replace ALL data of $DB? Type the database name: " ok; [ "$ok" = "$DB" ] || exit 1
  mariadb "${MYSQL_OPTS[@]}" -e "DROP DATABASE \`$DB\`; CREATE DATABASE \`$DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
fi
mariadb "${MYSQL_OPTS[@]}" -e "CREATE DATABASE IF NOT EXISTS \`$DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
gunzip -c "$F" | mariadb "${MYSQL_OPTS[@]}" "$DB"
[ -f "$F.counts" ] && while read -r t n; do echo "$t: $(mariadb "${MYSQL_OPTS[@]}" -N -e "SELECT COUNT(*) FROM \`$DB\`.\`$t\`") (backup: $n)"; done < "$F.counts"
echo "Restored into $DB. Create the administrator: php artisan macfood:admin-create <email>"
