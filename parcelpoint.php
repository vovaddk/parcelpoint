<?php
/**
 * Plugin Name:          Parcelpoint
 * Plugin URI:           https://github.com/vovaddk/parcelpoint
 * Description:          Unofficial WooCommerce extension for shipping to Nova Poshta branches and parcel lockers. Not affiliated with, endorsed or supported by Nova Poshta.
 * Version:              1.0.0
 * Requires at least:    6.8
 * Requires PHP:         8.1
 * Requires Plugins:     woocommerce
 * WC requires at least: 10.0
 * WC tested up to:      11.4
 * Author:               vovaddk
 * Author URI:           https://github.com/vovaddk
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 * Text Domain:          parcelpoint
 * Domain Path:          /languages
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

define( 'PARCELPOINT_VERSION', '1.0.0' );
define( 'PARCELPOINT_FILE', __FILE__ );

require_once __DIR__ . '/src/autoload.php';

register_deactivation_hook( __FILE__, array( Parcelpoint\Plugin::class, 'deactivate' ) );

Parcelpoint\Plugin::instance()->register();
