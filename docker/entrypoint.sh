#!/bin/sh
set -eu

PORT="${PORT:-10000}"
# Render defaults to port 10000. Keep Apache listening on Render's assigned port.
sed -i "s/^Listen 10000$/Listen ${PORT}/" /etc/apache2/ports.conf
sed -i "s/<VirtualHost \*:10000>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf

mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache
chown -R www-data:www-data storage bootstrap/cache
chmod -R 775 storage bootstrap/cache

# Preserve an existing storage symlink across container restarts.
if [ -L public/storage ]; then
    :
elif [ -e public/storage ]; then
    echo "Warning: public/storage exists and is not a symlink; leaving it untouched."
else
    php artisan storage:link || true
fi

php artisan config:cache

if [ "${RUN_MIGRATIONS:-false}" = "true" ]; then
    php artisan migrate --force
fi

exec apache2-foreground
