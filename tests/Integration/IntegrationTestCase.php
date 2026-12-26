<?php
/**
 * Base class.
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
use Parcelpoint\Scheduler;
use Parcelpoint\Settings;
use PHPUnit\Framework\TestCase;

/**
 * A shop with a directory, a sender and a shipping zone. The carrier is the Node stand-in, asked over HTTP.
 */
abstract class IntegrationTestCase extends TestCase {

	protected const KEY = 'parcelpointdemo0000000000000000';

	protected static int $method = 0;

	public static function setUpBeforeClass(): void {
		wp_set_current_user( 1 );
		add_filter( 'pre_wp_mail', '__return_true' );
		add_filter( 'woocommerce_store_api_disable_nonce_check', '__return_true' );

		foreach ( array(
			'woocommerce_currency'                  => 'UAH',
			'woocommerce_default_country'           => 'UA',
			'woocommerce_weight_unit'               => 'kg',
			'woocommerce_dimension_unit'            => 'cm',
			'woocommerce_checkout_phone_field'      => 'required',
			'woocommerce_checkout_company_field'    => 'hidden',
			'woocommerce_checkout_address_2_field'  => 'optional',
			'woocommerce_coming_soon'               => 'no',
			'woocommerce_bacs_settings'             => array( 'enabled' => 'yes' ),
			Settings::API_KEY                       => self::KEY,
			Settings::SENDER_PHONE                  => '0670000000',
		) as $name => $value ) {
			update_option( $name, $value );
		}

		WC()->payment_gateways()->init();
		self::control( 'ok' );
		$plugin = Plugin::instance();
		$plugin->carrier( true );

		if ( ! $plugin->directory()->is_ready() ) {
			$plugin->sync()->start();
			$plugin->sync()->run( 60 );
		}

		if ( null === $plugin->settings()->sender() ) {
			$plugin->settings()->save_senders( $plugin->carrier()->senders() );
		}

		update_option( Settings::SENDER_POINT, self::point( 'Київ' )->ref );

		if ( 0 === self::$method ) {
			$zone = new \WC_Shipping_Zone();
			$zone->set_zone_name( 'Ukraine' );
			$zone->add_location( 'UA', 'country' );
			$zone->save();
			self::$method = $zone->add_shipping_method( 'parcelpoint' );
		}
	}

	protected function setUp(): void {
		global $wpdb;

		self::mock( '/_reset', array() );
		self::method_settings();
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%parcelpoint_quote_%'" );
		wp_cache_flush();
		wp_set_current_user( 1 );
		as_unschedule_all_actions( Scheduler::CHECK_LABEL );
		as_unschedule_all_actions( Scheduler::CREATE_LABEL );
		wc_load_cart();
		WC()->cart->empty_cart();
		( new Choice() )->save();
		WC()->session->set( 'chosen_shipping_methods', array( 'parcelpoint:' . self::$method ) );
	}

	/** @param array<string, string> $changed Settings of the shipping method. */
	protected static function method_settings( array $changed = array() ): void {
		update_option(
			'woocommerce_parcelpoint_' . self::$method . '_settings',
			$changed + array(
				'title'      => 'Nova Poshta',
				'tax_status' => 'none',
				'live'       => 'yes',
				'fallback'   => '95',
				'free_from'  => '',
			)
		);
		\WC_Cache_Helper::get_transient_version( 'shipping', true );
		WC()->shipping()->reset_shipping();
	}

	/**
	 * Asks the stand-in.
	 *
	 * @param array<string, mixed>|null $body Body of a POST, or null for a GET.
	 *
	 * @return array<string, mixed>
	 */
	protected static function mock( string $path, ?array $body = null ): array {
		$response = wp_remote_request(
			getenv( 'TEST_MOCK_URL' ) . $path,
			array(
				'method'  => null === $body ? 'GET' : 'POST',
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => null === $body ? array() : (string) wp_json_encode( (object) $body ),
			)
		);

		return (array) json_decode( wp_remote_retrieve_body( $response ), true );
	}

	/**
	 * Changes what the carrier answers to a method, until the end of the callback.
	 *
	 * @param callable(string, array<string, mixed>): string $change Gets the body of the answer and the request.
	 */
	protected static function with_answers( string $method, callable $change, callable $callback ): void {
		$filter = static function ( $response, $options ) use ( $method, $change ) {
			$request = json_decode( is_string( $options['body'] ?? null ) ? $options['body'] : '', true );

			if ( $method === ( $request['calledMethod'] ?? '' ) ) {
				$response['body'] = $change( $response['body'], $request );
			}

			return $response;
		};
		add_filter( 'http_response', $filter, 10, 2 );

		try {
			$callback();
		} finally {
			remove_filter( 'http_response', $filter );
		}
	}

	protected static function control( string $mode, string $method = '', int $times = 0, int $seconds = 5 ): void {
		self::mock( '/_control', compact( 'mode', 'method', 'times', 'seconds' ) );
	}

	/** @return list<array<string, mixed>> Labels at the carrier. */
	protected static function labels(): array {
		return self::mock( '/_state' )['labels'];
	}

	/** @return list<array<string, mixed>> Requests with this method. */
	protected static function requests( string $method ): array {
		return array_values( array_filter( self::mock( '/_state' )['log'], static fn( array $row ): bool => $method === $row['method'] ) );
	}

	protected static function point( string $city = 'Львів', PointKind $kind = PointKind::Branch ): Point {
		$directory = Plugin::instance()->directory();

		return $directory->search_points( $directory->search_cities( $city )[0]->ref, '', $kind )[0];
	}

	protected static function product( float $weight = 0.5, int $price = 200, float $side = 10 ): \WC_Product {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Test product' );
		$product->set_regular_price( (string) $price );
		$product->set_weight( (string) $weight );
		$product->set_length( (string) $side );
		$product->set_width( '10' );
		$product->set_height( '5' );
		$product->save();

		return $product;
	}

	protected static function order( ?Point $point = null, ?\WC_Product $product = null ): \WC_Order {
		$point ??= self::point();
		$order   = wc_create_order( array( 'status' => 'processing' ) );
		self::assertInstanceOf( \WC_Order::class, $order );
		$order->add_product( $product ?? self::product() );
		$order->set_billing_first_name( 'Олена' );
		$order->set_billing_last_name( 'Тестова' );
		$order->set_billing_phone( '067 123 45 67' );
		$order->set_billing_email( 'olena@example.test' );
		$shipping = new \WC_Order_Item_Shipping();
		$shipping->set_method_id( 'parcelpoint' );
		$shipping->set_method_title( 'Nova Poshta' );
		$order->add_item( $shipping );
		OrderPoint::set( $order, $point, Plugin::instance()->directory()->city_by_ref( $point->city_ref ) );
		$order->calculate_totals();
		$order->save();

		return self::reload( $order );
	}

	protected static function reload( \WC_Order $order ): \WC_Order {
		$fresh = wc_get_order( $order->get_id() );
		self::assertInstanceOf( \WC_Order::class, $fresh );

		return $fresh;
	}

	/** @return list<string> Texts of the notes, newest first. */
	protected static function notes( \WC_Order $order ): array {
		return array_column( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' );
	}

	protected static function pending( string $hook ): int {
		return count(
			as_get_scheduled_actions(
				array(
					'hook'     => $hook,
					'status'   => 'pending',
					'per_page' => 50,
				),
				'ids'
			)
		);
	}
}
