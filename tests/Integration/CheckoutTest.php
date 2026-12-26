<?php
/**
 * Prices and both checkouts.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Tests\Integration;

use Parcelpoint\Checkout\Choice;
use Parcelpoint\Domain\Point;
use Parcelpoint\Domain\PointKind;
use Parcelpoint\OrderPoint;
use Parcelpoint\Plugin;

final class CheckoutTest extends IntegrationTestCase {

	protected function tearDown(): void {
		$_POST    = array();
		$_REQUEST = array();
	}

	private static function choose( Point $point ): void {
		( new Choice( $point->city_ref, $point->ref ) )->save();
		WC()->shipping()->reset_shipping();
	}

	private static function fill_cart( ?\WC_Product $product = null ): void {
		WC()->cart->add_to_cart( ( $product ?? self::product() )->get_id() );
		WC()->customer->set_props(
			array(
				'billing_country'  => 'UA',
				'shipping_country' => 'UA',
			)
		);
	}

	private static function price(): ?float {
		WC()->shipping()->reset_shipping();
		WC()->cart->calculate_totals();
		$rates = WC()->shipping()->get_packages()[0]['rates'] ?? array();
		$rate  = reset( $rates );

		return $rate instanceof \WC_Shipping_Rate ? (float) $rate->get_cost() : null;
	}

	public function test_the_carrier_is_asked_once_for_the_same_parcel(): void {
		self::fill_cart();
		self::choose( self::point() );

		self::assertSame( 81.0, self::price() );
		\WC_Cache_Helper::get_transient_version( 'shipping', true );
		self::assertSame( 81.0, self::price() );
		self::assertCount( 1, self::requests( 'getDocumentPrice' ) );
	}

	/** @dataProvider outages */
	public function test_an_outage_means_the_fallback_price_and_no_second_wait( string $mode ): void {
		self::fill_cart();
		self::choose( self::point() );
		self::control( $mode, 'getDocumentPrice' );
		$started = microtime( true );

		self::assertSame( 95.0, self::price() );
		self::assertLessThan( 4.5, microtime( true ) - $started );

		// Another city, so the answer cannot come from the cache.
		self::choose( self::point( 'Одеса' ) );
		self::assertSame( 95.0, self::price() );
		self::assertCount( 1, self::requests( 'getDocumentPrice' ) );
	}

	/** @return array<string, array{string}> */
	public static function outages(): array {
		return array(
			'HTTP 503'          => array( 'down' ),
			'no answer in time' => array( 'slow' ),
			'connection lost'   => array( 'refuse' ),
			'not JSON'          => array( 'garbage' ),
			'too many requests' => array( 'limit' ),
		);
	}

	public function test_a_refused_parcel_does_not_switch_off_the_prices_of_others(): void {
		self::fill_cart();
		self::choose( self::point() );
		self::control( 'reject', 'getDocumentPrice' );
		self::assertSame( 95.0, self::price() );
		self::control( 'ok' );
		\WC_Cache_Helper::get_transient_version( 'shipping', true );
		self::assertSame( 95.0, self::price() );
		self::assertCount( 1, self::requests( 'getDocumentPrice' ), 'The same question is not asked again.' );

		self::choose( self::point( 'Одеса' ) );
		self::assertSame( 81.0, self::price() );
	}

	public function test_without_a_city_the_fallback_is_shown(): void {
		self::fill_cart();

		self::assertSame( 95.0, self::price() );
		self::assertCount( 0, self::requests( 'getDocumentPrice' ) );
	}

	public function test_free_from_an_amount(): void {
		self::method_settings( array( 'free_from' => '400' ) );
		$product = self::product();
		self::fill_cart( $product );
		self::choose( self::point() );
		self::assertSame( 81.0, self::price() );

		WC()->cart->add_to_cart( $product->get_id() );
		self::assertSame( 0.0, self::price() );
	}

	public function test_the_method_is_only_for_ukraine(): void {
		$package = array( 'destination' => array( 'country' => 'PL' ) );
		$method  = \WC_Shipping_Zones::get_shipping_method( self::$method );

		self::assertInstanceOf( \WC_Shipping_Method::class, $method );
		self::assertFalse( $method->is_available( $package ) );
	}

	/**
	 * Places an order through the Store API, as the Checkout block does.
	 *
	 * @param array<string, string> $changed Address fields.
	 * @param array<string, string> $query   Query of the address.
	 *
	 * @return array{int, array<string, mixed>}
	 */
	private static function place_block_order( string $point, string $phone = '067 123 45 67', array $changed = array(), array $query = array() ): array {
		$address = $changed + array(
			'first_name' => 'Олена',
			'last_name'  => 'Тестова',
			'address_1'  => '',
			'city'       => '',
			'state'      => '',
			'postcode'   => '',
			'country'    => 'UA',
			'phone'      => $phone,
		);
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_query_params( $query );
		$request->set_body(
			(string) wp_json_encode(
				array(
					'billing_address'  => $address + array( 'email' => 'olena@example.test' ),
					'shipping_address' => $address,
					'payment_method'   => 'bacs',
					'extensions'       => array( 'parcelpoint' => array( 'point' => $point ) ),
				)
			)
		);
		$response = rest_do_request( $request );

		return array( $response->get_status(), (array) json_decode( (string) wp_json_encode( $response->get_data() ), true ) );
	}

	public function test_a_block_order_gets_the_point(): void {
		$point = self::point();
		self::fill_cart();
		self::choose( $point );
		list( $status, $data ) = self::place_block_order( $point->ref );

		self::assertSame( 200, $status, (string) wp_json_encode( $data ) );
		$order = wc_get_order( $data['order_id'] );
		self::assertInstanceOf( \WC_Order::class, $order );
		self::assertSame( $point->ref, OrderPoint::ref( $order ) );
		self::assertSame( array( 'Львів', $point->name, '81.00' ), array( $order->get_shipping_city(), $order->get_shipping_address_1(), wc_format_decimal( $order->get_shipping_total(), 2 ) ) );
	}

	public function test_a_broken_log_does_not_stop_the_checkout(): void {
		$logged = 0;
		$break  = static function ( string $message, string $level, array $context ) use ( &$logged ): string {
			if ( 'parcelpoint' === $context['source'] ) {
				++$logged;
				throw new \TypeError( 'The log folder cannot be written.' );
			}

			return $message;
		};
		self::fill_cart();
		self::choose( self::point() );
		self::control( 'down', 'getDocumentPrice' );
		add_filter( 'woocommerce_logger_log_message', $break, 10, 3 );

		try {
			self::assertSame( 95.0, self::price() );
		} finally {
			remove_filter( 'woocommerce_logger_log_message', $break );
		}

		self::assertGreaterThan( 0, $logged );
	}

	public function test_an_outage_does_not_stop_an_order(): void {
		$point = self::point();
		self::control( 'down' );
		self::fill_cart();
		self::choose( $point );
		list( $status, $data ) = self::place_block_order( $point->ref );

		self::assertSame( 200, $status, (string) wp_json_encode( $data ) );
		$order = wc_get_order( $data['order_id'] );
		self::assertInstanceOf( \WC_Order::class, $order );
		self::assertSame( 95.0, (float) $order->get_shipping_total() );
	}

	public function test_block_orders_are_refused_without_a_valid_point(): void {
		$point = self::point();
		self::fill_cart();

		self::assertSame( 400, self::place_block_order( '' )[0] );
		self::assertSame( 400, self::place_block_order( $point->ref )[0], 'The session knows nothing about this point.' );

		self::choose( $point );
		self::assertSame( 400, self::place_block_order( $point->ref, '+48 601 234 567' )[0] );
		self::assertSame( 400, self::place_block_order( self::point( 'Одеса' )->ref )[0] );
		self::assertSame( 400, self::place_block_order( '', '067 123 45 67', array(), array( 'id' => '1' ) )[0], 'An ID in the query is not an existing order.' );
	}

	public function test_another_shipping_method_still_needs_the_address(): void {
		$zones    = \WC_Shipping_Zones::get_zones();
		$zone     = new \WC_Shipping_Zone( (int) array_key_first( $zones ) );
		$instance = $zone->add_shipping_method( 'flat_rate' );
		\WC_Cache_Helper::get_transient_version( 'shipping', true );
		self::fill_cart();
		self::price();
		WC()->session->set( 'chosen_shipping_methods', array( "flat_rate:$instance" ) );

		list( $status, $data ) = self::place_block_order( '' );
		self::assertSame( array( 400, 'parcelpoint_address' ), array( $status, $data['code'] ?? '' ) );

		// A shop that does not ask for a postcode and a region must not get orders refused for them.
		$optional = static function ( array $fields ): array {
			unset( $fields['state'] );
			$fields['postcode']['required'] = false;

			return $fields;
		};
		add_filter( 'woocommerce_default_address_fields', $optional );
		WC()->countries = new \WC_Countries();
		list( $status, $data ) = self::place_block_order( '', '067 123 45 67', array( 'address_1' => 'Хрещатик 1' ) );
		self::assertSame( 400, $status );
		self::assertStringContainsString( ': Town / City.', $data['message'] );
		list( $status, $data ) = self::place_block_order( '', '067 123 45 67', array( 'address_1' => 'Хрещатик 1', 'city' => 'Київ' ) );
		self::assertSame( 200, $status, (string) wp_json_encode( $data ) );
		remove_filter( 'woocommerce_default_address_fields', $optional );
		WC()->countries = new \WC_Countries();
		self::fill_cart();
		self::price();
		WC()->session->set( 'chosen_shipping_methods', array( "flat_rate:$instance" ) );

		$full = array( 'address_1' => 'Хрещатик 1', 'city' => 'Київ', 'state' => 'UA30', 'postcode' => '01001' );
		list( $status, $data ) = self::place_block_order( '', '067 123 45 67', $full );
		self::assertSame( 200, $status, (string) wp_json_encode( $data ) );

		$zone->delete_shipping_method( $instance );
	}

	public function test_a_parcel_that_is_too_heavy_for_a_locker_is_refused(): void {
		$locker = self::point( 'Львів', PointKind::Locker );
		self::fill_cart( self::product( 25 ) );
		self::choose( $locker );

		self::assertSame( 400, self::place_block_order( $locker->ref )[0] );
	}

	public function test_an_unknown_point_is_not_remembered(): void {
		$checkout = new \Parcelpoint\Checkout\Checkout( Plugin::instance()->directory(), Plugin::instance()->settings() );

		self::assertSame( '', $checkout->choose( self::point()->city_ref, 'nonsense' )->point );
		self::assertSame( '', $checkout->choose( self::point( 'Одеса' )->city_ref, self::point()->ref )->point );
	}

	/** @dataProvider classic_methods */
	public function test_the_classic_form_needs_an_address_only_for_other_methods( string $method, bool $is_needed ): void {
		$_POST          = array( 'woocommerce-process-checkout-nonce' => 'x', 'shipping_method' => array( $method ), 'billing_country' => 'UA' );
		WC()->countries = new \WC_Countries();
		$fields         = ( new \WC_Checkout() )->get_checkout_fields( 'billing' );
		$_POST          = array();
		WC()->countries = new \WC_Countries();

		foreach ( array( 'billing_address_1', 'billing_city', 'billing_state' ) as $field ) {
			self::assertSame( $is_needed, $fields[ $field ]['required'], $field );
		}
	}

	/** @return array<string, array{string, bool}> */
	public static function classic_methods(): array {
		return array(
			'ours'    => array( 'parcelpoint:1', false ),
			'courier' => array( 'flat_rate:2', true ),
			'pickup'  => array( 'local_pickup:3', false ),
		);
	}

	/** Validates the classic form and creates the order, as WC_Checkout does. */
	private static function place_classic_order( string $point ): \WC_Order|\WP_Error {
		$data   = array(
			'billing_first_name' => 'Олена',
			'billing_last_name'  => 'Тестова',
			'billing_country'    => 'UA',
			'billing_phone'      => '067 123 45 67',
			'billing_email'      => 'olena@example.test',
			'shipping_country'   => 'UA',
			'shipping_method'    => array( 'parcelpoint:' . self::$method ),
			'payment_method'     => 'bacs',
		);
		$errors = new \WP_Error();

		$_POST['parcelpoint_point'] = $point;
		self::price();
		do_action( 'woocommerce_after_checkout_validation', $data, $errors );

		if ( $errors->has_errors() ) {
			return $errors;
		}

		$order = wc_get_order( WC()->checkout()->create_order( $data ) );
		self::assertInstanceOf( \WC_Order::class, $order );

		return $order;
	}

	public function test_a_classic_order_gets_the_point(): void {
		$point = self::point();
		self::fill_cart();
		do_action( 'woocommerce_checkout_update_order_review', http_build_query( array( 'parcelpoint_city' => $point->city_ref, 'parcelpoint_point' => $point->ref ) ) );
		$order = self::place_classic_order( $point->ref );

		self::assertInstanceOf( \WC_Order::class, $order );
		self::assertSame( $point->ref, OrderPoint::ref( $order ) );
		self::assertSame( 'Тестова', $order->get_shipping_last_name() );
		self::assertSame( 81.0, (float) $order->get_shipping_total() );
	}

	public function test_a_classic_order_without_a_point_is_refused(): void {
		self::fill_cart();

		self::assertInstanceOf( \WP_Error::class, self::place_classic_order( '' ) );
		self::assertInstanceOf( \WP_Error::class, self::place_classic_order( self::point()->ref ) );
	}
}
