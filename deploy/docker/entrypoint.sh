#!/bin/sh
# Container entrypoint: prepare the database volume, then run Apache in the
# foreground. php:8.2-apache ships curl and pdo_sqlite, matching the app.

set -e

DB="${DB_PATH:-/var/www/data/database.sqlite}"
AVATAR_DIR="/var/www/app/public/avatars"

mkdir -p "$(dirname "$DB")" "$AVATAR_DIR"
chown -R www-data:www-data "$(dirname "$DB")" "$AVATAR_DIR"

if [ ! -f "$DB" ]; then
    echo "Initializing database at $DB"
    su -s /bin/sh -m www-data -c "php /var/www/app/db/init.php"
fi

# In demo mode, seed an empty database so the container is instantly usable.
if [ "${DEMO_MODE:-0}" = "1" ]; then
    su -s /bin/sh -m www-data -c "php /var/www/app/db/seed.php --if-empty"
fi

exec apache2-foreground
