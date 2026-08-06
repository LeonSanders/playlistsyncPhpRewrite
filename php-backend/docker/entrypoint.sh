#!/bin/sh
set -e

cd /var/www/html

if [ -z "${APP_KEY}" ] || [ "${APP_KEY}" = "base64:" ]; then
    echo "No APP_KEY set, generating one..."
    php artisan key:generate --force
fi

echo "Running migrations..."
php artisan migrate --force

exec supervisord -c /etc/supervisord.conf
