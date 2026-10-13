#!/usr/bin/env bash
# EUnify backend - first-time setup (macOS / Linux)
set -e
echo "[1/5] Resolving dependencies and creating composer.lock (first run only)..."
composer update
echo "[2/5] Verifying no package carries a security advisory..."
composer audit
echo "[3/5] Creating .env ..."
[ -f .env ] || cp .env.example .env
echo "[4/5] Generating application key..."
php artisan key:generate --ansi
echo "[5/5] Checking the database connection..."
php artisan db:show
echo
echo "SETUP COMPLETE - composer.lock now exists."
echo "From here on use 'composer install' (never 'composer update')."
