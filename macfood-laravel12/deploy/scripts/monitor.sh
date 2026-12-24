#!/usr/bin/env bash
# MacFood — basic monitoring, run every minute by macfood-monitor.timer.
# Checks: site health (DB, cache, storage), HTTP answer of the home page,
# server errors (5xx) in the nginx log, response time, TLS certificate
# expiry, disk use, memory, load, services. Every run appends one line to
# $STATE_DIR/metrics.log; an alert is sent when a check starts failing,
# again every hour while it keeps failing, and once when it recovers.
# Alerts: journal (logger) always; e-mail when ALERT_EMAIL is set and a
# local "sendmail" exists (e.g. msmtp-mta pointed at the same SMTP as the site).
# Settings: /etc/macfood/monitor.conf (DOMAIN, ALERT_EMAIL, thresholds).
set -uo pipefail
set -f   # no filename globbing: CONNECT may hold "*"
[ -f /etc/macfood/monitor.conf ] && . /etc/macfood/monitor.conf
DOMAIN="${DOMAIN:?set DOMAIN in /etc/macfood/monitor.conf}"
STATE_DIR="${STATE_DIR:-/var/lib/macfood-monitor}"
ACCESS_LOG="${ACCESS_LOG:-/var/log/nginx/access.log}"
DISK_PATHS="${DISK_PATHS:-/ /var}"
DISK_MAX="${DISK_MAX:-85}"; CERT_MIN_DAYS="${CERT_MIN_DAYS:-14}"; MAX_5XX="${MAX_5XX:-5}"; SLOW_MS="${SLOW_MS:-2000}"
SERVICES="${SERVICES:-nginx php8.3-fpm mariadb}"
read -r -a CONNECT <<<"${CONNECT:---resolve $DOMAIN:443:127.0.0.1}"     # check this server, not a cache in front
mkdir -p "$STATE_DIR"
declare -A FAILS=()

# Site health (database, cache, storage).
H=$(curl -s "${CONNECT[@]}" --max-time 10 -o "$STATE_DIR/health.json" -w '%{http_code} %{time_total}' "https://$DOMAIN/health")
read -r HCODE HTIME <<<"$H"
[ "$HCODE" = 200 ] && grep -q '"status":"ok"' "$STATE_DIR/health.json" || FAILS[health]="health $HCODE $(tr -d '\n' < "$STATE_DIR/health.json" 2>/dev/null | head -c 200)"

# Home page answers (401 = closed staging, still up) and is not slow.
HOME_AUTH=(); [ -n "${MONITOR_NETRC:-}" ] && HOME_AUTH=(--netrc-file "$MONITOR_NETRC")   # closed staging: check the real page, not the 401
R=$(curl -s "${CONNECT[@]}" "${HOME_AUTH[@]}" --max-time 15 -o /dev/null -w '%{http_code} %{time_total}' "https://$DOMAIN/")
read -r RCODE RTIME <<<"$R"
case "$RCODE" in 200|401) ;; *) FAILS[home]="home page HTTP $RCODE";; esac
RMS=$(awk -v t="$RTIME" 'BEGIN{printf "%d", t*1000}')
[ "$RMS" -le "$SLOW_MS" ] || FAILS[slow]="home page ${RMS} ms"

# Server errors in the last minute of the access log (combined format).
N5=0
if [ -r "$ACCESS_LOG" ]; then
  SINCE=$(LC_ALL=C date -d '-1 min' '+%d/%b/%Y:%H:%M')
  NOW=$(LC_ALL=C date '+%d/%b/%Y:%H:%M')
  N5=$(tail -n 20000 "$ACCESS_LOG" | grep -E "\[($SINCE|$NOW)" | awk '$9 ~ /^5/ {n++} END {print n+0}')
  [ "$N5" -le "$MAX_5XX" ] || FAILS[5xx]="$N5 server errors (5xx) in the last minute"
fi

# TLS certificate.
END=$(echo | openssl s_client -connect 127.0.0.1:443 -servername "$DOMAIN" 2>/dev/null | openssl x509 -noout -enddate 2>/dev/null | cut -d= -f2)
if [ -n "$END" ]; then
  DAYS=$(( ( $(date -d "$END" +%s) - $(date +%s) ) / 86400 ))
  [ "$DAYS" -ge "$CERT_MIN_DAYS" ] || FAILS[cert]="TLS certificate expires in $DAYS days"
else DAYS=-1; FAILS[cert]="TLS certificate not readable"; fi

# Disk, memory, load, services.
DISK=""
for p in $DISK_PATHS; do
  u=$(df -P "$p" | awk 'NR==2 {gsub("%","",$5); print $5}'); DISK="$DISK $p=$u%"
  [ "$u" -le "$DISK_MAX" ] || FAILS[disk_${p//\//_}]="disk $p at $u%"
done
MEM=$(free -m | awk '/^Mem:/ {printf "%d", ($3/$2)*100}')
LOAD=$(cut -d' ' -f1 /proc/loadavg)
HAS_SYSTEMD=0; [ -d /run/systemd/system ] && command -v systemctl >/dev/null && HAS_SYSTEMD=1
[ "$HAS_SYSTEMD" = 1 ] || SERVICES=""
for s in $SERVICES; do systemctl is-active --quiet "$s" || FAILS[svc_$s]="service $s is not running"; done
FAILED_UNITS=""; [ "$HAS_SYSTEMD" = 1 ] && FAILED_UNITS=$(systemctl list-units --failed --plain --no-legend 'macfood-*' 2>/dev/null | awk '{print $1}' | tr '\n' ' ')
[ -z "$FAILED_UNITS" ] || FAILS[units]="failed units: $FAILED_UNITS"

echo "$(date -u +%FT%TZ) health=$HCODE/${HTIME}s home=$RCODE/${RMS}ms 5xx_1m=$N5 cert_days=$DAYS disk=[$DISK ] mem=${MEM}% load=$LOAD fails=${#FAILS[@]}" >> "$STATE_DIR/metrics.log"

alert() {
  logger -t macfood-monitor -p user.err "$1"
  if [ -n "${ALERT_EMAIL:-}" ] && command -v sendmail >/dev/null; then
    printf 'To: %s\nSubject: [MacFood %s] %s\n\n%s\n\n%s\n' "$ALERT_EMAIL" "$DOMAIN" "$1" "$1" "$(tail -3 "$STATE_DIR/metrics.log")" | sendmail -t
  fi
}
for k in "${!FAILS[@]}"; do
  f="$STATE_DIR/fail_$k"
  if [ ! -f "$f" ] || [ $(( $(date +%s) - $(stat -c %Y "$f") )) -ge 3600 ]; then alert "PROBLEM: ${FAILS[$k]}"; touch "$f"; fi
done
set +f
for f in "$STATE_DIR"/fail_*; do
  [ -e "$f" ] || continue; k=${f##*/fail_}
  [ -n "${FAILS[$k]:-}" ] || { alert "RECOVERED: $k"; rm -f "$f"; }
done
[ "${#FAILS[@]}" -eq 0 ]
