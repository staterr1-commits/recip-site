#!/usr/bin/env bash
# Packs the files changed after the release commit (listed in a file, one
# path per line, relative to macfood-laravel12/) into an overlay archive for
# build_release.sh. Only listed files; a missing file is an error.
#   make_overlay.sh <app_dir> <list_file> <out.tar.gz>
set -euo pipefail
APP="${1:?app dir}"; LIST="${2:?list}"; OUT="${3:?out}"
while read -r f; do [ -z "$f" ] && continue; test -f "$APP/$f" || { echo "missing: $f"; exit 1; }; done < "$LIST"
tar --sort=name --owner=0 --group=0 --numeric-owner --mtime='2026-01-01 00:00Z' -C "$APP" -czf "$OUT" -T "$LIST"
( cd "$APP" && grep -v '^$' "$LIST" | xargs sha256sum ) > "${OUT%.tar.gz}.MANIFEST"
sha256sum "$OUT"
