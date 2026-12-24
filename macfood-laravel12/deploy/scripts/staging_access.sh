#!/usr/bin/env bash
# MacFood — open or close the staging site (run with sudo).
#   staging_access.sh status
#   staging_access.sh close                 password / IP filter (default)
#   staging_access.sh open <minutes>        public, max 30 minutes; closes
#                                           itself automatically (systemd timer)
# Opening never turns on indexing: SITE_INDEXABLE stays false, so every
# answer still carries X-Robots-Tag noindex and robots.txt disallows all.
set -euo pipefail
SNIP=/etc/nginx/snippets/macfood-access.conf
DIR=/etc/nginx/snippets
LOG=/var/log/macfood-access.log
cmd="${1:-status}"

state() { readlink -f "$SNIP" | grep -q open && echo OPEN || echo CLOSED; }
switch() { ln -sfn "$DIR/macfood-access-$1.conf" "$SNIP.new" && mv -Tf "$SNIP.new" "$SNIP"; nginx -t -q && systemctl reload nginx; }

case "$cmd" in
  status) echo "$(state)"; systemctl list-timers --no-pager macfood-access-close.timer 2>/dev/null | sed -n 2p || true ;;
  close)
    switch closed
    systemctl stop macfood-access-close.timer 2>/dev/null || true
    echo "$(date -u +%FT%TZ) CLOSED by ${SUDO_USER:-root}" >> "$LOG"; echo CLOSED ;;
  open)
    MIN="${2:?minutes}"; [ "$MIN" -ge 1 ] && [ "$MIN" -le 30 ] || { echo "minutes must be 1..30"; exit 1; }
    grep -q '^SITE_INDEXABLE=true' /var/www/macfood/shared/.env 2>/dev/null && { echo "Refused: SITE_INDEXABLE=true"; exit 1; }
    # The automatic close is set up BEFORE the site opens.
    systemctl stop macfood-access-close.timer 2>/dev/null || true
    systemd-run --unit=macfood-access-close --on-active="${MIN}min" --timer-property=AccuracySec=5s "$0" close >/dev/null
    switch open
    echo "$(date -u +%FT%TZ) OPEN for ${MIN} min by ${SUDO_USER:-root}" >> "$LOG"
    echo "OPEN until $(date -d "+${MIN} min" '+%H:%M:%S %Z') (closes automatically; close now: $0 close)" ;;
  *) echo "usage: $0 status|close|open <minutes>"; exit 1 ;;
esac
