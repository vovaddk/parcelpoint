<?php
/**
 * Creates the test shop in two steps, because a plugin needs a request of its own after its activation:
 *
 *   php install.php wordpress   database, WordPress, WooCommerce
 *   php install.php shop        order storage, shipping zone, Parcelpoint
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

use Automattic\WooCommerce\Utilities\OrderUtil;

$_SERVER['HTTP_HOST'] = 'example.test';
$step                 = $argv[1] ?? '';

// The first request of WooCommerce reports the tables it has not made yet. That says nothing about our plugin.
putenv( 'TEST_INSTALLING=1' );
ini_set( 'error_log', sys_get_temp_dir() . '/parcelpoint-install.log' );

if ( 'wordpress' === $step ) {
	$name = (string) getenv( 'TEST_DB_NAME' );

	if ( ! str_ends_with( $name, '_test' ) ) {
		fwrite( STDERR, "Refusing to reset $name: the name of the test database must end in _test.\n" );
		exit( 1 );
	}

	if ( 'sqlite' !== getenv( 'TEST_DB_ENGINE' ) ) {
		$mysqli = new mysqli( (string) getenv( 'TEST_DB_HOST' ), (string) getenv( 'TEST_DB_USER' ), (string) getenv( 'TEST_DB_PASSWORD' ) );
		$mysqli->query( "DROP DATABASE IF EXISTS `$name`" );
		$mysqli->query( "CREATE DATABASE `$name` DEFAULT CHARACTER SET utf8mb4" );
	}

	define( 'WP_INSTALLING', true );
}

require getenv( 'WP_ROOT' ) . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

if ( 'wordpress' === $step ) {
	add_filter( 'pre_wp_mail', '__return_true' );
	wp_install( 'Parcelpoint tests', 'admin', 'admin@example.test', false, '', 'admin' );
	update_option( 'siteurl', 'http://example.test' );
	update_option( 'home', 'http://example.test' );
	update_option( 'woocommerce_custom_orders_table_enabled', 'hpos' === getenv( 'TEST_ORDER_STORAGE' ) ? 'yes' : 'no' );
	update_option( 'active_plugins', array( 'woocommerce/woocommerce.php' ) );
	exit( 0 );
}

WC_Install::install();
$error = activate_plugin( 'parcelpoint/parcelpoint.php' );

if ( is_wp_error( $error ) ) {
	fwrite( STDERR, $error->get_error_message() . "\n" );
	exit( 1 );
}

printf(
	"WordPress %s, WooCommerce %s, PHP %s, %s, orders in %s\n",
	get_bloginfo( 'version' ),
	WC()->version,
	PHP_VERSION,
	'sqlite' === getenv( 'TEST_DB_ENGINE' ) ? 'SQLite' : $GLOBALS['wpdb']->db_server_info(),
	OrderUtil::custom_orders_table_usage_is_enabled() ? 'their own tables' : 'posts'
);
