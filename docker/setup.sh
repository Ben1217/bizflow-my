#!/bin/sh
# Prepares a fresh clone. Safe to run again, because it never replaces an existing file or key.
set -eu

copy_example() {
    if [ ! -f "$1" ]; then
        cp "$1.example" "$1"
        # The container runs as root, but the developer has to be able to edit the file.
        chown --reference="$1.example" "$1"
    fi
}

copy_example .env
copy_example apps/api/.env

cd apps/api
composer install --no-interaction --no-progress

if ! grep -Eq '^APP_KEY=.+' .env; then
    php artisan key:generate
fi
