#!/bin/sh
set -e

echo "Waiting for database at ${DB_HOST:-mysql}:${DB_PORT:-3306}..."
until php -r "new PDO('mysql:host=${DB_HOST:-mysql};port=${DB_PORT:-3306}', '${DB_USERNAME:-task_management}', '${DB_PASSWORD:-secret}');" 2>/dev/null; do
    sleep 2
done
echo "Database is up."

if [ ! -f .env ]; then
    cp .env.example .env
fi

if ! grep -q "^APP_KEY=base64" .env 2>/dev/null; then
    php artisan key:generate --force
fi

php artisan migrate --force

if [ "${DB_SEED:-false}" = "true" ]; then
    php artisan db:seed --force
fi

php artisan storage:link || true
php artisan config:cache
php artisan route:cache

echo "Starting php-fpm..."
exec php-fpm
