#!/usr/bin/env bash
set -euo pipefail

ROLE="${CONTAINER_ROLE:-app}"
APP_DIR="/var/www/courtflex-backend"
export TZ="${APP_TIMEZONE:-UTC}"

cd "$APP_DIR"

# Ensure writable application and shared volume directories exist
mkdir -p \
    storage/app/public \
    storage/app/private/database-backups \
    storage/app/database-backups-tmp \
    storage/framework/cache/data \
    storage/framework/sessions \
    storage/framework/views \
    storage/logs \
    bootstrap/cache

# Ensure www-data owns runtime directories when invoked as root
if [ "$(id -u)" -eq 0 ]; then
    chown -R www-data:www-data storage/framework storage/logs bootstrap/cache

    # For shared volume, ensure top-level and backup dirs are writable without costly deep recursive chown on large uploads
    chown www-data:www-data \
        storage/app \
        storage/app/public \
        storage/app/private \
        storage/app/private/database-backups \
        storage/app/database-backups-tmp
fi

run_as_app_user() {
    if [ "$(id -u)" -eq 0 ]; then
        gosu www-data "$@"
    else
        "$@"
    fi
}

if [ "$ROLE" = "migrate" ]; then
    echo "==> [migrate] Running database migrations..."
    run_as_app_user php artisan migrate --force --isolated
    echo "==> [migrate] Syncing canonical roles and permissions..."
    run_as_app_user php artisan db:seed --class=RolesAndPermissionsSeeder --force --no-interaction
    echo "==> [migrate] Ensuring public storage link..."
    run_as_app_user php artisan storage:link --no-interaction 2>/dev/null || true
    echo "==> [migrate] Initialization complete."
    exit 0
fi

# Build runtime caches from container environment variables (never baked into image)
if [ "${APP_OPTIMIZE_ON_BOOT:-true}" = "true" ]; then
    echo "==> [${ROLE}] Caching Laravel configuration, routes, events, and views..."
    run_as_app_user php artisan optimize --no-interaction
fi

# A worker killed mid-backup leaves its row in "processing" forever, because
# nothing else ever rewrites it. Fail those rows so the admin list never shows
# a backup that is silently not running any more.
if [ "$ROLE" = "backup-worker" ] || [ "$ROLE" = "queue" ]; then
    echo "==> [${ROLE}] Failing orphaned backups left by a stopped worker..."
    run_as_app_user php artisan backups:sweep --no-interaction || true
fi

echo "==> [${ROLE}] Starting process: $*"

# PHP-FPM master handles dropping worker privileges to www-data natively
if [ "$ROLE" = "app" ] && [ "${1:-}" = "php-fpm" ]; then
    exec "$@"
fi

# Drop to non-root www-data as PID 1 so Docker SIGTERM triggers graceful Laravel shutdown
if [ "$(id -u)" -eq 0 ]; then
    exec gosu www-data "$@"
fi

exec "$@"
