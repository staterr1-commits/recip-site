#!/usr/bin/env bash
# MacFood — safe database migration. Run by the owner, on the server, after deploy.sh.
# 1) backup  2) show the SQL  3) maintenance  4) migrate  5) verify  6) back up
# Never run against a database that has no fresh, verified backup.
set -euo pipefail
cd "${MACFOOD_BASE:-/var/www/macfood}/current"
DB=$(php artisan tinker --execute='echo config("database.connections.".config("database.default").".database");')
STAMP=$(date +%Y%m%d%H%M%S)
BKDIR="${BACKUP_DIR:-/var/backups/macfood}"; BK=$BKDIR/${DB}-${STAMP}.sql.gz
mkdir -p "$BKDIR" && chmod 700 "$BKDIR"

echo "1. Backup of ${DB} -> ${BK} (credentials from ~/.my.cnf, never on the command line)"
mariadb-dump ${MYSQL_DEFAULTS_FILE:+--defaults-extra-file="$MYSQL_DEFAULTS_FILE"} --single-transaction --routines --triggers --hex-blob "$DB" | gzip -9 > "$BK"
gunzip -t "$BK" && sha256sum "$BK" | tee "${BK}.sha256"

echo "2. Pending migrations and their SQL (review before continuing):"
php artisan migrate:status
php artisan migrate --pretend --force
read -r -p "Apply these migrations to ${DB}? Type the database name to confirm: " ok
[ "$ok" = "$DB" ] || { echo "Not confirmed: nothing changed."; exit 1; }

php artisan down --retry=60
trap 'php artisan up' EXIT
echo "3. Migrating (additive migrations only; checked by MigrationsAreAdditiveTest)"
php artisan migrate --force

echo "4. Verification"
php artisan migrate:status | tail -5
php artisan tinker --execute='
  echo "archive_recipes: ", DB::table("archive_recipes")->count(), PHP_EOL;
  echo "visible archive: ", App\Models\ArchiveRecipe::query()->visibleOnSite("web_page")->count(), PHP_EOL;
  echo "granted permissions: ", DB::table("publication_permissions")->where("status","granted")->count(), PHP_EOL;'
echo "Rollback, if needed: gunzip -c ${BK} | mariadb ${DB}   (restores the backup taken in step 1)"
