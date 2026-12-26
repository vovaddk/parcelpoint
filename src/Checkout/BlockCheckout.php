<?php
/**
 * Checkout block.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Checkout;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema;
use Automattic\WooCommerce\StoreApi\Schemas\V1\CheckoutSchema;
use Parcelpoint\Directory\Directory;
use Parcelpoint\OrderPoint;

/**
 * Point picker for the Checkout block. Everything goes through the Store API.
 */
final class BlockCheckout {

	public const NAMESPACE = 'parcelpoint';

	/**
	 * Constructor.
	 *
	 * @param Checkout  $checkout  Rules.
	 * @param Directory $directory Directory.
	 */
	public function __construct( private readonly Checkout $checkout, private readonly Directory $directory ) {}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( 'woocommerce_blocks_loaded', array( $this, 'extend_api' ) );
		add_action(
			'woocommerce_blocks_checkout_block_registration',
			static fn( $registry ) => $registry->register( new BlockIntegration() )
		);
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'write' ), 10, 2 );
	}

	/**
	 * Adds our fields to the cart and to the checkout of the Store API.
	 */
	public function extend_api(): void {
		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => CartSchema::IDENTIFIER,
				'namespace'       => self::NAMESPACE,
				'data_callback'   => fn(): array => $this->directory->is_ready() ? $this->checkout->picker_state() : array(),
				'schema_callback' => static fn(): array => array(
					'city'   => self::schema( __( 'Chosen city', 'parcelpoint' ), array( 'object', 'null' ) ),
					'point'  => self::schema( __( 'Chosen delivery point', 'parcelpoint' ), array( 'object', 'null' ) ),
					'parcel' => self::schema( __( 'Weight and sides of the parcel', 'parcelpoint' ), 'string' ),
				),
				'schema_type'     => ARRAY_A,
			)
		);
		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => CheckoutSchema::IDENTIFIER,
				'namespace'       => self::NAMESPACE,
				'schema_callback' => static fn(): array => array(
					'point' => array(
						'description' => __( 'Chosen delivery point', 'parcelpoint' ),
						'type'        => 'string',
						'context'     => array( 'view', 'edit' ),
						'optional'    => true,
						'maxLength'   => 36,
					),
				),
				'schema_type'     => ARRAY_A,
			)
		);
		woocommerce_store_api_register_update_callback(
			array(
				'namespace' => self::NAMESPACE,
				'callback'  => function ( $data ): void {
					$data = is_array( $data ) ? $data : array();
					$this->checkout->choose( self::text( $data['city'] ?? '' ), self::text( $data['point'] ?? '' ) );
				},
			)
		);
	}

	/**
	 * Checks the point and writes it to the order.
	 *
	 * @param \WC_Order        $order   Order.
	 * @param \WP_REST_Request $request Request.
	 *
	 * @throws RouteException When the order cannot be placed like this.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	public function write( \WC_Order $order, \WP_REST_Request $request ): void {
		// Paying for an existing order: its point was checked when it was made, and the session may be about another cart.
		// Only the ID in the path counts. Anybody can add "?id=1" to the normal checkout.
		if ( isset( $request->get_url_params()['id'] ) ) {
			return;
		}

		if ( ! OrderPoint::is_ours( $order ) ) {
			$order->delete_meta_data( OrderPoint::POINT );
			$order->delete_meta_data( OrderPoint::CITY );
			$methods = array_map( static fn( $method ): string => $method->get_method_id(), $order->get_shipping_methods() );
			$problem = $this->checkout->address_problem( $methods, $order->get_address( 'shipping' ) );

			if ( null !== $problem && 'POST' === $request->get_method() ) {
				throw new RouteException( 'parcelpoint_address', esc_html( $problem ), 400 );
			}

			return;
		}

		$extensions = $request->get_param( 'extensions' );
		$ref        = self::text( is_array( $extensions ) ? ( $extensions[ self::NAMESPACE ]['point'] ?? '' ) : '' );

		// PUT and PATCH only save an unfinished form.
		if ( 'POST' === $request->get_method() ) {
			$problem = $this->checkout->problem( $ref, OrderPoint::phone( $order ), $this->checkout->parcel() );

			if ( null !== $problem ) {
				throw new RouteException( 'parcelpoint_point', esc_html( $problem ), 400 );
			}
		}

		$point = $this->directory->point_by_ref( $ref );

		if ( null !== $point ) {
			OrderPoint::set( $order, $point, $this->directory->city_by_ref( $point->city_ref ) );
		}
	}

	/**
	 * Schema of a read-only field.
	 *
	 * @param string              $description Description.
	 * @param string|list<string> $type        Type.
	 *
	 * @return array<string, mixed>
	 */
	private static function schema( string $description, string|array $type ): array {
		return array(
			'description' => $description,
			'type'        => $type,
			'context'     => array( 'view', 'edit' ),
			'readonly'    => true,
		);
	}

	/**
	 * Clean text from a request value.
	 *
	 * @param mixed $value Value.
	 */
	private static function text( mixed $value ): string {
		return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
	}
}
