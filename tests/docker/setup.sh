#!/bin/sh
# Installs a real store inside the "store" container. Safe to run again.
set -eu
cd /var/www/html
export WP_CLI_ALLOW_ROOT=1

until php -r 'mysqli_report(0); exit(@mysqli_connect("db","root","test-only","store") ? 0 : 1);'; do sleep 1; done

[ -f wp-load.php ] || php -d memory_limit=512M "$(command -v wp)" core download --quiet
[ -f wp-config.php ] || wp config create --dbname=store --dbuser=root --dbpass=test-only --dbhost=db --quiet
wp config set DISABLE_WP_CRON true --raw --quiet
wp core is-installed 2>/dev/null || wp core install --url=http://store.test --title=Store --admin_user=admin --admin_password="$(head -c 16 /dev/urandom | base64)" --admin_email=admin@example.com --skip-email --quiet

[ -d wp-content/plugins/woocommerce ] || php -d memory_limit=512M "$(command -v wp)" plugin install woocommerce --quiet
ln -sfn /plugin wp-content/plugins/inky-pix-for-btg-pactual
mkdir -p wp-content/mu-plugins
ln -sf /plugin/tests/support/mu-plugin.php wp-content/mu-plugins/inky-pix-tests.php
wp plugin activate woocommerce inky-pix-for-btg-pactual --quiet
wp option update woocommerce_currency BRL --quiet
# New stores use HPOS. ORDER_STORAGE=posts tests the old order storage.
if [ "${ORDER_STORAGE:-hpos}" = hpos ] && [ "$(wp option get woocommerce_custom_orders_table_enabled)" != yes ]; then
	wp option update woocommerce_custom_orders_table_data_sync_enabled yes --quiet
	wp wc hpos sync --quiet
	wp wc hpos enable --quiet
	wp option update woocommerce_custom_orders_table_data_sync_enabled no --quiet
fi
php /plugin/tests/support/worker.php configure
echo "WordPress $(wp core version), WooCommerce $(wp plugin get woocommerce --field=version), PHP $(php -r 'echo PHP_VERSION;'), HPOS $(wp option get woocommerce_custom_orders_table_enabled), database $(php -r 'echo mysqli_connect("db", "root", "test-only")->server_info;')"
