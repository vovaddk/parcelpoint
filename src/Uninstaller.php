<?php
/**
 * Clean-up.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint;

use Parcelpoint\Directory\Directory;
use Parcelpoint\Directory\Sync;
use Parcelpoint\Storage\Database;
use Parcelpoint\Storage\Schema;

/**
 * Removes everything the plugin has stored on a site. WooCommerce may be gone already, so none of
 * its functions and classes is used.
 */
final class Uninstaller {

	/**
	 * Cleans the current site.
	 */
	public static function run(): void {
		global $wpdb;

		$db = new Database( $wpdb );
		( new Schema( $db ) )->drop();

		foreach ( array( ...Settings::ALL, Directory::OPTION, Sync::OPTION ) as $option ) {
			delete_option( $option );
		}

		$db->execute( 'DELETE FROM %i WHERE option_name LIKE %s', array( $wpdb->options, $db->like( 'woocommerce_' . Settings::METHOD . '_' ) . '%' ) );
		$db->execute( 'DELETE FROM %i WHERE option_name LIKE %s', array( $wpdb->options, $db->like( '_transient_parcelpoint_' ) . '%' ) );
		$db->execute( 'DELETE FROM %i WHERE option_name LIKE %s', array( $wpdb->options, $db->like( '_transient_timeout_parcelpoint_' ) . '%' ) );
		$db->execute( 'DELETE FROM %i WHERE meta_key IN ( %s, %s )', array( $wpdb->postmeta, OrderPoint::POINT, OrderPoint::CITY ) );

		if ( self::exists( 'wc_orders_meta' ) ) {
			$db->execute( 'DELETE FROM %i WHERE meta_key IN ( %s, %s )', array( $wpdb->prefix . 'wc_orders_meta', OrderPoint::POINT, OrderPoint::CITY ) );
		}

		if ( self::exists( 'woocommerce_shipping_zone_methods' ) ) {
			$db->execute( 'DELETE FROM %i WHERE method_id = %s', array( $wpdb->prefix . 'woocommerce_shipping_zone_methods', Settings::METHOD ) );
		}

		if ( self::exists( 'actionscheduler_actions' ) ) {
			$db->execute( 'DELETE FROM %i WHERE hook LIKE %s AND status IN ( %s, %s )', array( $wpdb->prefix . 'actionscheduler_actions', $db->like( 'parcelpoint_' ) . '%', 'pending', 'failed' ) );
		}

		wp_cache_flush();
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $name Name without the prefix.
	 */
	private static function exists( string $name ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A question about the schema.
		return $wpdb->prefix . $name === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . $name ) ) );
	}
}
