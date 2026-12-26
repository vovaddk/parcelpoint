#!/bin/sh
# Prepares the demo shop.
set -eu

cd /var/www/html

if ! wp core is-installed 2>/dev/null; then
	wp core install --url="$PARCELPOINT_DEMO_SITE_URL" --title="Parcelpoint demo" --admin_user=admin --admin_password=password \
		--admin_email=admin@example.com --skip-email
	wp rewrite structure '/%postname%/' --hard
fi

wp plugin is-installed woocommerce || wp plugin install woocommerce
wp plugin activate woocommerce parcelpoint
wp language core install uk || true

if [ -z "$(wp post list --post_type=page --name=classic-checkout --field=ID)" ]; then
	wp eval-file wp-content/plugins/parcelpoint/playground/setup.php
fi

echo "The demo is ready: $PARCELPOINT_DEMO_SITE_URL/checkout/ (block), /classic-checkout/ (shortcode)."
echo "Admin: $PARCELPOINT_DEMO_SITE_URL/wp-admin/ (admin / password)."
