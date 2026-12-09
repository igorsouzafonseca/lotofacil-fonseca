#!/bin/sh

set -e

echo "Executando migrations no PostgreSQL..."

php artisan migrate --force

echo "Migrations concluídas!"
