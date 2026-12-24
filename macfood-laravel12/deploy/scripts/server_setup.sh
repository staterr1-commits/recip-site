#!/usr/bin/env bash
# MacFood — one-time setup of a fresh Ubuntu 24.04 server for STAGING.
# Run as root:  server_setup.sh <domain> <admin-email-for-letsencrypt>
# Installs nginx, PHP 8.3-FPM, MariaDB 10.11, Composer, Node 20, certbot;
# creates the users macfood (app) and macfood-backup, the database
# macfood_staging with its accounts (the app account may also change the
# schema, so migrate_safely.sh works with the cached config; on production
# use a separate migration account), the directory layout, the
# nginx site (closed by password), TLS, the firewall and the systemd timers.
# Passwords are generated here and written only to root-only files on the
# server (never printed in full, never sent anywhere).
set -euo pipefail
DOMAIN="${1:?domain, e.g. staging.example.org}"; LE_EMAIL="${2:?email for LetsEncrypt notices}"
BASE=/var/www/macfood
HERE=$(cd "$(dirname "$0")/.." && pwd)        # the deploy/ folder
export DEBIAN_FRONTEND=noninteractive

apt-get update -q
apt-get install -y -q nginx mariadb-server certbot python3-certbot-nginx apache2-utils ufw unattended-upgrades \
  php8.3-fpm php8.3-cli php8.3-mysql php8.3-mbstring php8.3-xml php8.3-curl php8.3-intl php8.3-zip php8.3-gd php8.3-bcmath php8.3-opcache \
  composer nodejs npm git unzip gzip rsync msmtp-mta libxml2-utils gnupg
systemctl enable --now nginx php8.3-fpm mariadb

id macfood >/dev/null 2>&1 || useradd --system --create-home --home-dir /home/macfood --shell /bin/bash --groups www-data macfood
id macfood-backup >/dev/null 2>&1 || useradd --system --create-home --home-dir /home/macfood-backup --shell /usr/sbin/nologin macfood-backup
mkdir -p "$BASE"/{releases,shared/storage} /var/www/letsencrypt /var/log/php /etc/macfood /var/backups/macfood /var/lib/macfood-monitor /opt/macfood
chown -R macfood:www-data "$BASE"; chmod 750 "$BASE"
chown macfood-backup: /var/backups/macfood; chmod 700 /var/backups/macfood
chown www-data: /var/log/php
cp -r "$HERE" /opt/macfood/ && chmod -R go-w /opt/macfood

# Database and accounts (passwords: random, root-only files).
rand() { tr -dc 'A-Za-z0-9' < /dev/urandom | head -c 32; }
if [ ! -f /etc/macfood/db.secrets ]; then
  APP_PW=$(rand); BK_PW=$(rand); MIG_PW=$(rand)
  mariadb <<SQL
CREATE DATABASE IF NOT EXISTS macfood_staging CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'macfood_app'@'localhost' IDENTIFIED BY '$APP_PW';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP, REFERENCES, LOCK TABLES ON macfood_staging.* TO 'macfood_app'@'localhost';
CREATE USER IF NOT EXISTS 'macfood_migrate'@'localhost' IDENTIFIED BY '$MIG_PW';
GRANT ALL PRIVILEGES ON macfood_staging.* TO 'macfood_migrate'@'localhost';
CREATE USER IF NOT EXISTS 'macfood_backup'@'localhost' IDENTIFIED BY '$BK_PW';
GRANT SELECT, SHOW VIEW, TRIGGER, LOCK TABLES, EVENT ON macfood_staging.* TO 'macfood_backup'@'localhost';
GRANT ALL PRIVILEGES ON macfood_restore_check.* TO 'macfood_backup'@'localhost';
GRANT SELECT ON information_schema.* TO 'macfood_backup'@'localhost';
FLUSH PRIVILEGES;
SQL
  umask 077
  printf 'APP_DB_PASSWORD=%s\nMIGRATE_DB_PASSWORD=%s\n' "$APP_PW" "$MIG_PW" > /etc/macfood/db.secrets
  printf '[client]\nuser=macfood_backup\npassword=%s\n' "$BK_PW" > /etc/macfood/backup.my.cnf
  chown macfood-backup: /etc/macfood/backup.my.cnf; chmod 600 /etc/macfood/backup.my.cnf
  printf '[client]\nuser=macfood_migrate\npassword=%s\n' "$MIG_PW" > /home/macfood/.my.cnf
  chown macfood: /home/macfood/.my.cnf; chmod 600 /home/macfood/.my.cnf
  umask 022
fi
mariadb -e "SET GLOBAL innodb_buffer_pool_size = 1073741824" || true
printf '[mysqld]\ninnodb_buffer_pool_size = 1G\nbind-address = 127.0.0.1\n' > /etc/mysql/mariadb.conf.d/60-macfood.cnf

# PHP-FPM pool.
cp /opt/macfood/deploy/php/macfood-fpm.conf /etc/php/8.3/fpm/pool.d/macfood.conf
systemctl reload php8.3-fpm

# nginx: site + closed access (password for the owner, generated).
cp /opt/macfood/deploy/nginx/macfood-tls.conf /opt/macfood/deploy/nginx/macfood-access-closed.conf /opt/macfood/deploy/nginx/macfood-access-open.conf /etc/nginx/snippets/
ln -sfn /etc/nginx/snippets/macfood-access-closed.conf /etc/nginx/snippets/macfood-access.conf
if [ ! -f /etc/nginx/macfood-staging.htpasswd ]; then
  STAGE_PW=$(rand | head -c 20)
  htpasswd -bcB /etc/nginx/macfood-staging.htpasswd kozak "$STAGE_PW" >/dev/null
  chown root:www-data /etc/nginx/macfood-staging.htpasswd; chmod 640 /etc/nginx/macfood-staging.htpasswd
  umask 077; printf 'user=kozak\npassword=%s\n' "$STAGE_PW" > /root/macfood-staging-access.txt; umask 022
fi
rm -f /etc/nginx/sites-enabled/default

# TLS first with a temporary HTTP-only site, then the full site.
cat > /etc/nginx/sites-available/macfood-acme.conf <<NGX
server { listen 80; server_name $DOMAIN; location ^~ /.well-known/acme-challenge/ { root /var/www/letsencrypt; } location / { return 404; } }
NGX
ln -sfn /etc/nginx/sites-available/macfood-acme.conf /etc/nginx/sites-enabled/macfood.conf
nginx -t && systemctl reload nginx
[ -d "/etc/letsencrypt/live/$DOMAIN" ] || certbot certonly --webroot -w /var/www/letsencrypt -d "$DOMAIN" --email "$LE_EMAIL" --agree-tos --non-interactive
sed -e "s#__DOMAIN__#$DOMAIN#g" -e "s#__BASE__#$BASE#g" /opt/macfood/deploy/nginx/macfood.conf > /etc/nginx/sites-available/macfood.conf
ln -sfn /etc/nginx/sites-available/macfood.conf /etc/nginx/sites-enabled/macfood.conf
nginx -t && systemctl reload nginx
# Renewal reloads nginx.
printf '#!/bin/sh\nsystemctl reload nginx\n' > /etc/letsencrypt/renewal-hooks/deploy/reload-nginx.sh; chmod +x /etc/letsencrypt/renewal-hooks/deploy/reload-nginx.sh

# Firewall: SSH, HTTP, HTTPS only.
ufw allow OpenSSH; ufw allow 'Nginx Full'; ufw --force enable

# Monitoring, backups, scheduler.
[ -f /etc/macfood/monitor.conf ] || printf 'DOMAIN=%s\nALERT_EMAIL=\n' "$DOMAIN" > /etc/macfood/monitor.conf
[ -f /etc/macfood/backup.conf ] || printf 'DB_NAME=macfood_staging\nBACKUP_REMOTE=\nBACKUP_PRIVATE_GPG_RECIPIENT=\n' > /etc/macfood/backup.conf
chmod 644 /etc/macfood/monitor.conf /etc/macfood/backup.conf
chown macfood-backup: /var/lib/macfood-monitor 2>/dev/null || true
usermod -aG adm root 2>/dev/null || true
cp /opt/macfood/deploy/systemd/*.service /opt/macfood/deploy/systemd/*.timer /etc/systemd/system/
systemctl daemon-reload
systemctl enable --now macfood-scheduler.timer macfood-backup.timer macfood-restore-verify.timer macfood-monitor.timer
# macfood may reload FPM after a deploy, nothing else.
echo 'macfood ALL=(root) NOPASSWD: /usr/bin/systemctl reload php8.3-fpm' > /etc/sudoers.d/macfood; chmod 440 /etc/sudoers.d/macfood

echo
echo "Server ready for $DOMAIN."
echo "Next: fill $BASE/shared/.env from /opt/macfood/deploy/env/staging.env.example"
echo "      (DB password: /etc/macfood/db.secrets; staging login: /root/macfood-staging-access.txt),"
echo "      load the staging database (restore_db.sh), then deploy.sh <release>."
