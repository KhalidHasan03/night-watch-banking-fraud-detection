#!/usr/bin/env bash
#
# Night Watch deploy / reload for a single Nginx + PHP-FPM host.
#
# Usage:
#   APP_DIR=/var/www/nightwatch \
#   PHP_FPM_SERVICE=php8.2-fpm \
#   HEALTH_URL=http://127.0.0.1/health \
#   ./deploy/deploy.sh
#
# Run outside the active night window. OPcache has validate_timestamps=0, so a
# PHP-FPM reload is mandatory for new code and warm caches to take effect.
set -euo pipefail

APP_DIR="${APP_DIR:-/var/www/nightwatch}"
PHP_FPM_SERVICE="${PHP_FPM_SERVICE:-php8.2-fpm}"
PHP_BIN="${PHP_BIN:-php}"
HEALTH_URL="${HEALTH_URL:-http://127.0.0.1/health}"
WEB_USER="${WEB_USER:-www-data}"

cd "$APP_DIR"

echo "==> composer install (production)"
composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader

echo "==> migrate"
"$PHP_BIN" artisan migrate --force

echo "==> warm caches (config/routes/views/events)"
"$PHP_BIN" artisan optimize

echo "==> permissions"
chown -R "$WEB_USER:$WEB_USER" storage bootstrap/cache
chmod -R ug+rwX storage bootstrap/cache

echo "==> reload PHP-FPM (picks up new code under OPcache)"
systemctl reload "$PHP_FPM_SERVICE"

echo "==> readiness probe: $HEALTH_URL"
for attempt in $(seq 1 30); do
  if curl -fsS --max-time 3 "$HEALTH_URL" >/dev/null; then
    echo "OK after ${attempt}s"
    exit 0
  fi
  sleep 1
done

echo "ERROR: readiness probe did not pass within 30s" >&2
exit 1
