<?php
/**
 * One of several processes that ask for the same label at the same time.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

use Parcelpoint\Plugin;
use Parcelpoint\Shipment\LabelError;

require __DIR__ . '/bootstrap.php';

$order = wc_get_order( (int) $_SERVER['argv'][1] );

if ( ! $order instanceof WC_Order ) {
	exit( 1 );
}

try {
	Plugin::instance()->labels()->create( $order, Plugin::instance()->labels()->draft( $order ) );
} catch ( LabelError $error ) {
	echo esc_html( $error->getMessage() );
}
