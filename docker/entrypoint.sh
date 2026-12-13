#!/bin/sh
set -e
# Hébergeur : écouter sur $PORT (80 par défaut en local).
PORT="${PORT:-80}"
sed -i "s/^Listen .*/Listen ${PORT}/" /etc/apache2/ports.conf
sed -i "s/<VirtualHost \*:[0-9]*>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf
# Migrations + premier admin automatiquement si demandé (production).
if [ "${SYNDIC_AUTO_INIT:-0}" = "1" ]; then
    php /var/www/html/bin/init-production.php || echo "init-production a échoué (voir ci-dessus)"
fi
exec apache2-foreground
