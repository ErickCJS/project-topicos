#!/bin/sh
set -eu

PORT="${PORT:-10000}"
# Render asigna el puerto mediante PORT.
sed -i "s/^Listen 10000$/Listen ${PORT}/" /etc/apache2/ports.conf

mkdir -p storage/app/public storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache
chown -R www-data:www-data storage bootstrap/cache
chmod -R 775 storage bootstrap/cache

# Conserva el enlace válido. Solo repara uno roto o crea el que falta.
if [ -L public/storage ] && [ ! -e public/storage ]; then
    rm -f public/storage
fi

if [ ! -e public/storage ] && [ ! -L public/storage ]; then
    php artisan storage:link
fi

# Asegura permisos del almacenamiento público, incluido el volumen persistente.
chown -R www-data:www-data storage/app/public
chmod -R 775 storage/app/public

php artisan config:cache

if [ "${RUN_MIGRATIONS:-false}" = "true" ]; then
    php artisan migrate --force
fi

exec php artisan serve --host=0.0.0.0 --port="${PORT:-10000}"
