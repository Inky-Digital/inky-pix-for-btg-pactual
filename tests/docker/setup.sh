#!/bin/sh
# Installs a real store inside the "store" container. Safe to run again.
set -eu
cd /var/www/html
export WP_CLI_ALLOW_ROOT=1
echo 'memory_limit=512M' > /usr/local/etc/php/conf.d/tests.ini

until php -r 'mysqli_report(0); exit(@mysqli_connect("db","root","test-only","store") ? 0 : 1);'; do sleep 1; done

[ -f wp-load.php ] || wp core download --quiet
[ -f wp-config.php ] || wp config create --dbname=store --dbuser=root --dbpass=test-only --dbhost=db --quiet
wp config set DISABLE_WP_CRON true --raw --quiet
wp core is-installed 2>/dev/null || wp core install --url=http://store.test --title=Store --admin_user=admin --admin_password="$(head -c 16 /dev/urandom | base64)" --admin_email=admin@example.com --skip-email --quiet

[ -d wp-content/plugins/woocommerce ] || wp plugin install woocommerce --quiet
ln -sfn /plugin wp-content/plugins/inky-pix-for-btg-pactual
mkdir -p wp-content/mu-plugins
ln -sf /plugin/tests/support/mu-plugin.php wp-content/mu-plugins/inky-pix-tests.php
wp plugin activate woocommerce inky-pix-for-btg-pactual --quiet
wp option update woocommerce_currency BRL --quiet
php /plugin/tests/support/worker.php configure

# WooCommerce chooses the order storage of a new store on its first requests, so set it after them.
# New stores use HPOS. ORDER_STORAGE=posts tests the old order storage.
storage() { wp option get woocommerce_custom_orders_table_enabled; }
if [ "${ORDER_STORAGE:-hpos}" = hpos ]; then
	if [ "$(storage)" != yes ]; then
		wp option update woocommerce_custom_orders_table_data_sync_enabled yes --quiet
		wp wc hpos sync --quiet
		wp wc hpos enable --quiet
		wp option update woocommerce_custom_orders_table_data_sync_enabled no --quiet
	fi
	[ "$(storage)" = yes ]
else
	[ "$(storage)" = no ] || wp option update woocommerce_custom_orders_table_enabled no --quiet
	[ "$(storage)" = no ]
fi
echo "WordPress $(wp core version), WooCommerce $(wp eval 'echo WC_VERSION;'), PHP $(php -r 'echo PHP_VERSION;'), HPOS $(wp option get woocommerce_custom_orders_table_enabled), database $(php -r 'echo mysqli_connect("db", "root", "test-only")->server_info;')"
