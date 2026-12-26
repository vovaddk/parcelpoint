<?php
/**
 * Configuration of the throw-away test site.
 *
 * @package Parcelpoint
 */

define( 'DB_NAME', getenv( 'TEST_DB_NAME' ) );
define( 'DB_USER', getenv( 'TEST_DB_USER' ) );
define( 'DB_PASSWORD', getenv( 'TEST_DB_PASSWORD' ) );
define( 'DB_HOST', getenv( 'TEST_DB_HOST' ) );

if ( 'sqlite' === getenv( 'TEST_DB_ENGINE' ) ) {
	define( 'DB_ENGINE', 'sqlite' );
	define( 'DB_DIR', getenv( 'TEST_DB_DIR' ) );
	define( 'DB_FILE', 'parcelpoint_test.sqlite' );
}

define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );

foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT' ) as $name ) {
	define( $name, 'test-only-' . $name );
}

define( 'WP_DEBUG', ! getenv( 'TEST_INSTALLING' ) );
define( 'WP_DEBUG_DISPLAY', true );
define( 'DISABLE_WP_CRON', true );
// Without this WordPress wants FTP when the files belong to somebody else, as in some versions of the Docker image.
define( 'FS_METHOD', 'direct' );
define( 'WP_HTTP_BLOCK_EXTERNAL', true );
define( 'WP_ACCESSIBLE_HOSTS', '127.0.0.1,mock' );
define( 'PARCELPOINT_API_URL', getenv( 'TEST_MOCK_URL' ) . '/v2.0/json/' );
define( 'PARCELPOINT_PRINT_URL', getenv( 'TEST_MOCK_URL' ) . '/orders/' );

$table_prefix = 'wptests_';

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

require_once ABSPATH . 'wp-settings.php';
