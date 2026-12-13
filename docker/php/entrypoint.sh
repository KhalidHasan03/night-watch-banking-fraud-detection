#!/bin/sh
set -e

echo "Waiting for database and applying migrations..."
attempt=0
until php artisan migrate --force; do
    attempt=$((attempt + 1))
    if [ "$attempt" -ge 30 ]; then
        echo "Database not ready after ${attempt} attempts." >&2
        exit 1
    fi
    sleep 1
done

exec "$@"
