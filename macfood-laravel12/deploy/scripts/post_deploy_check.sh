#!/usr/bin/env bash
# MacFood — checks after a deploy, from any machine.
#   post_deploy_check.sh https://staging.example.org
# Staging (closed): give the staging login in a netrc file, never on the
# command line:  NETRC=/root/.macfood-netrc post_deploy_check.sh https://…
#   (file: "machine staging.example.org login kozak password …", chmod 600)
# EXPECT_INDEXABLE=0 (default, staging) or 1 (only after the owner's decision).
# CURL_EXTRA: extra curl options (e.g. --resolve host:443:127.0.0.1 --cacert …).
set -uo pipefail
U="${1:?base url}"; FAIL=0; HOST=$(echo "$U" | sed -E 's#^https?://([^/:]+).*#\1#')
EXPECT_INDEXABLE="${EXPECT_INDEXABLE:-0}"
read -r -a X <<<"${CURL_EXTRA:-}"
A=(); [ -n "${NETRC:-}" ] && A=(--netrc-file "$NETRC")
ok()   { printf 'PASS  %s\n' "$1"; }
bad()  { printf 'FAIL  %s\n' "$1"; FAIL=1; }
c()    { curl -s "${X[@]}" "${A[@]}" "$@"; }
code() { c -o /dev/null -w '%{http_code}' "$@"; }

[ "$(curl -s "${X[@]}" -o /dev/null -w '%{http_code}' "${U/https:/http:}/")" = 301 ] && ok "HTTP redirects to HTTPS" || bad "HTTP -> HTTPS redirect"
if [ -n "${NETRC:-}" ]; then
  [ "$(curl -s "${X[@]}" -o /dev/null -w '%{http_code}' "$U/")" = 401 ] && ok "closed staging asks for the password" || bad "staging is NOT closed (no 401 without login)"
fi
for p in / /categories /cuisines /historical-recipes /historical-recipes/browse /historical-recipes/cuisines "/search?q=cake" /about /privacy-policy /terms /contact /robots.txt /sitemap.xml /sitemap-pages.xml /sitemap-archive-1.xml; do
  r=$(c -o /dev/null -w '%{http_code} %{time_total}' "$U$p"); set -- $r
  [ "$1" = 200 ] && ok "GET $p 200 (${2}s)" || bad "GET $p -> $1"
done
[ "$(code "$U/this-page-does-not-exist")" = 404 ] && ok "unknown page 404" || bad "unknown page not 404"
[ "$(code "$U/admin")" = 302 ] && ok "admin redirects to login" || bad "admin does not redirect to login"
for p in /.env /.git/config /composer.json /storage/logs/laravel.log /vendor/autoload.php /index.php.bak /phpinfo.php; do
  cc=$(code "$U$p"); [ "$cc" = 404 ] || [ "$cc" = 403 ] && ok "$p not served ($cc)" || bad "$p -> $cc"
done
[ "$(code "$U/index.php/about")" = 301 ] && ok "/index.php/about redirects" || bad "/index.php/... duplicate"

# Foreign Host header: refused by nginx (default server) or the app.
fh=$(curl -s "${X[@]}" "${A[@]}" -o /dev/null -w '%{http_code}' -H 'Host: evil.example' "${U/https:/http:}/" 2>/dev/null); [ "$fh" = 000 ] || [ "$fh" = 400 ] || [ "$fh" = 444 ] && ok "foreign Host refused ($fh)" || bad "foreign Host answered $fh"
CAN=$(c "$U/about" | grep -o '<link rel="canonical" href="[^"]*">')
[ "$CAN" = "<link rel=\"canonical\" href=\"https://$HOST/about\">" ] && ok "canonical uses the site's own https URL" || bad "canonical: $CAN"
c "$U/sitemap.xml" | grep -o '<loc>[^<]*' | grep -qv "<loc>https://$HOST/" && bad "sitemap has foreign or http URLs" || ok "sitemap URLs are https://$HOST/…"

H=$(c -I "$U/")
for h in content-security-policy strict-transport-security x-content-type-options x-frame-options referrer-policy permissions-policy; do
  echo "$H" | grep -qi "^$h:" && ok "header $h" || bad "header $h missing"
done
echo "$H" | grep -qi '^x-powered-by:' && bad "X-Powered-By disclosed" || ok "no X-Powered-By"
echo "$H" | grep -qi '^server: .*[0-9]' && bad "server version disclosed" || ok "no server version"
c -H 'Accept-Encoding: gzip' -I "$U/" | grep -qi '^content-encoding: \(gzip\|br\)' && ok "compression" || bad "no compression"
AS=$(c "$U/" | grep -o '/build/assets/[^"]*\.css' | head -1)
[ -n "$AS" ] && c -I "$U$AS" | grep -qi 'cache-control: .*immutable' && ok "static assets cached (immutable)" || bad "static cache headers"
c "$U/sitemap.xml" | xmllint --noout - 2>/dev/null && ok "sitemap.xml is valid XML" || bad "sitemap.xml invalid"
c -I "$U/search?q=x" | grep -qi '^cache-control:.*no-store\|^cache-control:.*private\|^cache-control:.*no-cache' && ok "dynamic pages not publicly cached" || bad "dynamic page cache headers"

if [ "$EXPECT_INDEXABLE" = 1 ]; then
  c "$U/robots.txt" | grep -q '^Sitemap: ' && ok "robots.txt names the sitemap" || bad "robots.txt sitemap line"
  c "$U/" | grep -qi 'name="robots" content="noindex' && bad "home page is noindex" || ok "home page indexable"
else
  c "$U/robots.txt" | grep -qx 'Disallow: /' && ok "robots.txt disallows everything (staging)" || bad "robots.txt allows crawling"
  echo "$H" | grep -qi '^x-robots-tag: noindex' && ok "X-Robots-Tag noindex (staging)" || bad "no X-Robots-Tag noindex"
  c "$U/" | grep -q 'name="robots" content="noindex,nofollow"' && ok "meta robots noindex (staging)" || bad "home page indexable on staging"
fi
exit $FAIL
