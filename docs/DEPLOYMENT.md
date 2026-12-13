# Night Watch — Deployment Runbook (Phase 7.3)

Target: **single Linux host** running **Nginx + PHP 8.2 FPM + MySQL 8** behind HTTPS.
This is the documented primary stack (`../architecture/02-system-architecture.md`). Redis is
optional and not required. For the local multi-worker Docker stack used for stress testing see
`STRESS_TESTING.md`.

> Run these steps on a **staging** database first. The replay/stress commands below delete
> sessions (`--reset`) and must never touch the live grading database during the night.

## 1. Host requirements

- Ubuntu 22.04/24.04 (or equivalent), 2+ vCPU, 2 GB+ RAM.
- Packages: `nginx`, `php8.2-fpm`, `php8.2-cli`, `php8.2-mysql`, `php8.2-mbstring`,
  `php8.2-intl`, `php8.2-bcmath`, `php8.2-curl`, `php8.2-opcache`, `php8.2-xml`,
  `composer`, `mysql-server`, `certbot`, `curl`, `git`.
- Time sync enabled (`systemd-timesyncd`/`chrony`). Leases and gap deadlines use wall-clock ms.

## 2. Database

```sql
CREATE DATABASE night_watch CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;

CREATE USER 'nightwatch'@'127.0.0.1' IDENTIFIED BY 'strong-password';
GRANT SELECT, INSERT, UPDATE, DELETE ON night_watch.* TO 'nightwatch'@'127.0.0.1';

-- Migrations need DDL. Either grant temporarily to this user:
--   GRANT CREATE, ALTER, INDEX, DROP, REFERENCES ON night_watch.* TO 'nightwatch'@'127.0.0.1';
-- ...or run `php artisan migrate` with a privileged admin account.
```

Apply `deploy/mysql/nightwatch.cnf` (size `innodb_buffer_pool_size` to the box; `max_connections`
must stay above `pm.max_children` + headroom), then `systemctl restart mysql`.

## 3. Deploy code

```bash
sudo mkdir -p /var/www/nightwatch
sudo chown "$USER":www-data /var/www/nightwatch
git clone <repo> /var/www/nightwatch
cd /var/www/nightwatch

cp .env.production.example .env
# edit .env: APP_URL, DB_*, APP_KEY (below)
php artisan key:generate

composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader
php artisan migrate --force
php artisan optimize
```

## 4. Install service configs

| File | Install to |
| :--- | :--- |
| `deploy/php-fpm/nightwatch.pool.conf` | `/etc/php/8.2/fpm/pool.d/nightwatch.conf` |
| `deploy/php/99-nightwatch.ini` | `/etc/php/8.2/fpm/conf.d/99-nightwatch.ini` |
| `deploy/systemd/php8.2-fpm.service.d/override.conf` | `/etc/systemd/system/php8.2-fpm.service.d/override.conf` |
| `deploy/nginx/nightwatch.conf` | `/etc/nginx/sites-available/nightwatch.conf` |
| `deploy/mysql/nightwatch.cnf` | `/etc/mysql/mysql.conf.d/nightwatch.cnf` |

```bash
# only run the dedicated pool
sudo mv /etc/php/8.2/fpm/pool.d/www.conf /etc/php/8.2/fpm/pool.d/www.conf.disabled

sudo php-fpm8.2 -t
sudo systemctl daemon-reload
sudo systemctl restart php8.2-fpm

sudo ln -s /etc/nginx/sites-available/nightwatch.conf /etc/nginx/sites-enabled/nightwatch.conf
sudo rm -f /etc/nginx/sites-enabled/default
sudo nginx -t
sudo systemctl reload nginx
```

Permissions:

```bash
sudo chown -R www-data:www-data storage bootstrap/cache
sudo chmod -R ug+rwX storage bootstrap/cache
```

## 5. HTTPS (Let's Encrypt)

Edit `deploy/nginx/nightwatch.conf`: set `server_name`; the HTTP block already serves
`/.well-known/acme-challenge/` from `/var/www/certbot`.

```bash
sudo mkdir -p /var/www/certbot
sudo certbot certonly --webroot -w /var/www/certbot -d nightwatch.example.com
sudo systemctl reload nginx
```

Once TLS works, enable HSTS (uncomment the `Strict-Transport-Security` line) and verify
renewal: `sudo certbot renew --dry-run`.

## 6. Readiness

`GET /health` verifies MySQL with `SELECT 1` and must answer within **90 s** of start.

```bash
curl -fsS http://127.0.0.1/health          # {"status":"ok"}
curl -fsS https://nightwatch.example.com/health
```

## 7. Post-deploy validation (staging only)

Run against the deployed host from a machine that can reach it, using a **staging** DB:

```bash
php artisan night0:replay --base-url=https://nightwatch.example.com
php artisan stress:run rush          --base-url=https://nightwatch.example.com --reset
php artisan stress:run multi-night   --base-url=https://nightwatch.example.com --sessions=5 --count=30
php artisan stress:run ooo           --base-url=https://nightwatch.example.com
php artisan stress:run dropped-late  --base-url=https://nightwatch.example.com
php artisan stress:run coalesce      --base-url=https://nightwatch.example.com
php artisan stress:run mismatch      --base-url=https://nightwatch.example.com
php artisan stress:run lease-recovery --base-url=https://nightwatch.example.com
```

All must pass, including the Night 0 `[4,3]` wave and `ooo`/`coalesce` (these require the
multi-worker FPM pool — a single-worker `php artisan serve` cannot satisfy them). Every
`/decide` must return within the official **8 s**.

## 8. Updates & rollback

```bash
git pull
APP_DIR=/var/www/nightwatch PHP_FPM_SERVICE=php8.2-fpm ./deploy/deploy.sh
```

`deploy.sh` runs `composer install`, `artisan migrate`, `artisan optimize`, fixes permissions,
reloads FPM (required because `opcache.validate_timestamps=0`), then polls `/health` for 30 s.

Rollback: `git checkout <previous-tag>` + rerun `deploy.sh`. DB migrations are forward-only —
take a database snapshot before migrating.

## 9. 48-hour stability checklist

- `pm.max_requests = 500` recycles workers to bound memory drift; `Restart=always` restarts FPM.
- Log rotation for `/var/log/nginx/nightwatch.*.log` and `storage/logs/laravel.log`.
- Watch `/var/log/php8.2-fpm-slow.log`; any entry over a few seconds means a stuck gap wait.
- Confirm MySQL connections stay well under `max_connections` (expect ≤ `pm.max_children`).
- Disk headroom for logs; NTP/time-sync healthy.
- Health probe every 30 s; alert on non-`200`.

## 10. Sizing starting points (measure worker RSS before finalizing)

| Host | `pm.max_children` | `innodb_buffer_pool_size` |
| :--- | :--- | :--- |
| 2 vCPU / 2 GB | 12–16 | 512M |
| 4 vCPU / 8 GB | 40 | 2G |
| 8 vCPU / 16 GB | 64 | 6G |

`pm.max_children` must cover peak concurrent `/decide` requests including 1.5 s gap waits plus
multi-night overlap. The requirement is burst **~30 concurrent requests**; 40 leaves headroom.
