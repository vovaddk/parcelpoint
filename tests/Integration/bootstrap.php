<?php
/**
 * Loads the installed test shop.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

require dirname( __DIR__, 2 ) . '/vendor/autoload.php';

$_SERVER['HTTP_HOST']   = 'example.test';
$_SERVER['REMOTE_ADDR'] = '203.0.113.10';

require getenv( 'WP_ROOT' ) . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';
require_once WC()->plugin_path() . '/includes/admin/wc-admin-functions.php';
require_once WC()->plugin_path() . '/includes/admin/class-wc-admin-settings.php';

// WooCommerce has no Store API in admin requests, so this is a front-end request that also has our admin hooks.
( new Parcelpoint\Admin\SettingsScreen( Parcelpoint\Plugin::instance() ) )->register();
( new Parcelpoint\Admin\OrderPanel( Parcelpoint\Plugin::instance() ) )->register();
( new Parcelpoint\Admin\OrderList( Parcelpoint\Plugin::instance() ) )->register();
