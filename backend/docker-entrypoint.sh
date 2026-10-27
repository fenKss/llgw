#!/bin/sh
set -e

cd /var/www/html

# Первый запуск: исходники примонтированы, vendor ещё нет
if [ ! -f vendor/autoload_runtime.php ]; then
    echo "[llgw] Устанавливаю PHP-зависимости (composer install)..."
    composer install --no-interaction --no-progress
fi

# БД может быть ещё не готова при нестандартном запуске — миграции не должны
# валить старт php-fpm, но при нормальном depends_on БД уже поднята.
if [ -f bin/console ]; then
    php bin/console doctrine:database:create --if-not-exists --no-interaction >/dev/null 2>&1 || true
    php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration || \
        echo "[llgw] Миграции не применены (БД недоступна?) — повторите: make migrate"
fi

exec docker-php-entrypoint php-fpm
