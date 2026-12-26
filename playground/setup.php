<?php
/**
 * Fills the demo shop: products, a shipping zone, both checkouts and the directory of the stand-in carrier.
 *
 * Runs once inside WordPress Playground, or in Docker through "wp eval-file".
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

wp_set_current_user( 1 );

$parcelpoint_options = array(
	'blogname'                                 => 'Parcelpoint demo',
	'timezone_string'                          => 'Europe/Kyiv',
	'woocommerce_default_country'              => 'UA',
	'woocommerce_store_city'                   => 'Київ',
	'woocommerce_currency'                     => 'UAH',
	'woocommerce_price_num_decimals'           => '2',
	'woocommerce_allowed_countries'            => 'specific',
	'woocommerce_specific_allowed_countries'   => array( 'UA', 'PL' ),
	// WooCommerce resets all three when one is missing.
	'woocommerce_checkout_phone_field'         => 'required',
	'woocommerce_checkout_company_field'       => 'hidden',
	'woocommerce_checkout_address_2_field'     => 'optional',
	'woocommerce_weight_unit'                  => 'kg',
	'woocommerce_dimension_unit'               => 'cm',
	'woocommerce_enable_guest_checkout'        => 'yes',
	'woocommerce_coming_soon'                  => 'no',
	'woocommerce_show_marketplace_suggestions' => 'no',
	'woocommerce_allow_tracking'               => 'no',
	'woocommerce_task_list_hidden'             => 'yes',
	'woocommerce_onboarding_profile'           => array( 'skipped' => true ),
	'woocommerce_cod_settings'                 => array(
		'enabled' => 'yes',
		'title'   => 'Cash on delivery',
	),
	'woocommerce_bacs_settings'                => array(
		'enabled' => 'yes',
		'title'   => 'Bank transfer',
	),
	'parcelpoint_sender_phone'                 => '067 000 00 00',
);

foreach ( $parcelpoint_options as $parcelpoint_name => $parcelpoint_value ) {
	update_option( $parcelpoint_name, $parcelpoint_value );
}

delete_transient( '_wc_activation_redirect' );

// Weight in kg, sides in cm, price.
$parcelpoint_products = array(
	'Notebook'    => array( 0.3, 21, 15, 2, 180 ),
	'Dumbbell'    => array( 24, 45, 20, 20, 1900 ),
	'Poster tube' => array( 0.6, 110, 10, 10, 420 ),
);

foreach ( $parcelpoint_products as $parcelpoint_name => list( $parcelpoint_weight, $parcelpoint_length, $parcelpoint_width, $parcelpoint_height, $parcelpoint_price ) ) {
	$parcelpoint_product = new WC_Product_Simple();
	$parcelpoint_product->set_name( $parcelpoint_name );
	$parcelpoint_product->set_slug( sanitize_title( $parcelpoint_name ) );
	$parcelpoint_product->set_regular_price( (string) $parcelpoint_price );
	$parcelpoint_product->set_weight( (string) $parcelpoint_weight );
	$parcelpoint_product->set_length( (string) $parcelpoint_length );
	$parcelpoint_product->set_width( (string) $parcelpoint_width );
	$parcelpoint_product->set_height( (string) $parcelpoint_height );
	$parcelpoint_product->save();
}

$parcelpoint_zone = new WC_Shipping_Zone();
$parcelpoint_zone->set_zone_name( 'Ukraine' );
$parcelpoint_zone->add_location( 'UA', 'country' );
$parcelpoint_zone->save();
$parcelpoint_instance = $parcelpoint_zone->add_shipping_method( 'parcelpoint' );
$parcelpoint_courier  = $parcelpoint_zone->add_shipping_method( 'flat_rate' );
update_option(
	"woocommerce_flat_rate_{$parcelpoint_courier}_settings",
	array(
		'title'      => 'Courier in Kyiv',
		'tax_status' => 'none',
		'cost'       => '150',
	)
);
update_option(
	"woocommerce_parcelpoint_{$parcelpoint_instance}_settings",
	array(
		'title'      => 'Nova Poshta: branch or parcel locker',
		'tax_status' => 'none',
		'live'       => 'yes',
		'fallback'   => '85',
		'free_from'  => '3000',
	)
);

// A real shop leaves the download to Action Scheduler. The demo should be ready at once.
$parcelpoint_plugin = Parcelpoint\Plugin::instance();
$parcelpoint_plugin->install();
$parcelpoint_plugin->sync()->start();

$parcelpoint_plugin->sync()->run( 60 );

$parcelpoint_plugin->settings()->save_senders( $parcelpoint_plugin->carrier()->senders() );
$parcelpoint_kyiv = $parcelpoint_plugin->directory()->search_cities( 'Київ' )[0];
update_option( 'parcelpoint_sender_point', $parcelpoint_plugin->directory()->search_points( $parcelpoint_kyiv->ref, '1' )[0]->ref );
WC_Cache_Helper::get_transient_version( 'shipping', true );
flush_rewrite_rules();

// Last, because the browser tests wait for this page.
wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_name'    => 'classic-checkout',
		'post_title'   => 'Classic checkout',
		'post_content' => '<!-- wp:shortcode -->[woocommerce_checkout]<!-- /wp:shortcode -->',
	)
);
