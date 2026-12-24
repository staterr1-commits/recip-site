#!/usr/bin/env bash
# MacFood — atomic release deploy with health check and automatic rollback.
# Run on the server as the "macfood" user (sudo only for the FPM reload).
#   deploy.sh /path/to/macfood-release-<id>.tar.gz
# Layout: $BASE/{releases/<ts>,shared/{.env,storage},current -> releases/<ts>}
# Does NOT migrate the database: run migrate_safely.sh separately.
set -euo pipefail
ARCHIVE="${1:?release archive}"
BASE="${MACFOOD_BASE:-/var/www/macfood}"
FPM_RELOAD="${MACFOOD_FPM_RELOAD:-sudo systemctl reload php8.3-fpm}"
HEALTH_URL="${MACFOOD_HEALTH_URL:-}"      # e.g. https://staging.example.org/health (checked from this host)
read -r -a CURL_OPTS <<<"${MACFOOD_CURL_OPTS:-}"   # e.g. "--resolve host:443:127.0.0.1"
TS=$(date +%Y%m%d%H%M%S)
REL="$BASE/releases/$TS"

( cd "$(dirname "$ARCHIVE")" && sha256sum -c "$(basename "$ARCHIVE").sha256" )
test -f "$BASE/shared/.env" || { echo "Missing $BASE/shared/.env (fill env/staging.env.example first)"; exit 1; }
[ "$(stat -c %a "$BASE/shared/.env")" -le 640 ] || { echo "Refused: $BASE/shared/.env must be chmod 640 or stricter"; exit 1; }
mkdir -p "$REL" "$BASE/shared/storage"/{app/private,app/public,framework/{cache/data,sessions,views},logs}
tar -xzf "$ARCHIVE" -C "$REL"
ln -sfn "$BASE/shared/.env" "$REL/.env"
rm -rf "$REL/storage" && ln -sfn "$BASE/shared/storage" "$REL/storage"
chmod -R g+rwX,o-rwx "$BASE/shared/storage"

cd "$REL"
composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader --no-progress --quiet
php artisan optimize >/dev/null          # config, routes, views, events cached

# Refuse to go live with debug on, no key, wrong env or a placeholder URL.
php -r 'require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
  $u = (string) config("app.url");
  $bad = config("app.debug") || ! config("app.key") || config("app.env") !== "production" || ! str_starts_with($u, "https://") || str_contains($u, "example.org") || config("app.name") !== "MacFood";
  exit($bad ? 1 : 0);' \
  || { echo "Refused: need APP_ENV=production, APP_DEBUG=false, APP_KEY, APP_NAME=MacFood, APP_URL=https://<real host>"; rm -rf "$REL"; exit 1; }
if php artisan migrate:status 2>/dev/null | grep -q Pending; then
  echo "NOTE: pending migrations — run migrate_safely.sh (all migrations are additive)."
fi

# The release that is live now (none on the first deploy).
PREV=""
[ -L "$BASE/current" ] && PREV=$(readlink "$BASE/current")
ln -sfn "$REL" "$BASE/current.new" && mv -Tf "$BASE/current.new" "$BASE/current"
$FPM_RELOAD
sudo systemctl restart 'macfood-queue@*' 2>/dev/null || true

if [ -n "$HEALTH_URL" ]; then
  sleep 2
  if ! curl -fsS --max-time 10 "${CURL_OPTS[@]}" "$HEALTH_URL" | grep -q '"status":"ok"'; then
    echo "Health check FAILED after the switch."
    if [ -n "$PREV" ] && [ "$PREV" != "$REL" ] && [ -d "$PREV" ] && [ ! -L "$PREV" ]; then
      ln -sfn "$PREV" "$BASE/current.new" && mv -Tf "$BASE/current.new" "$BASE/current"; $FPM_RELOAD
      echo "Rolled back to $PREV"
    else
      echo "No earlier release to roll back to: $REL stays live, fix and deploy again."
    fi
    exit 1
  fi
  echo "Health check OK."
fi
echo "$TS" > "$REL/DEPLOYED_AT"
echo "Released $TS ($(grep ^commit= "$REL/RELEASE" 2>/dev/null))"
# Keep the last 5 releases.
ls -1dt "$BASE"/releases/* | tail -n +6 | xargs -r rm -rf
