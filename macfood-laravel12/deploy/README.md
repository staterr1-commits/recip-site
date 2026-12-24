# MacFood — розгортання staging і контрольований відкритий тест

Тут лише конфігурація й сценарії, без секретів. Паролі генеруються на
сервері й лежать у файлах, доступних тільки root.

## Що потрібно від власника

1. **Сервер:** Ubuntu 24.04 LTS, щонайменше 2 vCPU, 4 ГБ RAM і 20 ГБ диска,
   із публічною IPv4-адресою та SSH-доступом.
2. **Ім'я хоста** — субдомен вашого домену (наприклад,
   `staging.<ваш-домен>`). Потрібен DNS-запис `A` на IP сервера.
3. **Скринька для пошти:**
   - SMTP для повідомлень контактної форми (адреса, порт, логін — вводяться
     лише на сервері);
   - адреса, на яку надсилати повідомлення й тривоги моніторингу.
4. *(Необов'язково)* сховище для копій поза сервером (rsync через SSH) і
   публічний GPG-ключ, якщо потрібна зашифрована копія приватних даних.

## Порядок розгортання (≈1–2 год)

```bash
# 1. На сервері, від root: скопіювати теку deploy/ і реліз (.tar.gz + .sha256)
sudo ./deploy/scripts/server_setup.sh staging.<домен> <email-для-LetsEncrypt>
# 2. Заповнити /var/www/macfood/shared/.env за env/staging.env.example
#    (chmod 640, власник macfood:www-data; SITE_INDEXABLE=false)
# 3. Створити тестову базу з безпечної копії (без users/sessions/contact_messages)
sudo -u macfood /opt/macfood/deploy/scripts/restore_db.sh <backup>.sql.gz macfood_staging
# 4. Розгорнути реліз (перевірка SHA-256, composer --no-dev, кеші, health check, автовідкат)
sudo -u macfood MACFOOD_HEALTH_URL=https://staging.<домен>/health \
     MACFOOD_CURL_OPTS="--resolve staging.<домен>:443:127.0.0.1" \
     /opt/macfood/deploy/scripts/deploy.sh macfood-release-<id>.tar.gz
# 5. Міграції (копія → показ SQL → підтвердження → режим обслуговування)
sudo -u macfood /opt/macfood/deploy/scripts/migrate_safely.sh
# 6. Адміністратор (пароль вводиться приховано)
cd /var/www/macfood/current && sudo -u macfood php artisan macfood:admin-create <email>
# 7. Перевірка (45 пунктів)
NETRC=/root/.macfood-netrc /opt/macfood/deploy/scripts/post_deploy_check.sh https://staging.<домен>
```

## Що працює автоматично (systemd)

| Таймер | Що робить |
|---|---|
| `macfood-scheduler` | щохвилини `schedule:run`: повтор листів контактної форми (кожні 10 хв), очищення сесій (щогодини), видалення повідомлень старших за 90 днів (щодня) |
| `macfood-backup` | щодня о 03:17: копія БД без приватних даних, SHA-256, ротація 14 щоденних і 8 щотижневих, копія поза сервер (`BACKUP_REMOTE`) |
| `macfood-restore-verify` | щонеділі: відновлення найновішої копії в тимчасову БД і звірка кількості записів |
| `macfood-monitor` | щохвилини: `/health` (БД, кеш, диск), головна, помилки 5xx, сертифікат, диск, пам'ять, служби; тривога в журнал і на пошту (`ALERT_EMAIL`) |

## Контрольований відкритий тест (до 30 хв)

Умови перед відкриттям:
- `post_deploy_check.sh` проходить без FAIL;
- `backup_db.sh` і `restore_verify.sh` пройшли сьогодні;
- `SITE_INDEXABLE=false`;
- `macfood-monitor` активний.

```bash
sudo /opt/macfood/deploy/scripts/staging_access.sh open 30   # закриється саме через 30 хв
sudo /opt/macfood/deploy/scripts/staging_access.sh status
sudo /opt/macfood/deploy/scripts/staging_access.sh close      # негайно закрити
tail -f /var/lib/macfood-monitor/metrics.log                  # стан щохвилини
```

Таймер автоматичного закриття створюється **до** відкриття сайту.
Індексація лишається забороненою: `X-Robots-Tag: noindex`, meta robots і
`robots.txt` `Disallow: /`. Це не захист доступу, а лише вказівка
пошуковим системам.

**Ризики й відкат:**

| Ризик | Що робимо |
|---|---|
| Навантаження | Ліміти в nginx (10 запитів/с на IP, пошук — 2/с) і в застосунку (60 і 120 за хвилину); `pm.max_children=16`. Якщо стає повільно — `close`. |
| Спам у контактній формі | Пастка-поле, 5 відправлень за хвилину з IP. Листи йдуть лише власнику. |
| Помилка коду | `rollback.sh` повертає попередній реліз за секунди. |
| Пошкодження БД | `restore_db.sh <копія> macfood_staging --replace` |

## Збирання релізу (відтворюване)

```bash
deploy/scripts/make_overlay.sh macfood-laravel12 overlay.list overlay.tar.gz      # лише поки зміни не закомічено
deploy/scripts/build_release.sh <repo> eaf83b8d68cacd7f2fd4b606a2c67d66f8bdc7f0 out/ overlay.tar.gz
```

Скрипт бере точно вказаний коміт (`git archive`), накладає оверлей зі
списком SHA-256 і збирає frontend. Він вилучає тести, дампи, `.env`,
`storage` і `node_modules`, перевіряє, чи немає секретів, і пакує архів
детерміновано: два збирання дають однаковий SHA-256.
