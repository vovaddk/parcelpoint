<?php
/**
 * Runs uninstall.php the way WordPress does, in a process without WooCommerce.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

// Loads WordPress without any plugin.
define( 'WP_INSTALLING', true );
$_SERVER['HTTP_HOST'] = 'example.test';

require getenv( 'WP_ROOT' ) . '/wp-load.php';

if ( class_exists( 'WooCommerce', false ) ) {
	exit( 'WooCommerce is there' );
}

define( 'WP_UNINSTALL_PLUGIN', 'parcelpoint/parcelpoint.php' );
require dirname( __DIR__, 2 ) . '/uninstall.php';
echo 'done';
