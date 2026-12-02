#!/usr/bin/env bash
set -e

if ! command -v mariadbd >/dev/null 2>&1 || ! /usr/bin/php -m | grep -qi pdo_mysql; then
    sudo apt-get update -qq
    sudo apt-get install -y -qq mariadb-server php8.3-mysql php8.3-curl php8.3-mbstring php8.3-xml php8.3-gd php8.3-zip
fi

sudo service mariadb start >/dev/null 2>&1 || true
sudo mysql -e "USE podcast_media;" >/dev/null 2>&1 || sudo mysql < /workspaces/PHP-Media/db2.sql

if [ -f /workspaces/PHP-Media/podcast-media/composer.json ] && [ ! -d /workspaces/PHP-Media/podcast-media/vendor ]; then
    (cd /workspaces/PHP-Media/podcast-media && composer install --no-interaction >/dev/null 2>&1 || true)
fi

pkill -f "php -S 0.0.0.0:8000" 2>/dev/null || true
pkill -f "keep_php_alive" 2>/dev/null || true

nohup bash -c '
while true; do
    pgrep -x mariadbd >/dev/null || sudo service mariadb start >/dev/null 2>&1
    if ! pgrep -f "/usr/bin/php -S 0.0.0.0:8000" >/dev/null; then
        /usr/bin/php -S 0.0.0.0:8000 -t /workspaces/PHP-Media/podcast-media/public_html >> /tmp/php.log 2>&1 &
    fi
    sleep 5
done
' >/dev/null 2>&1 &

sleep 2
echo "=== ГОТОВО ==="
curl -s -I http://localhost:8000/ | head -n 3
