#!/usr/bin/env bash
# MacFood — reproducible release archive from a Git commit.
#   build_release.sh <repo_dir> <git_ref> <out_dir> [overlay.tar.gz]
# 1. exports exactly <git_ref> (git archive: only tracked files of that
#    commit, nothing from the working tree, no .env, no storage contents);
# 2. optionally lays an overlay archive over it (files changed after the
#    commit, listed with SHA-256 in MANIFEST — used while those changes are
#    not committed yet);
# 3. builds the frontend (npm ci + vite build) inside the export;
# 4. drops what a server must not get (tests, dumps, node_modules, deploy/);
# 5. writes <name>.tar.gz, .sha256 and a manifest (commit, overlay, files).
# vendor/ is not shipped: deploy.sh runs composer install --no-dev on the server.
set -euo pipefail
REPO="${1:?repo dir}"; REF="${2:?git ref}"; OUT="${3:?out dir}"; OVERLAY="${4:-}"
APP_SUBDIR=macfood-laravel12
COMMIT=$(git -C "$REPO" rev-parse --verify "${REF}^{commit}")
WORK=$(mktemp -d); trap 'rm -rf "$WORK"' EXIT
mkdir -p "$OUT"

git -C "$REPO" archive --format=tar "$COMMIT" "$APP_SUBDIR" | tar -x -C "$WORK"
SRC="$WORK/$APP_SUBDIR"
OVERLAY_SHA=none
if [ -n "$OVERLAY" ]; then
  OVERLAY_SHA=$(sha256sum "$OVERLAY" | cut -d' ' -f1)
  tar -xzf "$OVERLAY" -C "$SRC"
fi

( cd "$SRC" && npm ci --no-audit --no-fund --loglevel=error && npm run build >/dev/null )
test -f "$SRC/public/build/manifest.json" || { echo "frontend build missing"; exit 1; }
( cd "$SRC" && composer validate --no-check-publish --quiet )

# Not for the server.
rm -rf "$SRC"/{node_modules,tests,deploy,docs,storage,tools,.github} "$SRC"/MACFOOD_*.md "$SRC"/public/hot "$SRC"/public/storage
find "$SRC" -maxdepth 1 \( -name '*.sql' -o -name '*.sql.gz' -o -name '*.zip' -o -name '*.sqlite' -o -name '.env*' -o -name 'phpunit*.xml' -o -name 'playwright*' -o -name 'lighthouserc*' \) -exec rm -rf {} +
rm -rf "$SRC"/database/data/attribution_evidence
find "$SRC"/bootstrap/cache -name '*.php' -delete 2>/dev/null || true

# Secret scan of what is shipped: refuse on anything that looks like a real
# key or password (placeholders such as <password> or empty values pass).
SECRET_RE='(sk-ant-[A-Za-z0-9_-]{20,}|-----BEGIN [A-Z ]*PRIVATE KEY-----|APP_KEY=base64:[A-Za-z0-9+/=]{20,}|(DB|MAIL|REDIS)_PASSWORD=[^[:space:]#<$"'"'"']{4,})'
if HITS=$(grep -rIlE "$SECRET_RE" "$SRC"); then
  echo "Refused: something that looks like a secret is in the release:"; echo "$HITS"; exit 1
fi

SHORT=${COMMIT:0:7}
NAME="macfood-release-${SHORT}$( [ "$OVERLAY_SHA" = none ] || echo "-o${OVERLAY_SHA:0:7}")"
{
  echo "commit=$COMMIT"
  echo "overlay_sha256=$OVERLAY_SHA"
  echo "php=$(php -r 'echo PHP_VERSION;') node=$(node -v) npm=$(npm -v)"
} > "$SRC/RELEASE"
( cd "$SRC" && find . -type f ! -name RELEASE.files -print0 | sort -z | xargs -0 sha256sum > RELEASE.files )

# Reproducible archive: fixed order, owner and times.
tar --sort=name --owner=0 --group=0 --numeric-owner --mtime='2026-01-01 00:00Z' -C "$SRC" -czf "$OUT/$NAME.tar.gz" .
( cd "$OUT" && sha256sum "$NAME.tar.gz" > "$NAME.tar.gz.sha256" )
{ cat "$SRC/RELEASE"; echo "built_at=$(date -u +%Y-%m-%dT%H:%M:%SZ)"; } > "$OUT/$NAME.RELEASE"
echo "$OUT/$NAME.tar.gz"
cat "$OUT/$NAME.tar.gz.sha256"
