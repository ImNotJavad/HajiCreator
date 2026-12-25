#!/usr/bin/env sh
set -eu

cd /var/www/html

# Ensure writable Laravel storage & cache directories exist on fresh volumes
mkdir -p \
    storage/app/public \
    storage/app/private \
    storage/app/bundles \
    storage/framework/cache/data \
    storage/framework/sessions \
    storage/framework/views \
    storage/logs \
    bootstrap/cache

# Sync freshly built public assets (Vite build, index.php, etc.) into the shared Nginx public volume
# Remove stale Vite bundles first so old hashed chunks don't accumulate across upgrades
if [ -d /opt/hajibot-public ]; then
    rm -rf /var/www/html/public/build
    cp -a /opt/hajibot-public/. /var/www/html/public/
fi

# Ensure public/storage symlink points to storage/app/public
if [ ! -L /var/www/html/public/storage ]; then
    rm -rf /var/www/html/public/storage
    ln -s /var/www/html/storage/app/public /var/www/html/public/storage
fi

# Run idempotent database migrations & Laravel production caches on container start
if [ "${HAJIBOT_AUTO_MIGRATE:-true}" = "true" ]; then
    echo "[haji-web] Running database migrations..."
    attempt=0
    until php artisan migrate --force --no-interaction; do
        attempt=$((attempt + 1))
        if [ "$attempt" -ge 15 ]; then
            echo "[haji-web] Migration failed after 15 attempts." >&2
            exit 1
        fi
        echo "[haji-web] Database not ready yet (attempt $attempt/15), retrying in 2s..."
        sleep 2
    done
fi

if [ "${APP_ENV:-production}" = "production" ]; then
    php artisan config:cache --no-interaction || true
    php artisan route:cache --no-interaction || true
    php artisan view:cache --no-interaction || true
fi

exec "$@"
