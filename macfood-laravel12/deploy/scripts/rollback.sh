#!/usr/bin/env bash
# MacFood — switch "current" back to the previous release (code only; the
# database is restored, if ever needed, with restore_db.sh).
#   rollback.sh [release_dir]
set -euo pipefail
BASE="${MACFOOD_BASE:-/var/www/macfood}"
FPM_RELOAD="${MACFOOD_FPM_RELOAD:-sudo systemctl reload php8.3-fpm}"
CUR=$(readlink -f "$BASE/current")
TARGET="${1:-$(ls -1dt "$BASE"/releases/* | grep -vx "$CUR" | head -1)}"
test -d "$TARGET" || { echo "No previous release"; exit 1; }
ln -sfn "$TARGET" "$BASE/current.new" && mv -Tf "$BASE/current.new" "$BASE/current"
$FPM_RELOAD
echo "current -> $TARGET (was $CUR)"
