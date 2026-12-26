#!/bin/bash
# Installs a throw-away shop in a database of its own and runs the integration tests, once per kind of order storage.
set -euo pipefail

export TEST_DB_HOST="${TEST_DB_HOST:-db}" TEST_DB_USER="${TEST_DB_USER:-root}" TEST_DB_PASSWORD="${TEST_DB_PASSWORD:-root}"
export TEST_DB_NAME="${TEST_DB_NAME:-parcelpoint_test}" TEST_MOCK_URL="${TEST_MOCK_URL:-http://mock:9420}"
export WP_ROOT="${WP_ROOT:-/usr/src/wordpress}"

plugins="$WP_ROOT/wp-content/plugins"
zip=/tmp/woocommerce.zip

curl -fsSL --retry 3 -o "$zip" "https://downloads.wordpress.org/plugin/woocommerce.${TEST_WC:-11.4.1}.zip"
php -r '$z = new ZipArchive(); exit( true === $z->open( $argv[1] ) && $z->extractTo( $argv[2] ) ? 0 : 1 );' "$zip" "$plugins"

cd "$plugins/parcelpoint"
cp tests/Integration/wp-config.php "$WP_ROOT/wp-config.php"

for storage in hpos posts; do
	export TEST_ORDER_STORAGE="$storage"
	php tests/Integration/install.php wordpress
	php tests/Integration/install.php shop
	php -d memory_limit=512M vendor/bin/phpunit -c tests/Integration/phpunit.xml "$@"
done
